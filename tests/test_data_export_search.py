import base64
import csv
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

import duckdb

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / "scratch"))
from fast_duckdb import build_where_clause, matching_search_columns, filtered_variable_columns, export_column_label


class SearchExportTest(unittest.TestCase):
    def setUp(self):
        self.db = duckdb.connect()
        self.db.execute("CREATE TABLE individus(id INTEGER, nama VARCHAR, desa VARCHAR, usia INTEGER)")
        self.db.execute("INSERT INTO individus VALUES (1, 'Siti', 'Cimanggu', 24), (2, 'Agus', 'Bandung', 35)")

    def tearDown(self):
        self.db.close()

    def test_typo_and_exact_search(self):
        for field in ("all", "wilayah", "desa"):
            for term in ("cimangu", "Cimanggu"):
                with self.subTest(field=field, term=term):
                    where, _, _ = build_where_clause(self.db, "individus", {"search": term, "search_by": field})
                    self.assertEqual(self.db.execute("SELECT id FROM individus" + where).fetchall(), [(1,)])

    def test_focus_uses_matching_values_in_any_variable(self):
        self.db.execute("ALTER TABLE individus ADD COLUMN r103n VARCHAR")
        self.db.execute("UPDATE individus SET r103n = 'Cimanggu' WHERE id = 1")
        where, columns, _ = build_where_clause(self.db, "individus", {"search": "cimangu"})
        matched = matching_search_columns(self.db, "individus", where, list(columns.values()), "cimangu")
        self.assertEqual(set(matched), {"desa", "r103n"})

    def test_filter_columns_ignore_inactive_filters(self):
        columns = {"nama": "nama", "desa": "desa", "desil_nasional": "desil_nasional"}
        self.assertEqual(filtered_variable_columns({"desa": "Cimanggu", "desil": "semua"}, columns), ["desa"])
        self.assertEqual(filtered_variable_columns({"filter_col": "nama", "filter_val": "Siti"}, columns), ["nama"])

    def test_export_labels_include_names_and_codes(self):
        self.assertEqual(export_column_label("r103n", {"r103n": "Nama Kecamatan (R103N)"}),
                         "Nama Kecamatan (R103N)")
        self.assertEqual(export_column_label("nama", {"nama": "3. Nama Lengkap"}),
                         "Nama Lengkap (NAMA)")
        self.assertEqual(export_column_label("r999a", {}), "Variabel belum dipetakan (R999A)")

    def test_search_export_defaults_to_matching_columns(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            disk = duckdb.connect(str(folder / "dataset.duckdb"))
            disk.execute("CREATE TABLE individus(id INTEGER, nama VARCHAR, r103n VARCHAR, usia INTEGER)")
            disk.execute("INSERT INTO individus VALUES (1, 'Siti', 'Cimanggu', 24), (2, 'Agus', 'Bandung', 35)")
            disk.close()
            output = folder / "result.csv"
            params = {"search": "cimangu", "columns_mode": "search", "export_path": str(output), "limit": 0}
            encoded = base64.b64encode(json.dumps(params).encode()).decode()
            result = subprocess.run([sys.executable, str(ROOT / "scratch/fast_duckdb.py"),
                                     str(folder / "database.sqlite"), "export_search_csv", encoded],
                                    capture_output=True, text=True, check=True)
            self.assertIn("[DUCKDB_EXPORT_RESULT]", result.stdout)
            with output.open(encoding="utf-8", newline="") as stream:
                self.assertEqual(list(csv.reader(stream)), [["r103n"], ["Cimanggu"]])

    def test_export_keeps_filtered_rows_and_selected_columns(self):
        with tempfile.TemporaryDirectory() as tmp:
            folder = Path(tmp)
            disk = duckdb.connect(str(folder / "dataset.duckdb"))
            disk.execute("CREATE TABLE individus(id INTEGER, nama VARCHAR, desa VARCHAR, usia INTEGER)")
            disk.execute("INSERT INTO individus VALUES (1, 'Siti', 'Cimanggu', 24), (2, 'Agus', 'Bandung', 35)")
            disk.close()
            output = folder / "result.csv"
            params = {"search": "cimangu", "search_by": "all", "columns_mode": "visible",
                      "selected_columns": ["nama", "desa"], "export_path": str(output), "limit": 0}
            encoded = base64.b64encode(json.dumps(params).encode()).decode()
            result = subprocess.run([sys.executable, str(ROOT / "scratch/fast_duckdb.py"),
                                     str(folder / "database.sqlite"), "export_search_csv", encoded],
                                    capture_output=True, text=True, check=True)
            self.assertIn("[DUCKDB_EXPORT_RESULT]", result.stdout)
            with output.open(encoding="utf-8", newline="") as stream:
                self.assertEqual(list(csv.reader(stream)), [["nama", "desa"], ["Siti", "Cimanggu"]])

            from openpyxl import load_workbook
            excel = folder / "result.xlsx"
            params["export_path"] = str(excel)
            encoded = base64.b64encode(json.dumps(params).encode()).decode()
            result = subprocess.run([sys.executable, str(ROOT / "scratch/fast_duckdb.py"),
                                     str(folder / "database.sqlite"), "export_search_csv", encoded],
                                    capture_output=True, text=True, check=True)
            self.assertIn("[DUCKDB_EXPORT_RESULT]", result.stdout)
            workbook = load_workbook(excel)
            try:
                self.assertEqual(list(workbook.active.values), [("nama", "desa"), ("Siti", "Cimanggu")])
                self.assertEqual(workbook.active.freeze_panes, "A2")
                self.assertEqual(workbook.active.auto_filter.ref, "A1:B2")
                self.assertGreaterEqual(workbook.active.column_dimensions["A"].width, 16)
                self.assertIsNone(workbook.active["A1"].fill.patternType)
                self.assertFalse(workbook.active["A1"].font.bold)
            finally:
                workbook.close()

            label_file = folder / "labels.json"
            label_file.write_text(json.dumps({"nama": "Nama Lengkap", "desa": "Nama Desa (DESA)"}), encoding="utf-8")
            params.update(export_path=str(output), label_path=str(label_file))
            encoded = base64.b64encode(json.dumps(params).encode()).decode()
            result = subprocess.run([sys.executable, str(ROOT / "scratch/fast_duckdb.py"),
                                     str(folder / "database.sqlite"), "export_search_csv", encoded],
                                    capture_output=True, text=True, check=True)
            self.assertIn("[DUCKDB_EXPORT_RESULT]", result.stdout)
            with output.open(encoding="utf-8", newline="") as stream:
                self.assertEqual(list(csv.reader(stream)),
                                 [["Nama Lengkap (NAMA)", "Nama Desa (DESA)"], ["Siti", "Cimanggu"]])


if __name__ == "__main__":
    unittest.main()
