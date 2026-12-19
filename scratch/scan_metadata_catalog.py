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
    for _, column, datatype, *_ in columns:
        key = column.strip().lower()
        if key in known or key in {"id", "quality_status", "quality_issues", "created_at", "updated_at"}:
            continue
        label = re.sub(r"[_-]+", " ", key).strip().title()
        variables.append({
            "key": key, "label": label, "datatype": datatype.lower(),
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
