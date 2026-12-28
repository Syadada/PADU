import importlib.util
from pathlib import Path
import tempfile
import unittest
import zipfile
import sys

from openpyxl import Workbook

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location("train_catalog", ROOT / "scratch/train_metadata_catalog.py")
catalog = importlib.util.module_from_spec(spec)
spec.loader.exec_module(catalog)
sys.path.insert(0, str(ROOT / "scratch"))
from fast_import import convert_excel_to_temp_csv


class MetadataTrainingFormatsTest(unittest.TestCase):
    def test_codebook_cannot_replace_dataset(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "bast.xlsx"
            book = Workbook()
            book.active.title = "Rekap"
            sheet = book.create_sheet("Set Data Keluarga")
            sheet.append(["No.", "Nama Variabel (Layanan DTSEN)", "Nama variabel", "Datatype"])
            sheet.append([1, "Provinsi", "provinsi", "varchar(100)"])
            book.save(path)
            with self.assertRaisesRegex(ValueError, "Metadata BAST"):
                convert_excel_to_temp_csv(str(path))

    def test_bast_display_names_and_internal_keys(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "bast.xlsx"
            book = Workbook()
            book.active.title = "Rekap"
            sheet = book.create_sheet("Set Data Anggota Keluarga")
            sheet.append(["Nama dan Keterangan Variabel"])
            sheet.append(["No.", "Nama Variabel\n(Layanan DTSEN)", "Nama variabel",
                          "Konsep Definisi", "Datatype", "Keterangan isian"])
            sheet.append([-1, None, -2, -3, -4, -5])
            sheet.append([1, "Jenis Kelamin", "jenis_kelamin", "Jenis kelamin individu",
                          "varchar(1)", "1. Laki-laki\n2. Perempuan"])
            book.save(path)
            # Some systems assign the wrong Excel extension to a valid workbook.
            renamed = path.with_suffix(".xls")
            path.rename(renamed)
            result = catalog.train(renamed, "BAST")
            variable = result["datasets"]["anggota_keluarga"]["variables"][0]
            self.assertEqual(variable["key"], "jenis_kelamin")
            self.assertEqual(variable["label"], "Jenis Kelamin")
            self.assertEqual(variable["rules"]["allowed_codes"][1]["label"], "Perempuan")
            self.assertEqual(result["total_variables"], 1)

    def test_invalid_excel_has_actionable_error(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "rusak.xlsx"
            path.write_bytes(b"not an Excel workbook")
            with self.assertRaisesRegex(ValueError, "Simpan ulang"):
                catalog.train(path, "Rusak")

    def test_openoffice_html_export_with_xls_extension(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "office.xls"
            path.write_text('''<?xml version="1.0" encoding="UTF-8"?>
                <html xmlns="http://www.w3.org/1999/xhtml"><body>
                <table name="Set Data Keluarga">
                <tr><td>Nama Variabel (Layanan DTSEN)</td><td>Nama variabel</td><td>Datatype</td></tr>
                <tr><td>Nama Desa</td><td>nama_desa</td><td>varchar(100)</td></tr>
                </table></body></html>''', encoding="utf-8")
            result = catalog.train(path, "OpenOffice")
            variable = result["datasets"]["keluarga"]["variables"][0]
            self.assertEqual((variable["key"], variable["label"]), ("nama_desa", "Nama Desa"))

    def test_ods_spreadsheet(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "office.ods"
            xml = '''<office:document-content
                xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"
                xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"
                xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">
                <office:body><office:spreadsheet><table:table table:name="Set Data Keluarga">
                <table:table-row><table:table-cell><text:p>kode</text:p></table:table-cell>
                <table:table-cell><text:p>label</text:p></table:table-cell></table:table-row>
                <table:table-row><table:table-cell><text:p>r101n</text:p></table:table-cell>
                <table:table-cell><text:p>Nama Provinsi</text:p></table:table-cell></table:table-row>
                </table:table></office:spreadsheet></office:body></office:document-content>'''
            with zipfile.ZipFile(path, "w") as archive:
                archive.writestr("content.xml", xml)
            result = catalog.train(path, "ODS")
            variable = result["datasets"]["keluarga"]["variables"][0]
            self.assertEqual((variable["key"], variable["label"]), ("r101n", "Nama Provinsi"))
