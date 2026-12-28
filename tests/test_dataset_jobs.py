"""Windows/Linux integration tests using an isolated Laravel base directory."""
import json
import shutil
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path


class DatasetJobsTest(unittest.TestCase):
    def setUp(self):
        self.root = Path(__file__).resolve().parents[1]
        self.php = str(self.root / "php/php.exe") if (self.root / "php/php.exe").exists() else shutil.which("php")
        if not self.php:
            self.skipTest("PHP tidak tersedia")
        self.temp = tempfile.TemporaryDirectory(prefix="padu-jobs-")
        self.addCleanup(self.temp.cleanup)
        self.work = Path(self.temp.name)
        for name in ("bootstrap", "config", "routes", "resources"):
            shutil.copytree(self.root / name, self.work / name, ignore=shutil.ignore_patterns("config.php"))
        for name in ("vendor", "scratch", "database", "src-dtsen", "storage/app",
                     "storage/framework/cache/data", "storage/framework/sessions",
                     "storage/framework/views", "storage/logs"):
            (self.work / name).mkdir(parents=True, exist_ok=True)
        autoload = (self.root / "vendor/autoload.php").as_posix()
        (self.work / "vendor/autoload.php").write_text(f"<?php return require '{autoload}';", encoding="utf8")
        shutil.copy(self.root / "composer.json", self.work / "composer.json")
        shutil.copy(self.root / "scratch/dataset_import_worker.php", self.work / "scratch/dataset_import_worker.php")
        (self.work / ".env").write_text(
            "APP_ENV=testing\nAPP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=\n"
            "DB_CONNECTION=sqlite\nSESSION_DRIVER=array\nCACHE_STORE=file\n"
            f"PYTHON_BINARY={Path(sys.executable).as_posix()}\n", encoding="utf8")
        (self.work / "src-dtsen/test.csv").write_text("nama\nSiti\n", encoding="utf8")

    def php_run(self, code):
        boot = ('require "vendor/autoload.php"; $app=require "bootstrap/app.php"; '
                '$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); ')
        # Windows child processes can inherit pipe handles. Files let us measure
        # when PHP exits independently of the background worker's lifetime.
        out = self.work / "php-test-output.log"
        err = self.work / "php-test-error.log"
        with out.open("w") as stdout, err.open("w") as stderr:
            result = subprocess.run([self.php, "-r", boot + code], cwd=self.work,
                                    stdout=stdout, stderr=stderr, timeout=15)
        output = out.read_text(errors="replace").strip()
        self.assertEqual(result.returncode, 0, output + err.read_text(errors="replace"))
        return output

    def test_cancel_preserves_previous_dataset_and_purge_preserves_hashes(self):
        (self.work / "scratch/fast_import.py").write_text(
            "import sys,os,time\nfrom pathlib import Path\n"
            "Path(sys.argv[2]).with_name('dataset_incoming_'+os.environ['PADU_IMPORT_JOB_ID']+'.duckdb').write_bytes(b'working')\n"
            "time.sleep(30)\n", encoding="utf8")
        db = self.work / "database/dataset.duckdb"
        db.write_bytes(b"previous")
        hashes = self.work / "database/dataset_hashes.json"
        hashes.write_text('{"keep":true}', encoding="utf8")
        job = self.php_run('echo App\\Services\\DatasetImportJob::enqueue("test.csv");')
        incoming = self.work / "database" / f"dataset_incoming_{job}.duckdb"
        for _ in range(80):
            if incoming.exists():
                break
            time.sleep(.25)
        self.assertTrue(incoming.exists())
        self.php_run(f'App\\Services\\DatasetImportJob::requestCancel("{job}");')
        status = self.work / "storage/app/import-jobs" / f"{job}.json"
        for _ in range(80):
            data = json.loads(status.read_text())
            if data["status"] in ("cancelled", "completed", "failed"):
                break
            time.sleep(.25)
        self.assertEqual(data["status"], "cancelled")
        self.assertEqual(db.read_bytes(), b"previous")
        self.assertFalse(incoming.exists())
        self.php_run("App\\Http\\Controllers\\DtsenController::executeDataPurge();")
        self.assertFalse(db.exists())
        self.assertTrue(hashes.exists())

    def test_background_import_completes(self):
        try:
            import duckdb
        except ImportError:
            self.skipTest("DuckDB Python tidak tersedia")
        for source in (self.root / "scratch").glob("*.py"):
            shutil.copy(source, self.work / "scratch" / source.name)
        job = self.php_run('echo App\\Services\\DatasetImportJob::enqueue("test.csv");')
        status = self.work / "storage/app/import-jobs" / f"{job}.json"
        for _ in range(120):
            data = json.loads(status.read_text())
            if data["status"] in ("completed", "failed", "cancelled"):
                break
            time.sleep(.25)
        self.assertEqual(data["status"], "completed", data.get("message"))
        with duckdb.connect(str(self.work / "database/dataset.duckdb"), read_only=True) as con:
            self.assertEqual(con.execute("SELECT COUNT(*) FROM individus").fetchone()[0], 1)


if __name__ == "__main__":
    unittest.main()
