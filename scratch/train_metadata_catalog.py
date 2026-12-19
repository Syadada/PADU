"""Read one codebook into a standalone PADU catalog. Never writes shared state."""
import argparse
import csv
import json
import os
import re
import sys
from datetime import datetime


def normalized(value):
    return re.sub(r"[^a-z0-9]+", "_", str(value or "").strip().lower()).strip("_")


FIELDS = {
    "key": ("key", "code", "kode_variabel", "kode", "field", "column", "col_name", "variable", "nama_variabel"),
    "label": ("label", "nama_indikator", "nama_variabel_lengkap", "nama_variabel_layanan_dtsen", "judul", "description_label", "nama_variabel", "nama"),
    "definition": ("definition", "konsep_definisi", "definisi", "deskripsi", "description", "konsep"),
    "datatype": ("datatype", "data_type", "tipe_data", "tipe", "type", "format"),
    "category": ("category", "kategori", "kelompok", "group", "sheet", "blok"),
    "notes": ("keterangan_isian", "keterangan", "opsi", "pilihan", "coding", "nilai"),
    "codes": ("allowed_codes", "kode_nilai", "value_labels", "codes", "options"),
    "required": ("required", "wajib"),
    "max_length": ("max_length", "panjang_maksimal"),
}


def codes_from(value):
    if isinstance(value, dict):
        return [{"code": str(k), "label": str(v)} for k, v in value.items() if v is not None]
    if isinstance(value, list):
        return [{"code": str(v["code"]), "label": str(v["label"])}
                for v in value if isinstance(v, dict) and "code" in v and "label" in v]
    if not isinstance(value, str):
        return []
    try:
        parsed = json.loads(value)
        if isinstance(parsed, (dict, list)):
            return codes_from(parsed)
    except (ValueError, TypeError):
        pass
    return [{"code": code, "label": label.strip().rstrip(".,;")}
            for code, label in re.findall(r"(?:^|[\n;,])\s*(\d+)\s*[.\:=\-]\s*([^\n;,]+)", value)]


def field_map(header):
    keys = [normalized(v) for v in header]
    return {field: next((keys.index(name) for name in names if name in keys), None)
            for field, names in FIELDS.items()}


def make_variable(row, fields, group):
    def cell(field):
        i = fields.get(field)
        return row[i] if i is not None and i < len(row) else None

    raw_key = str(cell("key") or "").strip()
    key = normalized(raw_key)
    if not key or key[0].isdigit() or len(key) > 100:
        return None
    label = str(cell("label") or "").strip() or key.replace("_", " ").title()
    datatype = str(cell("datatype") or "").strip().lower() or "varchar(100)"
    notes = str(cell("notes") or "").strip()
    codes = codes_from(cell("codes")) or codes_from(notes)
    rules = {"required": str(cell("required") or "").strip().lower() in ("1", "true", "ya", "wajib", "yes"),
             "datatype": datatype, "allowed_codes": codes, "error_type": "Warning"}
    length = str(cell("max_length") or "").strip()
    match = re.search(r"\((\d+)\)", datatype)
    if length.isdigit() or match:
        rules["max_length"] = int(length) if length.isdigit() else int(match.group(1))
    return {"key": key, "label": label, "definition": str(cell("definition") or "").strip(),
            "datatype": datatype, "category": str(cell("category") or group).strip(),
            "keterangan": notes, "raw_aliases": [raw_key], "rules": rules,
            "source": "uploaded_codebook", "is_new": False}


def read_table(rows, group, variables):
    rows = iter(rows)
    fields = None
    for row in rows:
        candidate = field_map(row)
        if candidate["key"] is not None:
            fields = candidate
            break
    if fields is None:
        return False
    for row in rows:
        variable = make_variable(row, fields, group)
        if variable:
            key = (normalized(group), variable["key"])
            if key in variables:
                raise ValueError(f"Kode variabel ganda dalam {group}: {variable['key']}")
            variables[key] = variable
    return True


def read_json(data, variables, group="Variabel"):
    if isinstance(data, dict) and "datasets" in data:
        for group, section in data["datasets"].items():
            read_json(section.get("variables", []), variables, group)
        return
    if isinstance(data, dict) and "variables" in data:
        data = data["variables"]
    if isinstance(data, dict):
        entries = [(key, value) for key, value in data.items()]
    elif isinstance(data, list):
        entries = [(None, value) for value in data]
    else:
        raise ValueError("JSON harus berupa objek atau daftar variabel.")
    for key, value in entries:
        if isinstance(value, str):
            value = {"label": value}
        if not isinstance(value, dict):
            continue
        raw_key = value.get("key") or value.get("code") or value.get("kode") or key
        if not raw_key:
            continue
        fields = {"key": 0, "label": 1, "definition": 2, "datatype": 3,
                  "category": 4, "notes": 5, "codes": 6, "required": 7, "max_length": 8}
        rules = value.get("rules") or {}
        row = [raw_key, value.get("label"), value.get("definition"), value.get("datatype"),
               value.get("category"), value.get("keterangan"),
               rules.get("allowed_codes", value.get("allowed_codes")),
               rules.get("required"), rules.get("max_length")]
        item = make_variable(row, fields, group)
        if not item:
            continue
        identity = (normalized(group), item["key"])
        if identity in variables:
            raise ValueError(f"Kode variabel ganda: {item['key']}")
        # Retain supported additional rules from a structured codebook.
        for rule in ("range", "regex", "exact_length"):
            if rule in rules:
                item["rules"][rule] = rules[rule]
        variables[identity] = item


def train(path, title):
    variables = {}
    warnings = []
    ext = os.path.splitext(path)[1].lower()
    if ext == ".csv":
        with open(path, encoding="utf-8-sig", newline="") as f:
            sample = f.read(8192)
            f.seek(0)
            try:
                dialect = csv.Sniffer().sniff(sample, delimiters=",;\t|")
            except csv.Error:
                dialect = csv.excel
            if not read_table(csv.reader(f, dialect), "Variabel", variables):
                warnings.append("Header kode variabel tidak ditemukan.")
    elif ext == ".xlsx":
        import openpyxl
        book = openpyxl.load_workbook(path, data_only=True, read_only=True)
        try:
            for sheet in book:
                if not any(word in sheet.title.lower() for word in ("rekap", "cover", "summary", "ringkasan")):
                    if not read_table(sheet.values, sheet.title, variables):
                        warnings.append(f"Header variabel tidak ditemukan pada sheet {sheet.title}.")
        finally:
            book.close()
    elif ext == ".xls":
        try:
            import xlrd
        except ImportError:
            raise ValueError("Berkas .xls memerlukan xlrd. Pasang dependensi Python atau simpan sebagai .xlsx.")
        book = xlrd.open_workbook(path)
        for sheet in book.sheets():
            if not any(word in sheet.name.lower() for word in ("rekap", "cover", "summary", "ringkasan")):
                if not read_table((sheet.row_values(i) for i in range(sheet.nrows)), sheet.name, variables):
                    warnings.append(f"Header variabel tidak ditemukan pada sheet {sheet.name}.")
    elif ext == ".json":
        with open(path, encoding="utf-8-sig") as f:
            read_json(json.load(f), variables)
    else:
        raise ValueError("Format metadata tidak didukung.")
    if not variables:
        raise ValueError("Tidak ada variabel terbaca. Sertakan kolom kode atau nama variabel.")
    groups = {"keluarga": [], "anggota_keluarga": [], "variabel_tambahan": []}
    for variable in variables.values():
        category = variable["category"].lower()
        group = ("anggota_keluarga" if "anggota" in category or "individu" in category else
                 "keluarga" if "keluarga" in category or "rumah tangga" in category else "variabel_tambahan")
        groups[group].append(variable)
    titles = {"keluarga": "Keluarga", "anggota_keluarga": "Anggota Keluarga", "variabel_tambahan": "Variabel Terlatih"}
    return {"metadata_info": {"title": title, "version": title, "source": title,
                              "parsed_at": datetime.now().isoformat(timespec="seconds")},
            "datasets": {key: {"title": titles[key], "variables": values} for key, values in groups.items()},
            "total_variables": len(variables), "total_keluarga_vars": len(groups["keluarga"]),
            "total_anggota_vars": len(groups["anggota_keluarga"]), "total_extra_vars": len(groups["variabel_tambahan"]),
            "training_warnings": warnings}


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("file")
    parser.add_argument("--title", required=True)
    args = parser.parse_args()
    try:
        print(json.dumps(train(args.file, args.title), ensure_ascii=True))
    except Exception as exc:
        print(str(exc), file=sys.stderr)
        sys.exit(1)
