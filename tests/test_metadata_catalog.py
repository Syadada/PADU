import json
import os
import subprocess
import sys
import tempfile
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))


class MetadataCatalogTests(unittest.TestCase):
    def test_csv_and_json_preserve_labels_rules_and_groups(self):
        with tempfile.TemporaryDirectory() as temp:
            csv_path = os.path.join(temp, "podes.csv")
            with open(csv_path, "w", encoding="utf-8") as f:
                f.write('kode,label,tipe_data,keterangan\nr107a,Ada Wilayah,integer,"1. Ya;2. Tidak"\n')
            result = self.train(csv_path)
            var = result["datasets"]["variabel_tambahan"]["variables"][0]
            self.assertEqual(var["label"], "Ada Wilayah")
            self.assertEqual(var["rules"]["allowed_codes"][1], {"code": "2", "label": "Tidak"})

            json_path = os.path.join(temp, "dtsen.json")
            with open(json_path, "w", encoding="utf-8") as f:
                json.dump({"datasets": {"anggota_keluarga": {"variables": [
                    {"key": "r502c", "label": "Status Desa", "rules": {"range": [1, 8]}}
                ]}}}, f)
            result = self.train(json_path)
            var = result["datasets"]["anggota_keluarga"]["variables"][0]
            self.assertEqual(var["rules"]["range"], [1, 8])

    def test_duplicate_keys_in_one_sheet_fail(self):
        with tempfile.TemporaryDirectory() as temp:
            path = os.path.join(temp, "bad.csv")
            with open(path, "w", encoding="utf-8") as f:
                f.write("kode,label\nr107a,Ada Wilayah\nr107a,Lainnya\n")
            with self.assertRaises(subprocess.CalledProcessError):
                self.train(path)

    def train(self, path):
        result = subprocess.run([sys.executable, os.path.join(ROOT, "scratch", "train_metadata_catalog.py"),
                                 path, "--title", "Test"], capture_output=True, text=True, check=True)
        return json.loads(result.stdout)


if __name__ == "__main__":
    unittest.main()
