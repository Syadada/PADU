import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(ROOT, "scratch"))


@unittest.skipUnless(importlib.util.find_spec("duckdb"), "DuckDB belum tersedia")
class MetadataQcTest(unittest.TestCase):
    def test_rules_cover_columns_and_preserve_critical(self):
        import duckdb
        from metadata_checks import compile_checks
        from missing_values import data_columns, column_positions, prepare_quality_view, rule_summary, page_findings

        variables = {
            "usia": {"label": "Usia", "rules": {"datatype": "integer", "range": [0, 120]}},
            "status": {"label": "Status", "rules": {"allowed_codes": [
                {"code": "1", "label": "Ya"}, {"code": "2", "label": "Tidak"}]}},
            "tanggal": {"label": "Tanggal", "rules": {"datatype": "date"}},
            "catatan": {"label": "Catatan", "rules": {"max_length": 3}},
            "kode": {"label": "Kode", "rules": {"regex": "^[A-Z]{2}$"}},
            "rusak": {"rules": {"regex": "(?=x)"}},
        }
        with duckdb.connect() as con:
            con.execute("""CREATE TABLE individus(id INTEGER, usia VARCHAR, status VARCHAR,
                tanggal VARCHAR, catatan VARCHAR, kode VARCHAR, rusak VARCHAR, bebas VARCHAR,
                quality_status VARCHAR, quality_issues VARCHAR[])""")
            con.execute("""INSERT INTO individus VALUES
                (1, '20', '1', '2026-01-01', 'abc', 'AB', 'x', 'isi', 'Valid', []),
                (2, '121', '9', 'bukan tanggal', 'abcd', '1', 'x', NULL, 'Critical', ['lain']),
                (3, NULL, 'Ya', '2026-01-02', '', 'CD', 'x', 'isi', 'Valid', [])""")
            columns = data_columns(con)
            positions = column_positions(con)
            checks, coverage = compile_checks(con, columns, variables, positions)
            self.assertEqual(len(coverage["checked_columns"]), 5)
            self.assertIn("bebas", coverage["without_rules"])
            self.assertEqual(coverage["skipped"][0]["column"], "rusak")
            view = prepare_quality_view(con, columns, checks, include_issues=True, positions=positions)
            rows = con.execute(f"SELECT id, quality_status, quality_issues FROM {view} ORDER BY id").fetchall()
            self.assertEqual([r[1] for r in rows], ["Valid", "Critical", "Warning"])
            self.assertIn("lain", rows[1][2])
            self.assertTrue(any(x.startswith("[KOSONG] usia") for x in rows[2][2]))
            findings = rule_summary(con, view, checks, "")
            self.assertEqual({x["column"] for x in findings}, {"usia", "status", "tanggal", "catatan", "kode"})
            usia_check = next(check for check in checks if check["column"] == "usia")
            self.assertEqual(con.execute(f"SELECT id FROM {view} WHERE {usia_check['condition']} ORDER BY id").fetchall(), [(2,)])
            self.assertTrue(any(x.startswith("[METADATA] Usia") for x in page_findings(con, [2], columns, checks, positions)[2]))

    def test_persisted_check_is_repeatable(self):
        import duckdb
        with tempfile.TemporaryDirectory() as temp:
            db = os.path.join(temp, "dataset.duckdb")
            with duckdb.connect(db) as con:
                con.execute("CREATE TABLE individus(id INTEGER, usia VARCHAR, quality_status VARCHAR, quality_issues VARCHAR[])")
                con.execute("INSERT INTO individus VALUES (1, '200', 'Valid', []), (2, '20', 'Critical', ['lain'])")
            rules = {"datasets": {"extra": {"variables": [
                {"key": "usia", "label": "Usia", "rules": {"range": [0, 120]}}
            ]}}}
            for _ in range(2):
                subprocess.run([sys.executable, os.path.join(ROOT, "scratch", "check_metadata_catalog.py"), db],
                               input=json.dumps(rules), text=True, capture_output=True, check=True)
            with duckdb.connect(db, read_only=True) as con:
                rows = con.execute("SELECT quality_status, quality_issues FROM individus ORDER BY id").fetchall()
            self.assertEqual(rows[0][0], "Warning")
            self.assertEqual(len(rows[0][1]), 1)
            self.assertEqual(rows[1], ("Critical", ["lain"]))


if __name__ == "__main__":
    unittest.main()
