"""Missing-value checks for the data table."""

INTERNAL_COLUMNS = {"id", "quality_status", "quality_issues", "created_at", "updated_at", "extra_attributes"}
BATCH_SIZE = 256


def quoted(name):
    return '"' + name.replace('"', '""') + '"'


def missing_sql(name, position=None):
    col = f"#{position}" if position is not None else quoted(name)
    whitespace = "' ' || chr(9) || chr(10) || chr(11) || chr(12) || chr(13)"
    return f"({col} IS NULL OR trim(CAST({col} AS VARCHAR), {whitespace}) = '')"


def data_columns(con):
    return [row[1] for row in con.execute("PRAGMA table_info('individus')").fetchall()
            if row[1].lower() not in INTERNAL_COLUMNS]


def column_positions(con):
    return {row[1]: i for i, row in enumerate(con.execute("PRAGMA table_info('individus')").fetchall(), 1)}


def any_sql(conditions):
    if not conditions:
        return "FALSE"
    parts = list(conditions)
    while len(parts) > 1:
        parts = [f"({parts[i]} OR {parts[i + 1]})" if i + 1 < len(parts) else parts[i]
                 for i in range(0, len(parts), 2)]
    return parts[0]


def prepare_quality_view(con, columns, checks=(), preserve_metadata=False, include_issues=False, positions=None):
    if not columns:
        return "individus"
    positions = positions or column_positions(con)
    any_missing = any_sql([missing_sql(col, positions.get(col)) for col in columns])
    any_invalid = any_sql([check["condition"] for check in checks])
    metadata_filter = "" if preserve_metadata else " AND NOT starts_with(x, '[METADATA] ')"
    previous = "list_filter(COALESCE(quality_issues, []::VARCHAR[]), lambda x: NOT starts_with(x, '[KOSONG] ')" + metadata_filter + ")"
    prior_warning = f"(quality_status = 'Warning' AND (len(COALESCE(quality_issues, []::VARCHAR[])) = 0 OR len({previous}) > 0))"
    issues = previous
    if include_issues:
        findings = finding_definitions(columns, checks, positions)
        expressions = [f"CASE WHEN {condition} THEN '{message.replace(chr(39), chr(39) * 2)}' ELSE NULL END"
                       for condition, message in findings]
        issues = f"list_concat({previous}, list_filter([" + ",".join(expressions) + "], lambda x: x IS NOT NULL))"
    status = f"""CASE WHEN quality_status = 'Critical' THEN 'Critical'
            WHEN {prior_warning} OR ({any_missing}) OR ({any_invalid}) THEN 'Warning'
            ELSE 'Valid' END"""
    projection = []
    for name, position in positions.items():
        expression = status if name.lower() == "quality_status" else issues if name.lower() == "quality_issues" else f"#{position}"
        projection.append(f"{expression} AS {quoted(name)}")
    con.execute("CREATE TEMP VIEW padu_quality_rows AS SELECT " + ",".join(projection) + " FROM individus")
    return "padu_quality_rows"


def finding_definitions(columns, checks, positions=None):
    positions = positions or {}
    return ([(missing_sql(col, positions.get(col)), "[KOSONG] " + col) for col in columns] +
            [(check["condition"], f"[METADATA] {check['label']} ({check['column']}) tidak sesuai kamus aktif.")
             for check in checks])


def page_findings(con, ids, columns, checks, positions=None):
    if not ids:
        return {}
    definitions = finding_definitions(columns, checks, positions)
    if not definitions:
        return {}
    placeholders = ",".join("?" for _ in ids)
    result = {id_: [] for id_ in ids}
    for start in range(0, len(definitions), BATCH_SIZE):
        batch = definitions[start:start + BATCH_SIZE]
        conditions = ", ".join(condition for condition, _ in batch)
        rows = con.execute(f"SELECT id, {conditions} FROM individus WHERE id IN ({placeholders})", ids).fetchall()
        for row in rows:
            result[row[0]].extend(message for (_, message), flag in zip(batch, row[1:]) if flag)
    return result


def missing_summary(con, table_ref, columns, where_sql):
    if not columns:
        return []
    counts = ", ".join(f"COUNT(*) FILTER (WHERE {missing_sql(col)})" for col in columns)
    values = con.execute(f"SELECT {counts} FROM {table_ref}{where_sql}").fetchone()
    return [{"column": col, "count": int(count)} for col, count in zip(columns, values) if count]


def rule_summary(con, table_ref, checks, where_sql):
    if not checks:
        return []
    counts = ", ".join(f"COUNT(*) FILTER (WHERE {check['condition']})" for check in checks)
    values = con.execute(f"SELECT {counts} FROM {table_ref}{where_sql}").fetchone()
    return [{"column": check["column"], "label": check["label"], "count": int(count)}
            for check, count in zip(checks, values) if count]


def quality_summaries(con, table_ref, columns, checks, where_sql, positions=None):
    positions = positions or {}
    conditions = [missing_sql(col, positions.get(col)) for col in columns] + [check["condition"] for check in checks]
    if not conditions:
        return [], []
    # Most filters refer only to source columns. Avoid expanding the quality view in that case.
    source = table_ref if any(key in where_sql.lower() for key in ("quality_status", "quality_issues")) else "individus"
    values = []
    for start in range(0, len(conditions), BATCH_SIZE):
        counts = ", ".join(f"COUNT(*) FILTER (WHERE {condition})" for condition in conditions[start:start + BATCH_SIZE])
        values.extend(con.execute(f"SELECT {counts} FROM {source}{where_sql}").fetchone())
    missing = [{"column": col, "count": int(count)} for col, count in zip(columns, values) if count]
    findings = [{"column": check["column"], "label": check["label"], "count": int(count)}
                for check, count in zip(checks, values[len(columns):]) if count]
    return missing, findings


