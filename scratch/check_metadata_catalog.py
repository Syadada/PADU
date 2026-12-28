"""Persist active codebook findings without changing source values."""
import json
import os
import sys

import duckdb

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from metadata_checks import compile_checks, literal
from missing_values import column_positions


def main():
    rules = json.load(sys.stdin)
    variables = {}
    for group in rules.get("datasets", {}).values():
        for var in group.get("variables", []):
            variables[str(var.get("key", "")).lower()] = var
    with duckdb.connect(sys.argv[1]) as con:
        columns = [row[1] for row in con.execute("PRAGMA table_info('individus')").fetchall()]
        columns = [c for c in columns if c.lower() not in
                   ("id", "quality_status", "quality_issues", "created_at", "updated_at", "extra_attributes")]
        checks, coverage = compile_checks(con, columns, variables, column_positions(con))
        old = "list_filter(COALESCE(quality_issues, []::VARCHAR[]), lambda x: NOT starts_with(x, '[METADATA] '))"
        findings = []
        for check in checks:
            message = literal(f"[METADATA] {check['label']} ({check['column']}) tidak sesuai kamus aktif.")
            findings.append(f"CASE WHEN {check['condition']} THEN {message} ELSE NULL END")
        new = "list_filter([" + ",".join(findings) + "], lambda x: x IS NOT NULL)" if findings else "[]::VARCHAR[]"
        con.execute("BEGIN TRANSACTION")
        try:
            combined = "list_concat(" + old + ", " + new + ")"
            con.execute("UPDATE individus SET quality_issues = " + combined +
                        ", quality_status = CASE WHEN quality_status = 'Critical' THEN 'Critical' " +
                        "WHEN len(" + combined + ") > 0 THEN 'Warning' ELSE 'Valid' END")
            con.execute("COMMIT")
        except Exception:
            con.execute("ROLLBACK")
            raise
        count = con.execute("SELECT count(*) FROM individus WHERE len(list_filter(quality_issues, lambda x: starts_with(x, '[METADATA] '))) > 0").fetchone()[0]
    print(json.dumps({"checked_columns": len(checks), "rows_with_metadata_issues": count,
                      "coverage": coverage}, ensure_ascii=True))


if __name__ == "__main__":
    main()
