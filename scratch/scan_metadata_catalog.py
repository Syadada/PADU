"""Build an inferred codebook for unknown DuckDB columns without changing the database."""
import json
import re
import sys
from datetime import datetime

import duckdb


def main():
    known = set(json.load(sys.stdin))
    variables = []
    with duckdb.connect(sys.argv[1], read_only=True) as con:
        columns = con.execute("PRAGMA table_info('individus')").fetchall()
        excluded = {"id", "quality_status", "quality_issues", "created_at", "updated_at"}
        unknown = [col for col in columns if col[1].strip().lower() not in known | excluded]
        if unknown:
            # Read the source once. Per-column queries below operate on this bounded sample.
            quoted_columns = ", ".join('"' + col[1].replace('"', '""') + '"' for col in unknown)
            con.execute(f"CREATE TEMP TABLE metadata_sample AS SELECT {quoted_columns} FROM individus LIMIT 5000")
        for _, column, datatype, *_ in unknown:
            key = column.strip().lower()
            label = re.sub(r"[_-]+", " ", key).strip().title()
            quoted = '"' + column.replace('"', '""') + '"'
            try:
                sample_rows = con.execute(
                    f"SELECT DISTINCT CAST({quoted} AS VARCHAR) FROM metadata_sample "
                    f"WHERE {quoted} IS NOT NULL AND TRIM(CAST({quoted} AS VARCHAR)) != '' LIMIT 6"
                ).fetchall()
                samples = []
                for row in sample_rows:
                    value = str(row[0]).strip()
                    if re.fullmatch(r"\d{8,}", value):
                        value = value[:4] + "********" + value[-4:]
                    else:
                        value = value[:60]
                    if value not in samples:
                        samples.append(value)
            except Exception:
                samples = []
            variables.append({
                "key": key, "label": label, "datatype": datatype.lower(),
                "sample_values": samples,
                "raw_aliases": [column], "source": "dataset_auto_learned",
                "is_new": True, "needs_review": True,
                "definition": "Label sementara berdasarkan nama kolom. Perlu konfirmasi pengguna.",
                "rules": {"required": False, "allowed_codes": []},
            })
    print(json.dumps({
        "metadata_info": {"title": "Hasil pindai dataset", "version": "Hasil pindai dataset",
                          "source": "DuckDB", "parsed_at": datetime.now().isoformat(timespec="seconds")},
        "datasets": {"variabel_tambahan": {"title": "Variabel Terpindai", "variables": variables}},
        "total_variables": len(variables),
    }, ensure_ascii=True))


if __name__ == "__main__":
    main()
