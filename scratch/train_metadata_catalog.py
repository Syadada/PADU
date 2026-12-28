"""Read one codebook into a standalone PADU catalog. Never writes shared state."""
import argparse
import csv
import json
import os
import re
import sys
import zipfile
from html.parser import HTMLParser
from xml.etree import ElementTree as ET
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
    fields = {field: next((keys.index(name) for name in names if name in keys), None)
              for field, names in FIELDS.items()}
    # BAST separates the display name from the internal column name.
    if "nama_variabel_layanan_dtsen" in keys and "nama_variabel" in keys:
        fields["key"] = keys.index("nama_variabel")
        fields["label"] = keys.index("nama_variabel_layanan_dtsen")
    elif fields["key"] is not None and fields["label"] == fields["key"]:
        fields["label"] = None
    return fields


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


class SpreadsheetHTMLParser(HTMLParser):
    """Read tables from HTML spreadsheets exported by office applications."""
    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.tables = []
        self.depth = 0
        self.rows = None
        self.row = None
        self.cell = None
        self.span = 1

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "table":
            self.depth += 1
            if self.depth == 1:
                self.rows = []
                self.name = attrs.get("name") or attrs.get("id") or f"Variabel {len(self.tables) + 1}"
        elif self.depth == 1:
            if tag == "tr":
                self.row = []
            elif tag in ("td", "th") and self.row is not None:
                self.cell = []
                try:
                    self.span = max(1, min(256, int(attrs.get("colspan", 1))))
                except (ValueError, TypeError):
                    self.span = 1
            elif tag == "br" and self.cell is not None:
                self.cell.append("\n")

    def handle_data(self, data):
        if self.depth == 1 and self.cell is not None:
            self.cell.append(data)

    def handle_endtag(self, tag):
        if tag == "table" and self.depth:
            self.depth -= 1
            if self.depth == 0:
                self.tables.append((self.name, self.rows))
                self.row = self.cell = None
        elif self.depth == 1 and tag in ("td", "th") and self.cell is not None:
            self.row.extend(["".join(self.cell).strip()] + [None] * (self.span - 1))
            self.cell = None
        elif self.depth == 1 and tag == "tr" and self.row is not None:
            self.rows.append(self.row)
            self.row = None


def read_html_spreadsheet(path, variables, warnings):
    with open(path, "rb") as source:
        content = source.read()
    charset = re.search(br"charset\s*=\s*['\"]?([a-zA-Z0-9_-]+)", content[:8192], re.I)
    encoding = charset.group(1).decode("ascii") if charset else "utf-8-sig"
    try:
        text = content.decode(encoding)
    except (UnicodeError, LookupError):
        text = content.decode("cp1252")
    parser = SpreadsheetHTMLParser()
    parser.feed(text)
    parser.close()
    for group, rows in parser.tables:
        if not read_table(rows, group, variables):
            warnings.append(f"Header variabel tidak ditemukan pada tabel {group}.")


def read_ods_spreadsheet(path, variables, warnings):
    ns = {"table": "urn:oasis:names:tc:opendocument:xmlns:table:1.0",
          "text": "urn:oasis:names:tc:opendocument:xmlns:text:1.0",
          "office": "urn:oasis:names:tc:opendocument:xmlns:office:1.0"}
    attr = lambda prefix, name: "{" + ns[prefix] + "}" + name
    with zipfile.ZipFile(path) as archive:
        info = archive.getinfo("content.xml")
        if info.file_size > 128 * 1024 * 1024:
            raise ValueError("Isi ODS terlalu besar untuk diproses sebagai kamus metadata.")
        root = ET.fromstring(archive.read(info))
    def rows(sheet):
        for row in sheet.findall("./table:table-row", ns):
            values = []
            pending = 0
            for cell in row:
                if cell.tag not in (attr("table", "table-cell"), attr("table", "covered-table-cell")):
                    continue
                repeat = max(1, int(cell.get(attr("table", "number-columns-repeated"), "1")))
                paragraphs = ["".join(p.itertext()) for p in cell.findall(".//text:p", ns)]
                value = "\n".join(paragraphs) or cell.get(attr("office", "string-value")) or cell.get(attr("office", "value"))
                if not value:
                    pending += repeat
                    continue
                if len(values) + pending + repeat > 1024:
                    raise ValueError("Kolom ODS melebihi batas pembacaan kamus.")
                values.extend([None] * pending)
                values.extend([value] * repeat)
                pending = 0
            repeat_rows = max(1, int(row.get(attr("table", "number-rows-repeated"), "1")))
            if values:
                if repeat_rows > 100000:
                    raise ValueError("Baris ODS melebihi batas pembacaan kamus.")
                for _ in range(repeat_rows):
                    yield values
    for sheet in root.findall(".//office:spreadsheet/table:table", ns):
        group = sheet.get(attr("table", "name"), "Variabel")
        if any(word in group.lower() for word in ("rekap", "cover", "summary", "ringkasan")):
            continue
        if not read_table(rows(sheet), group, variables):
            warnings.append(f"Header variabel tidak ditemukan pada sheet {group}.")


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
    if ext in (".xlsx", ".xls", ".ods", ".html", ".htm"):
        with open(path, "rb") as source:
            beginning = source.read(8192)
        signature = beginning[:8]
        if zipfile.is_zipfile(path):
            with zipfile.ZipFile(path) as archive:
                ext = ".ods" if "content.xml" in archive.namelist() else ".xlsx"
        elif signature == bytes.fromhex("D0CF11E0A1B11AE1"):
            ext = ".xls"
        elif re.search(br"<(?:!doctype\s+html|html\b|table\b)", beginning, re.I):
            ext = ".html"
        else:
            raise ValueError("Isi spreadsheet tidak dikenali atau rusak. Simpan ulang sebagai .ods atau .xlsx.")
    if ext in (".html", ".htm"):
        read_html_spreadsheet(path, variables, warnings)
    elif ext == ".ods":
        read_ods_spreadsheet(path, variables, warnings)
    elif ext == ".csv":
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
        if not zipfile.is_zipfile(path):
            raise ValueError("Berkas XLSX bukan workbook ZIP yang valid. Simpan ulang sebagai .xlsx; berkas terenkripsi perlu dibuka dahulu.")
        with open(path, "rb") as source:
            book = openpyxl.load_workbook(source, data_only=True, read_only=True)
            try:
                for sheet in book:
                    if not any(word in sheet.title.lower() for word in ("rekap", "cover", "summary", "ringkasan")):
                        sheet.reset_dimensions()
                        if not read_table(sheet.values, sheet.title, variables):
                            warnings.append(f"Header variabel tidak ditemukan pada sheet {sheet.title}.")
            finally:
                book.close()
    elif ext == ".xls":
        try:
            import xlrd
        except ImportError:
            raise ValueError("Berkas .xls memerlukan xlrd. Pasang dependensi Python atau simpan sebagai .xlsx.")
        with open(path, "rb") as source:
            book = xlrd.open_workbook(file_contents=source.read())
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
