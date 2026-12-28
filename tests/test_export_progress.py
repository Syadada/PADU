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


class ExportProgressTest(unittest.TestCase):
    def test_csv_and_excel_report_completion_and_preserve_rows(self):
        with tempfile.TemporaryDirectory() as directory:
            folder = Path(directory)
            db = duckdb.connect(str(folder / 'dataset.duckdb'))
            db.execute("CREATE TABLE individus AS SELECT i AS id, 'Desa A' AS nama FROM range(10001) t(i)")
            db.close()
            for extension in ('csv', 'xlsx'):
                with self.subTest(extension=extension):
                    output = folder / ('result.' + extension)
                    progress = folder / 'progress.json'
                    params = {
                        'columns_mode': 'visible', 'selected_columns': ['nama'],
                        'export_path': str(output), 'progress_path': str(progress), 'limit': 0,
                    }
                    encoded = base64.b64encode(json.dumps(params).encode()).decode()
                    result = subprocess.run(
                        [sys.executable, str(ROOT / 'scratch/fast_duckdb.py'),
                         str(folder / 'database.sqlite'), 'export_search_csv', encoded],
                        capture_output=True, text=True, check=True,
                    )
                    self.assertIn('[DUCKDB_EXPORT_RESULT]', result.stdout)
                    state = json.loads(progress.read_text(encoding='utf-8'))
                    self.assertEqual(state['percent'], 91)
                    self.assertEqual(state['rows'], 10001)
                    self.assertGreater(output.stat().st_size, 0)
                    if extension == 'csv':
                        with output.open(encoding='utf-8', newline='') as source:
                            self.assertEqual(sum(1 for _ in csv.reader(source)), 10002)
