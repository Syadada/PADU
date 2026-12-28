import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

import duckdb


class ImportPerformanceTest(unittest.TestCase):
    def test_colliding_canonical_headers_are_preserved(self):
        root = Path(__file__).resolve().parents[1]
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            shutil.copy(root / "scratch/fast_import.py", work / "fast_import.py")
            source = work / "sample.csv"
            source.write_text("pendapatan,gaji_bulanan,nama\n1200,3400,Siti\n", encoding="utf-8")
            database = work / "dataset.duckdb"
            result = subprocess.run(
                [sys.executable, str(work / "fast_import.py"), str(source), str(database)],
                capture_output=True, text=True, check=True, timeout=90,
            )
            self.assertIn("[SUCCESS]", result.stdout)
            with duckdb.connect(str(database), read_only=True) as con:
                values = con.execute("SELECT gaji_bulanan, gaji_bulanan_2 FROM individus").fetchone()
            self.assertEqual(tuple(map(str, values)), ("1200", "3400"))

    def test_import_and_metadata_sample_on_isolated_database(self):
        root = Path(__file__).resolve().parents[1]
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            for script in ("fast_import.py", "scan_metadata_catalog.py"):
                shutil.copy(root / "scratch" / script, work / script)
            source = work / "sample.csv"
            source.write_text(
                "nomor_induk_kependudukan,nomor_kartu_keluarga,nama,usia,pendapatan,desil,kolom_kosong\n"
                "1234567890123456,1234567890123457,Siti,25,1200000,3,\n"
                "1234567890123458,1234567890123459,Agus,31,2000000,4,\n",
                encoding="utf-8",
            )
            database = work / "dataset.duckdb"
            result = subprocess.run(
                [sys.executable, str(work / "fast_import.py"), str(source), str(database)],
                capture_output=True, text=True, check=True, timeout=90,
            )
            self.assertIn("[SUCCESS]", result.stdout)
            with duckdb.connect(str(database), read_only=True) as con:
                rows = con.execute("SELECT nik, no_kk, kk, nama_lengkap, umur, gaji, desil FROM individus ORDER BY id").fetchall()
            self.assertEqual(rows[0], ("1234567890123456", "1234567890123457", "1234567890123457", "Siti", 25, 1200000.0, 3))
            scan = subprocess.run(
                [sys.executable, str(work / "scan_metadata_catalog.py"), str(database)],
                input=json.dumps(["id"]), capture_output=True, text=True, check=True, timeout=90,
            )
            catalog = json.loads(scan.stdout)
            variables = catalog["datasets"]["variabel_tambahan"]["variables"]
            self.assertTrue(any(v["key"] == "kolom_kosong" for v in variables))
            self.assertTrue(any("Siti" in v["sample_values"] for v in variables))


if __name__ == "__main__":
    unittest.main()
