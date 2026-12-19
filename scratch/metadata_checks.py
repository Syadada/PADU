"""Compile active codebook rules for DuckDB quality checks."""
import json
import os
import re

from missing_values import missing_sql, quoted


def literal(value):
    return "'" + str(value).replace("'", "''") + "'"


def active_variables(directory=None):
    root = directory or os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                                     "storage", "app", "bast_metadata")
    catalog_path = os.path.join(root, "catalog.json")
    if os.path.isfile(catalog_path):
        with open(catalog_path, encoding="utf-8-sig") as f:
            catalog = json.load(f)
    else:
        catalog = {"legacy_dtsen": {"active": True}, "legacy_podes": {"active": True}}
    variables = {}
    for key, item in catalog.items():
        if not item.get("active"):
            continue
        filename = ("active_rules.json" if key == "legacy_dtsen" else
                    "podes_2021_dictionary.json" if key == "legacy_podes" else
                    os.path.join("versions", key + ".json"))
        path = os.path.join(root, filename)
        if not os.path.isfile(path):
            if os.path.isfile(catalog_path):
                raise ValueError("Berkas kamus aktif tidak ditemukan: " + key)
            continue
        with open(path, encoding="utf-8-sig") as f:
            book = json.load(f)
        groups = book.get("datasets")
        if groups is None:
            groups = {"extra": {"variables": list(book.get("variables", {}).values())}}
        for group in groups.values():
            for var in group.get("variables", []):
                name = str(var.get("key") or var.get("code") or "").strip().lower()
                if name:
                    variables[name] = var
    return variables


def compile_checks(con, columns, variables, positions=None):
    aliases = {}
    for key, var in variables.items():
        for alias in var.get("raw_aliases") or []:
            aliases[str(alias).lower().strip()] = var
    aliases.update(variables)
    checks, covered, unruled, skipped = [], [], [], []
    for col in columns:
        var = aliases.get(col.lower())
        if not var:
            unruled.append(col)
            continue
        rule = var.get("rules") or {}
        ref = f"#{positions[col]}" if positions and col in positions else quoted(col)
        value = f"TRIM(CAST({ref} AS VARCHAR))"
        invalid = []
        for field, op in (("max_length", ">"), ("exact_length", "!=")):
            if rule.get(field) is not None:
                try:
                    length = int(rule[field])
                    if length < 0:
                        raise ValueError()
                    invalid.append(f"LENGTH({value}) {op} {length}")
                except (TypeError, ValueError):
                    skipped.append({"column": col, "reason": field + " tidak valid"})
        dtype = str(rule.get("datatype") or var.get("datatype") or "").lower().strip()
        width = re.fullmatch(r"(?:var)?char\((\d+)\)", dtype)
        if width and rule.get("max_length") is None and rule.get("exact_length") is None:
            invalid.append(f"LENGTH({value}) > {int(width.group(1))}")
        if re.match(r"^(u?int|u?integer|u?bigint|u?smallint|u?tinyint)(?:\b|_code)", dtype):
            invalid.append(f"(TRY_CAST({value} AS HUGEINT) IS NULL OR translate({value}, '0123456789+-', '') != '')")
        elif re.match(r"^(float|double|decimal|numeric|real)\b", dtype):
            invalid.append(f"TRY_CAST({value} AS DOUBLE) IS NULL")
        elif dtype == "date":
            invalid.append(f"TRY_CAST({value} AS DATE) IS NULL")
        elif dtype.startswith(("timestamp", "datetime")):
            invalid.append(f"TRY_CAST({value} AS TIMESTAMP) IS NULL")
        elif dtype in ("bool", "boolean"):
            invalid.append(f"TRY_CAST({value} AS BOOLEAN) IS NULL")
        elif dtype and not re.match(r"^(varchar|char|text|string|character|object)\b", dtype):
            skipped.append({"column": col, "reason": "tipe data tidak didukung: " + dtype})
        bounds = rule.get("range")
        if isinstance(bounds, list) and len(bounds) == 2:
            try:
                low, high = float(bounds[0]), float(bounds[1])
                if not (-float("inf") < low <= high < float("inf")):
                    raise ValueError()
                invalid.append(f"(TRY_CAST({value} AS DOUBLE) IS NULL OR TRY_CAST({value} AS DOUBLE) < {low} OR TRY_CAST({value} AS DOUBLE) > {high})")
            except (TypeError, ValueError):
                skipped.append({"column": col, "reason": "rentang tidak valid"})
        if rule.get("regex"):
            pattern = str(rule["regex"])
            try:
                con.execute("SELECT regexp_matches('', ?)", [pattern]).fetchone()
                invalid.append(f"NOT regexp_matches({value}, {literal(pattern)})")
            except Exception:
                skipped.append({"column": col, "reason": "pola tidak didukung DuckDB"})
        codes = rule.get("allowed_codes") or []
        allowed = {str(c["code"]).lower() for c in codes if isinstance(c, dict) and "code" in c}
        allowed.update(str(c["label"]).lower() for c in codes if isinstance(c, dict) and "label" in c)
        if allowed:
            invalid.append(f"LOWER({value}) NOT IN (" + ",".join(literal(c) for c in sorted(allowed)) + ")")
        conditions = []
        if rule.get("required"):
            conditions.append(missing_sql(col, positions.get(col) if positions else None))
        if invalid:
            conditions.append(f"(NOT {missing_sql(col, positions.get(col) if positions else None)} AND (" + " OR ".join(invalid) + "))")
        if conditions:
            checks.append({"column": col, "condition": "(" + " OR ".join(conditions) + ")",
                           "label": var.get("label") or col})
            covered.append(col)
        else:
            unruled.append(col)
    return checks, {"checked_columns": covered, "without_rules": unruled, "skipped": skipped}
