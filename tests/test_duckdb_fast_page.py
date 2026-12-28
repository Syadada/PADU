import base64
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

import duckdb


class FastPageTest(unittest.TestCase):
    def test_unfiltered_page_matches_full_qc_and_filtered_page_keeps_summary(self):
        root = Path(__file__).resolve().parents[1]
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            (work / "scratch").mkdir()
            (work / "database").mkdir()
            for source in (root / "scratch").glob("*.py"):
                shutil.copy(source, work / "scratch" / source.name)
            with duckdb.connect(str(work / "database/dataset.duckdb")) as con:
                con.execute("""CREATE TABLE individus AS SELECT i AS id, 'K' || i AS kk,
                    CASE WHEN i % 3 = 0 THEN NULL ELSE 'Nama' END AS nama,
                    CASE WHEN i = 19 THEN 'Critical' ELSE 'Valid' END AS quality_status,
                    []::VARCHAR[] AS quality_issues FROM range(1, 31) t(i)""")

            def page(params):
                encoded = base64.b64encode(json.dumps(params).encode()).decode()
                result = subprocess.run(
                    [sys.executable, str(work / "scratch/fast_duckdb.py"),
                     str(work / "database/database.sqlite"), "page_data", encoded],
                    capture_output=True, text=True, check=True, timeout=60)
                line = next(line for line in result.stdout.splitlines() if line.startswith("[DUCKDB_PAGE_RESULT]"))
                return json.loads(line.split("] ", 1)[1])

            full = page({})
            fast = page({"defer_summary": True})
            self.assertTrue(fast["summary_deferred"])
            self.assertEqual(fast["items"], full["items"])
            filtered = page({"defer_summary": True, "quality_status": "Warning"})
            self.assertFalse(filtered["summary_deferred"])
            self.assertIn("missing_values", filtered)


if __name__ == "__main__":
    unittest.main()
