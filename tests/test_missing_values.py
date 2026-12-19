import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


@unittest.skipUnless(importlib.util.find_spec("duckdb"), "DuckDB belum tersedia")
class MissingValuesTest(unittest.TestCase):
    def test_warning_and_column_insight_follow_filters(self):
        import duckdb

        with tempfile.TemporaryDirectory() as temp:
            db = os.path.join(temp, "dataset.duckdb")
            con = duckdb.connect(db)
            con.execute("CREATE TABLE individus(id INTEGER, kk VARCHAR, usia VARCHAR, kualitas VARCHAR, quality_status VARCHAR, quality_issues VARCHAR[])")
            con.execute("""INSERT INTO individus VALUES
                (1, '1234567890123456', '20', 'x', 'Valid', []),
                (2, '1234567890123457', NULL, 'x', 'Valid', []),
                (3, '1234567890123458', '  ', 'x', 'Critical', ['existing']),
                (4, '1234567890123459', '0', 'x', 'Valid', [])""")
            con.close()

            result = self.query(temp, {"filters": {"missing_column": "usia"}})
            self.assertEqual(result["missing_values"], [{"column": "usia", "count": 2}])
            self.assertEqual(result["filtered_total"], 2)
            self.assertEqual({r["quality_status"] for r in result["items"]}, {"Warning", "Critical"})
            self.assertTrue(all(any("[KOSONG]" in issue for issue in row["quality_issues"]) for row in result["items"]))

            warnings = self.query(temp, {"quality_status": "Warning"})
            self.assertEqual(warnings["filtered_total"], 1)

    def query(self, temp, params):
        proc = subprocess.run([sys.executable, os.path.join(ROOT, "scratch", "fast_duckdb.py"),
                               os.path.join(temp, "database.sqlite"), "page_data", json.dumps(params)],
                              capture_output=True, text=True, check=True)
        line = next(line for line in proc.stdout.splitlines() if line.startswith("[DUCKDB_PAGE_RESULT]"))
        return json.loads(line.split("] ", 1)[1])


if __name__ == "__main__":
    unittest.main()
