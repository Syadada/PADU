import sys
import os
import json
import base64
import duckdb
import re
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from missing_values import data_columns, column_positions, prepare_quality_view, quality_summaries, page_findings
from metadata_checks import active_variables, compile_checks

# Muat Kamus Sinonim Semantik Dinamis dari Engine Pelatihan Metadata
DYNAMIC_SYNONYMS_MAP = {}
try:
    _syn_path = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'storage', 'app', 'bast_metadata', 'semantic_synonyms.json')
    if os.path.exists(_syn_path):
        with open(_syn_path, 'r', encoding='utf-8') as _sf:
            _syn_data = json.load(_sf)
            DYNAMIC_SYNONYMS_MAP = _syn_data.get('synonyms', {})
except Exception:
    pass

def load_catalog_synonyms():
    """Include active uploaded codebooks without changing the legacy registry."""
    root = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                        'storage', 'app', 'bast_metadata')
    catalog_path = os.path.join(root, 'catalog.json')
    if not os.path.isfile(catalog_path):
        return
    try:
        with open(catalog_path, encoding='utf-8') as f:
            catalog = json.load(f)
        if not catalog.get('legacy_dtsen', {}).get('active'):
            DYNAMIC_SYNONYMS_MAP.clear()
        for catalog_id, item in catalog.items():
            if not item.get('active'):
                continue
            filename = ('active_rules.json' if catalog_id == 'legacy_dtsen' else
                        'podes_2021_dictionary.json' if catalog_id == 'legacy_podes' else
                        os.path.join('versions', catalog_id + '.json'))
            path = os.path.join(root, filename)
            if not os.path.isfile(path):
                continue
            with open(path, encoding='utf-8') as f:
                rules = json.load(f)
            variables = (v for ds in rules.get('datasets', {}).values()
                         for v in ds.get('variables', []))
            if 'datasets' not in rules:
                variables = iter(rules.get('variables', {}).values())
            for variable in variables:
                key = str(variable.get('key') or variable.get('code') or '').strip().lower()
                if not key:
                    continue
                label = str(variable.get('label') or '').strip()
                aliases = [key]
                if label.lower() not in ('variabel belum dipetakan', 'belum dipetakan', key):
                    aliases.append(label)
                aliases.extend(variable.get('raw_aliases') or [])
                aliases.extend(variable.get('aliases') or [])
                mapped = DYNAMIC_SYNONYMS_MAP.setdefault(key, [])
                for alias in aliases:
                    phrase = str(alias or '').strip().lower()
                    if phrase and phrase not in mapped:
                        mapped.append(phrase)
    except (OSError, ValueError, TypeError, AttributeError):
        pass


load_catalog_synonyms()

def resolve_target_column(key, ex_cols):
    k = str(key).strip().lower()
    if k.startswith('salary_'):
        k = k[7:]
    if k in ex_cols:
        return ex_cols[k]

    # 1. Cek sinonim dinamis dari engine metadata terlatih
    if DYNAMIC_SYNONYMS_MAP:
        k_clean = re.sub(r'[^a-zA-Z0-9_]', '_', k).strip('_')
        for target_col, syn_list in DYNAMIC_SYNONYMS_MAP.items():
            if target_col in ex_cols:
                if k == target_col or k_clean == target_col or k in syn_list or k_clean in syn_list:
                    return ex_cols[target_col]

    syns = {
        'gaji': 'gaji_bulanan', 'pendapatan': 'gaji_bulanan', 'income': 'gaji_bulanan', 'salary': 'gaji_bulanan', 'penghasilan': 'gaji_bulanan', 'upah': 'gaji_bulanan', 'omzet': 'omzet_usaha_utama',
        'gaji_bulanan': 'gaji',
        'desil': 'desil_nasional', 'desil_kesejahteraan': 'desil_nasional', 'desil_nasional': 'desil',
        'jk': 'jenis_kelamin', 'gender': 'jenis_kelamin', 'sex': 'jenis_kelamin', 'kelamin': 'jenis_kelamin',
        'jenis_kelamin': 'jk',
        'pria': 'jenis_kelamin', 'wanita': 'jenis_kelamin', 'perempuan': 'jenis_kelamin', 'laki-laki': 'jenis_kelamin', 'cowok': 'jenis_kelamin', 'cewek': 'jenis_kelamin',
        'nik': 'nomor_induk_kependudukan', 'no_nik': 'nomor_induk_kependudukan', 'nomor_nik': 'nomor_induk_kependudukan',
        'nomor_induk_kependudukan': 'nik',
        'kk': 'nomor_kartu_keluarga', 'no_kk': 'nomor_kartu_keluarga', 'nomor_kk': 'nomor_kartu_keluarga',
        'nomor_kartu_keluarga': 'kk',
        'umur': 'usia', 'age': 'usia',
        'usia': 'umur',
        'pekerjaan': 'status_bekerja', 'status_kerja': 'status_bekerja', 'profesi': 'status_bekerja', 'mata_pencaharian': 'status_bekerja', 'lapangan_usaha': 'status_bekerja',
        'status_bekerja': 'pekerjaan',
        'status_kawin': 'status_pernikahan', 'status_pernikahan': 'status_kawin', 'perkawinan': 'status_kawin', 'status_nikah': 'status_kawin',
        'nama': 'nama_lengkap', 'nama_lengkap': 'nama',
        'provinsi': 'r101n', 'province': 'r101n', 'kode_provinsi': 'r101',
        'kabupaten_kota': 'r102n', 'kabupaten': 'r102n', 'kota': 'r102n', 'kode_kabupaten_kota': 'r102',
        'kecamatan': 'r103n', 'kode_kecamatan': 'r103',
        'kelurahan_desa': 'r104n', 'desa': 'r104n', 'kelurahan': 'r104n', 'kode_kelurahan_desa': 'r104',
        'hubungan_keluarga': 'status_hubungan_keluarga', 'shdk': 'status_hubungan_keluarga', 'status_hubungan': 'status_hubungan_keluarga', 'posisi_keluarga': 'status_hubungan_keluarga',
        'pendidikan': 'pendidikan_terakhir', 'ijazah': 'ijazah_tertinggi_yang_dimiliki', 'pendidikan_terakhir': 'pendidikan', 'jenjang_pendidikan': 'pendidikan',
        'bansos': 'status_bantuan', 'bantuan': 'status_bantuan', 'bantuan_sosial': 'status_bantuan'
    }
    if k in syns and syns[k] in ex_cols:
        return ex_cols[syns[k]]
    # Only search substrings for longer tokens, and NEVER match small aliases like 'id', 'kk', 'nik'
    if len(k) >= 4:
        for exist_k, exist_name in ex_cols.items():
            if exist_k in ('id', 'nik', 'kk', 'no_kk') or len(exist_k) < 4:
                continue
            if k in exist_k or exist_k in k:
                return exist_name
    return None

def clean_str(val):
    if val is None:
        return ''
    s = str(val).strip()
    return '' if s.lower() in ('none', 'null', 'semua') else s

def fuzzy_word_condition(column, word, enabled=True):
    if not enabled:
        return None
    if not word.isalpha() or len(word) < 5:
        return None
    if any(part in column.lower() for part in ('nik', 'kependudukan', 'kartu_keluarga', 'kode', 'tanggal', 'tgl')):
        return None
    value = f'LOWER(CAST("{column}" AS VARCHAR))'
    words = f"regexp_split_to_array({value}, '[^a-z0-9]+')"
    return f"len(list_filter({words}, lambda token: length(token) BETWEEN {len(word)-1} AND {len(word)+1} AND levenshtein(token, '{word.lower()}') <= 1)) > 0"


def export_column_label(column, labels):
    key = column.lower().strip()
    normalized = re.sub(r'[^a-z0-9]', '', key)
    label = str(labels.get(key) or labels.get(normalized) or '').strip()
    label = re.sub(r'^\s*\d+\.\s*', '', label)
    label = re.sub(r'^' + re.escape(column.upper()) + r'\s*[-–:]\s*', '', label, flags=re.IGNORECASE)
    suffix = f'({column.upper()})'
    if label.lower().endswith(suffix.lower()):
        label = label[:-len(suffix)].strip()
    if not label or label.lower() == key:
        label = ('Kolom belum dipetakan' if re.fullmatch(r'(?:c|col_\d+|column_\d+|unnamed(?:_\d+)?|field_\d+)', key)
                 else ('Variabel belum dipetakan' if re.fullmatch(r'[a-z]{1,6}[0-9]{2,}[a-z0-9_]*', key)
                       else key.replace('_', ' ').replace('-', ' ').title()))
    return f'{label} {suffix}'


def translate_quality_issues(value, labels):
    def replace_missing(match):
        return match.group(1) + export_column_label(match.group(2), labels)
    return re.sub(r'(\[KOSONG\]\s+)([A-Za-z][A-Za-z0-9_]*)', replace_missing, value or '')


def export_progress(params, percent, message, rows=None):
    path = params.get('progress_path')
    if not path:
        return
    event = {'percent': percent, 'message': message}
    if rows is not None:
        event['rows'] = rows
    try:
        with open(path, 'w', encoding='utf-8') as target:
            json.dump(event, target, ensure_ascii=False)
    except OSError:
        pass


def translate_export_quality_column(path, issue_header, labels, progress=None):
    import csv
    temp_path = path + '.qc-tmp'
    with open(path, encoding='utf-8-sig', newline='') as source, \
            open(temp_path, 'w', encoding='utf-8', newline='') as target:
        reader = csv.reader(source)
        writer = csv.writer(target)
        header = next(reader, [])
        issue_index = next((i for i, name in enumerate(header) if name == issue_header), None)
        writer.writerow(header)
        for count, row in enumerate(reader, 1):
            if issue_index is not None and issue_index < len(row):
                row[issue_index] = translate_quality_issues(row[issue_index], labels)
            writer.writerow(row)
            if progress and count % 10000 == 0:
                progress(count)
    os.replace(temp_path, path)


def write_qc_report(con, table_ref, where_sql, columns, report_path, labels=None, progress=None):
    id_col = columns.get('id')
    status_col = columns.get('quality_status')
    issues_col = columns.get('quality_issues')
    if not report_path or not id_col or not status_col or not issues_col:
        return False
    quoted = lambda name: '"' + name.replace('"', '""') + '"'
    query = (
        f"SELECT CAST({quoted(id_col)} AS VARCHAR), "
        f"COALESCE(CAST({quoted(status_col)} AS VARCHAR), 'Tidak tersedia'), "
        f"COALESCE(CAST({quoted(issues_col)} AS VARCHAR), 'Tidak ada temuan') "
        f"FROM {table_ref}{where_sql} ORDER BY {quoted(id_col)}"
    )
    result = con.execute(query)
    with open(report_path, 'w', encoding='utf-8', newline='') as report:
        report.write("LAPORAN PEMERIKSAAN KUALITAS DATA\n")
        report.write("ID\tSTATUS QC\tRINCIAN TEMUAN\n")
        count = 0
        while True:
            batch = result.fetchmany(5000)
            if not batch:
                break
            for row_id, status, issues in batch:
                report.write(f"{row_id}\t{status}\t{translate_quality_issues(issues, labels or {})}\n")
            count += len(batch)
            if progress:
                progress(count)
    return True


def write_formatted_excel(csv_path, excel_path, progress=None):
    import csv
    from itertools import chain, islice
    from openpyxl import Workbook
    from openpyxl.cell import WriteOnlyCell
    from openpyxl.styles import Alignment
    from openpyxl.utils import get_column_letter

    wb = Workbook(write_only=True)
    ws = wb.create_sheet(title="Hasil Pencarian DTSEN")
    ws.freeze_panes = "A2"
    ws.sheet_format.defaultRowHeight = 18
    with open(csv_path, encoding="utf-8", newline="") as source:
        reader = csv.reader(source)
        header = next(reader, None)
        if not header:
            wb.close()
            raise ValueError("Berkas ekspor tidak memiliki kolom")
        sample = list(islice(reader, 200))
        for index, title in enumerate(header):
            lengths = [len(str(title))] + [len(str(row[index])) for row in sample if index < len(row)]
            ws.column_dimensions[get_column_letter(index + 1)].width = min(60, max(16, max(lengths) + 3))
        ws.row_dimensions[1].height = 34
        cells = []
        for title in header:
            cell = WriteOnlyCell(ws, value=title)
            cell.alignment = Alignment(vertical="center", wrap_text=True)
            cells.append(cell)
        ws.append(cells)
        row_count = 1
        for row in chain(sample, reader):
            ws.append(row)
            row_count += 1
            if progress and row_count % 5000 == 0:
                progress(row_count - 1)
        ws.auto_filter.ref = f"A1:{get_column_letter(len(header))}{row_count}"
    wb.save(excel_path)
    wb.close()


def matching_search_columns(con, table_ref, where_sql, columns, search):
    """Find data columns containing search terms across all matching rows."""
    stop = {'dan', 'yang', 'dari', 'pada', 'untuk', 'dengan', 'atau', 'cari',
            'data', 'penduduk', 'orang', 'warga', 'status', 'wilayah', 'daerah',
            'provinsi', 'kabupaten', 'kota', 'kecamatan', 'desa', 'kelurahan',
            'alamat', 'tolong', 'saya', 'tampilkan', 'semua'}
    terms = list(dict.fromkeys(t for t in re.findall(r'[^\W_]+', search.lower())
                               if len(t) >= 3 and t not in stop))[:12]
    if not terms:
        return []
    candidates = [c for c in columns if c.lower() not in
                  {'id', 'quality_issues', 'quality_status', 'extra_attributes', 'created_at', 'updated_at'}]
    matches = []
    # Small batches keep the aggregate query manageable for wide datasets.
    for start in range(0, len(candidates), 32):
        batch = candidates[start:start + 32]
        expressions = []
        for column in batch:
            quoted = '"' + column.replace('"', '""') + '"'
            value = f'LOWER(CAST({quoted} AS VARCHAR))'
            conditions = []
            for term in terms:
                literal = term.replace("'", "''")
                conditions.append(f"contains({value}, '{literal}')")
                fuzzy = fuzzy_word_condition(column.replace('"', '""'), term)
                if fuzzy:
                    conditions.append(fuzzy)
            expressions.append('bool_or(' + ' OR '.join(conditions) + ')')
        flags = con.execute('SELECT ' + ', '.join(expressions) + f' FROM {table_ref}{where_sql}').fetchone()
        matches.extend(column for column, flag in zip(batch, flags) if flag)
    return matches


def filtered_variable_columns(filters, existing_cols):
    if not isinstance(filters, dict):
        return []
    aliases = {
        'desil': 'desil_nasional',
        'provinsi': 'r101n', 'province': 'r101n', 'kode_provinsi': 'r101',
        'kabupaten_kota': 'r102n', 'kabupaten': 'r102n', 'kota': 'r102n', 'kode_kabupaten_kota': 'r102',
        'kecamatan': 'r103n', 'kode_kecamatan': 'r103',
        'kelurahan_desa': 'r104n', 'desa': 'r104n', 'kelurahan': 'r104n', 'kode_kelurahan_desa': 'r104',
        'filter_col': ''
    }
    found = []
    for key, value in filters.items():
        key = str(key).lower()
        if key == 'filter_col':
            if not clean_str(filters.get('filter_val')):
                continue
            key = clean_str(value).lower()
        elif not clean_str(value):
            continue
        target = key if key in existing_cols else aliases.get(key, '')
        if target in existing_cols and target not in ('id', 'quality_issues', 'extra_attributes'):
            found.append(existing_cols[target])
    return list(dict.fromkeys(found))


def parse_semantic_nlq(search_str, existing_cols, table_ref, allow_fuzzy=False):
    if not search_str or len(search_str.strip()) < 2:
        return None, [], None, None
    
    q_low = search_str.lower().strip()
    col_map = {c.lower(): c for c in existing_cols.values()}
    
    clauses = []
    having_clauses = []
    tags = []
    is_kk_scope = False
    
    cleaned_for_residuals = q_low

    def strip_from_residual(pattern):
        nonlocal cleaned_for_residuals
        cleaned_for_residuals = re.sub(pattern, ' ', cleaned_for_residuals)

    def find_col(hints):
        for hint in hints:
            if hint in col_map:
                return col_map[hint]
        # Cek kecocokan sinonim semantik dari registry variabel dinamis
        if DYNAMIC_SYNONYMS_MAP:
            for hint in hints:
                for target_k, synonyms_list in DYNAMIC_SYNONYMS_MAP.items():
                    if target_k in col_map and (hint == target_k or hint in synonyms_list):
                        return col_map[target_k]
        for hint in hints:
            for c_low, c_orig in col_map.items():
                if hint == c_low or hint in c_low:
                    return c_orig
        return None

    def find_all_cols(hints):
        matched = []
        for hint in hints:
            for c_low, c_orig in col_map.items():
                if (hint == c_low or hint in c_low) and c_orig not in matched:
                    matched.append(c_orig)
        if DYNAMIC_SYNONYMS_MAP:
            for hint in hints:
                for target_k, synonyms_list in DYNAMIC_SYNONYMS_MAP.items():
                    if target_k in col_map and (hint == target_k or hint in synonyms_list):
                        c_orig = col_map[target_k]
                        if c_orig not in matched:
                            matched.append(c_orig)
        return matched

    # 0. Check for Sort / Order instructions FIRST (so 'urutkan per kk' is stripped before kk_scope check)
    nlq_order = None
    sort_rules = [
        # KK (Per KK / Nomor KK Sama)
        (r'\b(?:urutkan|susun|kelompokkan|sort)\s*(?:per\s+)?(?:berdasarkan\s+)?(?:nomor\s+)?kk(?:\s+yang\s+sama)?\b|\b(?:berdasarkan|sesuai)\s+(?:nomor\s+)?kk(?:\s+yang\s+sama)?\b|\b(?:nomor\s+)?kk\s+yang\s+sama\b',
         'kk_asc', 'Urutan: Nomor KK Sama (Per KK)'),
        (r'\b(?:urutkan\s+)?(?:nomor\s+)?kk\s+(?:terbesar|tertinggi|9\s*-\s*0|z\s*-\s*a)\b',
         'kk_desc', 'Urutan: Nomor KK (9 - 0)'),

        # Gaji / Pendapatan
        (r'\b(?:urutkan\s+)?(?:gaji|penghasilan|pendapatan)\s+(?:tertinggi|terbesar|maksimal|paling\s+tinggi|paling\s+besar)\b|\b(?:terkaya|paling\s+kaya)\b',
         'gaji_desc', 'Urutan: Gaji Tertinggi'),
        (r'\b(?:urutkan\s+)?(?:gaji|penghasilan|pendapatan)\s+(?:terendah|terkecil|minimal|paling\s+rendah|paling\s+kecil)\b|\b(?:termiskin|paling\s+miskin)\b',
         'gaji_asc', 'Urutan: Gaji Terendah'),

        # Usia / Umur
        (r'\b(?:urutkan\s+)?(?:usia|umur)\s+(?:tertua|paling\s+tua|maksimal)\b|\b(?:paling\s+tua|dari\s+yang\s+tertua)\b',
         'usia_desc', 'Urutan: Usia Tertua'),
        (r'\b(?:urutkan\s+)?(?:usia|umur)\s+(?:termuda|paling\s+muda|minimal)\b|\b(?:paling\s+muda|dari\s+yang\s+termuda)\b',
         'usia_asc', 'Urutan: Usia Termuda'),

        # Nama
        (r'\b(?:urutkan\s+)?nama\s*(?:a\s*-\s*z|a\s+ke\s+z|a\s+sampai\s+z|abjad|alfabet)\b|\b(?:urutkan\s+(?:berdasarkan\s+)?nama|sesuai\s+abjad)\b',
         'nama_asc', 'Urutan: Nama (A - Z)'),
        (r'\b(?:urutkan\s+)?nama\s*(?:z\s*-\s*a|z\s+ke\s+a|z\s+sampai\s+a|terbalik)\b|\bnama\s+terbalik\b',
         'nama_desc', 'Urutan: Nama (Z - A)'),

        # Desil
        (r'\b(?:urutkan\s+)?desil\s+(?:terendah|1\s+sampai\s+10|dari\s+1)\b',
         'desil_asc', 'Urutan: Desil Terendah (1 - 10)'),
        (r'\b(?:urutkan\s+)?desil\s+(?:tertinggi|10\s+sampai\s+1)\b',
         'desil_desc', 'Urutan: Desil Tertinggi (10 - 1)'),

        # NIK
        (r'\b(?:urutkan\s+)?nik\s*(?:0\s*-\s*9|kecil\s+ke\s+besar)\b|\burutkan\s+(?:berdasarkan\s+)?nik\b',
         'nik_asc', 'Urutan: NIK (0 - 9)'),
        (r'\b(?:urutkan\s+)?nik\s*(?:9\s*-\s*0|besar\s+ke\s+kecil)\b',
         'nik_desc', 'Urutan: NIK (9 - 0)'),

        # Wilayah / Kecamatan
        (r'\b(?:urutkan\s+(?:berdasarkan\s+)?(?:wilayah|kecamatan|daerah))\b',
         'wilayah_asc', 'Urutan: Wilayah / Kecamatan (A - Z)'),

        # Tanggal Lahir
        (r'\b(?:urutkan\s+)?(?:tgl|tanggal)\s+lahir\s+(?:tertua|terlama)\b',
         'tgl_asc', 'Urutan: Tanggal Lahir (Tertua)'),
        (r'\b(?:urutkan\s+)?(?:tgl|tanggal)\s+lahir\s+(?:termuda|terbaru)\b',
         'tgl_desc', 'Urutan: Tanggal Lahir (Termuda)'),

        # Waktu Input / ID
        (r'\b(?:urutkan\s+)?(?:input\s+)?terbaru\b',
         'id_desc', 'Urutan: Input Terbaru'),
        (r'\b(?:urutkan\s+)?(?:input\s+)?terlama\b',
         'id_asc', 'Urutan: Input Terlama')
    ]

    for pattern, order_val, tag_title in sort_rules:
        if re.search(pattern, q_low):
            nlq_order = order_val
            tags.append(tag_title)
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:urutkan|urut|susun|berdasarkan|kelompokkan|kelompok|sort)\b')
            q_low = re.sub(pattern, ' ', q_low)
            q_low = re.sub(r'\b(?:urutkan|urut|susun|berdasarkan|kelompokkan|kelompok|sort)\b', ' ', q_low)
            break

    # 0b. Check for KK Scope trigger
    if any(k in q_low for k in ['per kk', 'dalam satu kk', 'per keluarga', 'tiap kk', 'tiap keluarga', 'dalam 1 kk', '1 kk', 'satu kk']):
        is_kk_scope = True
        strip_from_residual(r'\b(?:per|dalam|tiap|satu)?\s*(?:kk|keluarga|rumah\s*tangga)\b')

    # Early strip of conversational request verbs & introductory filler
    strip_from_residual(r'\b(?:tolong|mohon|coba|bisakah|bisa|minta|berikan|ambilkan|sajikan|saringkan|saring|filterkan|filter|carikan|cari|tampilkan|lihatkan|lihat|munculkan|temukan)\b')
    strip_from_residual(r'\b(?:data|daftar|tabel|rekapan|informasi|laporan|hasil|total|jumlah|orang|warga|penduduk|masyarakat|jiwa|individu)\b')

    # 1. Gaji & Omzet Usaha FIRST (so "di atas 10 juta" doesn't get consumed by "di <wilayah>")
    gaji_col = find_col(['gaji_bulanan', 'gaji', 'omzet_usaha_utama', 'penghasilan', 'pendapatan', 'upah'])
    
    # Range: gaji antara 2 juta sampai 5 juta, or 2 - 5 juta
    gaji_range = re.search(r'(?:gaji|penghasilan|pendapatan|omzet|upah)?\s*(?:antara\s+)?(\d+(?:[.,]\d+)?)\s*(?:jt|juta|rb|ribu)?\s*(?:sampai|-|s/d|hingga)\s*(\d+(?:[.,]\d+)?)\s*(juta|jt|ribu|rb)\b', q_low)
    # Bound / Single: di bawah 3 juta, kurang dari 2 jt, maksimal 5 jt, di atas 10 juta, minimal 3 jt, gaji 5 juta
    gaji_single = re.search(r'(?:gaji|penghasilan|pendapatan|omzet|upah)?\s*(di\s+bawah|kurang\s+dari|maksimal|paling\s+banyak|<=|<|di\s+atas|lebih\s+dari|minimal|paling\s+sedikit|>=|>)?\s*(\d+(?:[.,]\d+)?)\s*(juta|jt|ribu|rb)\b', q_low)
    
    if gaji_range and any(k in q_low for k in ['gaji', 'omzet', 'penghasilan', 'pendapatan', 'upah', 'juta', 'jt', 'ribu', 'rb']):
        raw_v1 = float(gaji_range.group(1).replace(',', '.'))
        raw_v2 = float(gaji_range.group(2).replace(',', '.'))
        unit = (gaji_range.group(3) or '').lower()
        multiplier = 1000000 if unit in ('juta', 'jt') else (1000 if unit in ('ribu', 'rb') else 1)
        val1 = raw_v1 * multiplier if raw_v1 < 10000 else raw_v1
        val2 = raw_v2 * multiplier if raw_v2 < 10000 else raw_v2
        if val1 > val2:
            val1, val2 = val2, val1
        if gaji_col:
            clauses.append(f'COALESCE(TRY_CAST("{gaji_col}" AS DOUBLE), 0) BETWEEN {val1} AND {val2}')
            tags.append(f'Pendapatan: Rp {int(val1):,} - Rp {int(val2):,}')
        else:
            tags.append(f'Pendapatan: Rp {int(val1):,} - Rp {int(val2):,} (Kolom N/A)')
        strip_from_residual(re.escape(gaji_range.group(0)))
    elif gaji_single and any(k in q_low for k in ['gaji', 'omzet', 'penghasilan', 'pendapatan', 'upah', 'juta', 'jt', 'ribu', 'rb']):
        raw_op = (gaji_single.group(1) or '').strip()
        raw_num = float(gaji_single.group(2).replace(',', '.'))
        unit = (gaji_single.group(3) or '').lower()
        multiplier = 1000000 if unit in ('juta', 'jt') else (1000 if unit in ('ribu', 'rb') else 1)
        gaji_val = raw_num * multiplier if raw_num < 10000 else raw_num
        
        is_upper_bound = any(k in raw_op for k in ['bawah', 'kurang', 'maksimal', 'paling banyak', '<', '<='])
        sql_op = '<=' if is_upper_bound else '>='
        tag_sym = '≤' if is_upper_bound else '≥'
        
        if gaji_col:
            clauses.append(f'COALESCE(TRY_CAST("{gaji_col}" AS DOUBLE), 0) {sql_op} {gaji_val}')
            tags.append(f'Pendapatan: {tag_sym} Rp {int(gaji_val):,}')
        else:
            tags.append(f'Pendapatan: {tag_sym} Rp {int(gaji_val):,} (Kolom N/A)')
        strip_from_residual(re.escape(gaji_single.group(0)))

    strip_from_residual(r'\b(?:gaji|penghasilan|pendapatan|omzet|upah)\b')
    strip_from_residual(r'\b(?:di\s+atas|lebih\s+dari|di\s+bawah|kurang\s+dari|maksimal|minimal|paling\s+sedikit|paling\s+banyak|antara|sampai|hingga|s/d)\b')

    # 2. Wilayah / Lokasi Explicit
    wilayah_cols = find_all_cols(['kecamatan', 'kabupaten_kota', 'kabupaten', 'kota', 'provinsi', 'desa_kelurahan', 'kelurahan_desa', 'desa', 'kelurahan', 'alamat'])
    
    domain_boundaries = (
        r'dan|dengan|yang|status|gaji|pendapatan|penghasilan|omzet|upah|pendidikan|desil|kk|keluarga|'
        r'umur|usia|tahun|thn|punya|memiliki|atap|dinding|lantai|rumah|aset|kendaraan|mobil|motor|'
        r'sepeda|ternak|sapi|kambing|ayam|jenis|kelamin|gender|jk|laki|pria|perempuan|wanita|'
        r'kepala|istri|anak|suami|menikah|kawin|cerai|lajang|single|bujang|sd|smp|sma|smk|diploma|'
        r'sarjana|s1|s2|s3|kuliah|pekerjaan|profesi|bekerja|kerja|petani|nelayan|pedagang|buruh|karyawan|pns|'
        r'bansos|bantuan|penerima|pkh|bpnt|blt|pbi|kis|air|pdam|sumur|wc|jamban|kloset|listrik|pln|daya|'
        r'stunting|gizi|disabilitas|lansia|balita|miskin|rentan|mampu|urutkan|susun|kelompokkan|sort|sesuai|berdasarkan|'
        r'tolong|mohon|cari|carikan|tampilkan|lihat|daftar|semua|saja|hanya|$'
    )
    
    w_match = re.search(rf'\b(?:di\s+wilayah|di\s+daerah|di\s+kecamatan|di\s+kabupaten|di\s+kota|di\s+provinsi|di\s+desa|di\s+kelurahan|wilayah|daerah|kecamatan|kabupaten|kota|provinsi|desa|kelurahan)\s+([a-z0-9\s]+?)(?:(?=\s+(?:{domain_boundaries}))|$)', q_low)
    found_wilayah = None
    if w_match:
        raw_val = w_match.group(1).strip()
        if raw_val and len(raw_val) >= 2 and not raw_val.startswith(('atas', 'bawah', 'antara', 'luar', 'dalam', 'yang', 'dan', 'dengan', 'ada', 'mana')):
            found_wilayah = raw_val
            strip_from_residual(re.escape(w_match.group(0)))
    
    if not found_wilayah:
        di_match = re.search(rf'\bdi\s+([a-z0-9\s]+?)(?:(?=\s+(?:{domain_boundaries}))|$)', q_low)
        if di_match:
            raw_val = di_match.group(1).strip()
            if raw_val and len(raw_val) >= 2 and not raw_val.startswith(('atas', 'bawah', 'antara', 'luar', 'dalam', 'samping', 'yang', 'dan', 'dengan', 'mana')):
                found_wilayah = raw_val
                strip_from_residual(re.escape(di_match.group(0)))

    if found_wilayah and wilayah_cols:
        clean_w = found_wilayah.replace("'", "''")
        no_space_w = clean_w.replace(" ", "")
        w_terms = [f'LOWER(CAST("{wc}" AS VARCHAR)) LIKE \'%{clean_w}%\'' for wc in wilayah_cols]
        if len(clean_w.split()) > 1:
            w_terms.extend([f'REPLACE(LOWER(CAST("{wc}" AS VARCHAR)), \' \', \'\') LIKE \'%{no_space_w}%\'' for wc in wilayah_cols])
        if w_terms:
            clauses.append('(' + ' OR '.join(w_terms) + ')')
            tags.append(f'Wilayah: {found_wilayah.title()}')
    elif found_wilayah:
        strip_from_residual(re.escape(found_wilayah))
    strip_from_residual(r'\b(?:wilayah|daerah|kecamatan|kabupaten|kota|provinsi|desa|kelurahan|alamat)\b')

    # 3. Gender & Count in KK / Individual (Comprehensive Synonyms: Wanita = Perempuan, Pria = Laki-laki)
    p_num = re.search(r'(?:minimal|paling sedikit|di atas|>=)?\s*(\d+)\s*(?:orang\s*)?(?:perempuan|wanita|cewek|ibu-ibu|female)', q_low)
    l_num = re.search(r'(?:minimal|paling sedikit|di atas|>=)?\s*(\d+)\s*(?:orang\s*)?(?:laki-laki|laki|pria|cowok|bapak-bapak|male)', q_low)
    jk_col = find_col(['jenis_kelamin', 'jk', 'gender', 'sex', 'kelamin'])

    if jk_col:
        female_cond = f'(LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%perempuan%\' OR LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%wanita%\' OR LOWER(TRIM(CAST("{jk_col}" AS VARCHAR))) IN (\'p\', \'w\', \'female\'))'
        male_cond = f'(LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%laki%\' OR LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%pria%\' OR LOWER(TRIM(CAST("{jk_col}" AS VARCHAR))) IN (\'l\', \'m\', \'male\'))'

        if p_num and (is_kk_scope or 'kk' in q_low or 'keluarga' in q_low):
            val = p_num.group(1)
            having_clauses.append(f'COUNT(CASE WHEN {female_cond} THEN 1 END) >= {val}')
            tags.append(f'Perempuan / Wanita dalam KK: ≥ {val} orang')
            is_kk_scope = True
            strip_from_residual(re.escape(p_num.group(0)))
        elif l_num and (is_kk_scope or 'kk' in q_low or 'keluarga' in q_low):
            val = l_num.group(1)
            having_clauses.append(f'COUNT(CASE WHEN {male_cond} THEN 1 END) >= {val}')
            tags.append(f'Laki-laki / Pria dalam KK: ≥ {val} orang')
            is_kk_scope = True
            strip_from_residual(re.escape(l_num.group(0)))
        elif 'perempuan per kk' in q_low or 'wanita per kk' in q_low:
            having_clauses.append(f'COUNT(CASE WHEN {female_cond} THEN 1 END) >= 1')
            tags.append('Memiliki Anggota Perempuan / Wanita dalam KK')
            is_kk_scope = True
            strip_from_residual(r'\b(?:perempuan|wanita)\s+per\s+kk\b')
        else:
            m_p = re.search(r'\b(perempuan|wanita|cewek|ibu-ibu|female|putri)\b', q_low)
            m_l = re.search(r'\b(laki-laki|laki|pria|cowok|bapak-bapak|male|putra)\b', q_low)
            if m_p and not m_l:
                clauses.append(female_cond)
                tags.append('Jenis Kelamin: Perempuan / Wanita')
                strip_from_residual(r'\b(?:jenis\s+kelamin\s*)?(?:perempuan|wanita|cewek|ibu-ibu|female|putri)\b')
            elif m_l and not m_p:
                clauses.append(male_cond)
                tags.append('Jenis Kelamin: Laki-laki / Pria')
                strip_from_residual(r'\b(?:jenis\s+kelamin\s*)?(?:laki-laki|laki|pria|cowok|bapak-bapak|male|putra)\b')
    strip_from_residual(r'\b(?:jenis\s+kelamin|gender|jk|kelamin)\b')

    # 4. Status Hubungan Keluarga (SHDK)
    shdk_col = find_col(['status_hubungan_keluarga', 'shdk', 'hubungan_keluarga', 'status_hubungan', 'posisi_keluarga'])
    shdk_map = [
        (r'\b(?:kepala\s+keluarga|kepala\s+kk|kpl\s+keluarga|kepala\s+rumah\s+tangga|krt)\b', 'kepala', 'Kepala Keluarga'),
        (r'\b(?:istri|nyonya)\b', 'istri', 'Istri'),
        (r'\b(?:anak|anak\s+kandung|anak\s+angkat|anak\s+tiri)\b', 'anak', 'Anak'),
        (r'\b(?:orang\s*tua|mertua|ayah|ibu\s+kandung)\b', 'orang tua', 'Orang Tua / Mertua'),
        (r'\bcucu\b', 'cucu', 'Cucu'),
        (r'\b(?:famili|famili\s+lain|kerabat)\b', 'famili', 'Famili Lain'),
        (r'\b(?:pembantu|sopir|art|asisten\s+rumah\s+tangga)\b', 'pembantu', 'Pembantu / ART')
    ]
    for pattern, val_match, tag_name in shdk_map:
        if re.search(pattern, q_low):
            if shdk_col:
                if val_match == 'kepala':
                    clauses.append(f'(LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%kepala%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) = \'krt\')')
                elif val_match == 'anak':
                    clauses.append(f'(LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%anak%\' AND LOWER(CAST("{shdk_col}" AS VARCHAR)) NOT LIKE \'%anak buah%\')')
                elif val_match == 'orang tua':
                    clauses.append(f'(LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%orang tua%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%mertua%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%ayah%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%ibu%\')')
                elif val_match == 'famili':
                    clauses.append(f'(LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%famili%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%kerabat%\')')
                elif val_match == 'pembantu':
                    clauses.append(f'(LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%pembantu%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%sopir%\' OR LOWER(CAST("{shdk_col}" AS VARCHAR)) = \'art\')')
                else:
                    clauses.append(f'LOWER(CAST("{shdk_col}" AS VARCHAR)) LIKE \'%{val_match}%\'')
                tags.append(f'SHDK: {tag_name}')
            else:
                tags.append(f'SHDK: {tag_name} (Kolom N/A)')
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:status\s+hubungan(?:\s+keluarga)?|hubungan\s+keluarga|posisi\s+keluarga|shdk|sebagai|anggota\s+keluarga)\b')
            break
    strip_from_residual(r'\b(?:status\s+hubungan(?:\s+keluarga)?|hubungan\s+keluarga|posisi\s+keluarga|shdk|sebagai|anggota\s+keluarga)\b')

    # 5. Status Perkawinan (Status Kawin & Sinonim)
    kawin_col = find_col(['status_kawin', 'status_pernikahan', 'perkawinan', 'status_nikah'])
    m_bk = re.search(r'\b(?:belum\s+(?:menikah|kawin|nikah)|lajang|single|bujang|gadis|tidak\s+kawin)\b', q_low)
    m_cm = re.search(r'\b(?:cerai\s+mati|janda|duda)\b', q_low)
    m_ch = re.search(r'\b(?:cerai\s+hidup)\b', q_low)
    m_c = re.search(r'\b(?:cerai|bercerai)\b', q_low)
    m_k = re.search(r'\b(?:sudah\s+(?:menikah|kawin|nikah)|menikah|kawin|nikah|berkeluarga|beristri|bersuami)\b', q_low)

    if m_bk:
        if kawin_col:
            clauses.append(f'(LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%belum%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%lajang%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%single%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%bujang%\')')
            tags.append('Status: Belum Kawin / Lajang')
        else:
            tags.append('Status: Belum Kawin / Lajang (Kolom N/A)')
        strip_from_residual(m_bk.group(0))
    elif m_cm:
        if kawin_col:
            clauses.append(f'(LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%mati%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%janda%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%duda%\')')
            tags.append('Status: Cerai Mati / Janda / Duda')
        else:
            tags.append('Status: Cerai Mati (Kolom N/A)')
        strip_from_residual(m_cm.group(0))
    elif m_ch:
        if kawin_col:
            clauses.append(f'LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%cerai hidup%\'')
            tags.append('Status: Cerai Hidup')
        else:
            tags.append('Status: Cerai Hidup (Kolom N/A)')
        strip_from_residual(m_ch.group(0))
    elif m_c:
        if kawin_col:
            clauses.append(f'(LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%cerai%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%janda%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%duda%\')')
            tags.append('Status: Cerai / Janda / Duda')
        else:
            tags.append('Status: Cerai (Kolom N/A)')
        strip_from_residual(m_c.group(0))
    elif m_k:
        if kawin_col:
            clauses.append(f'((LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%kawin%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%nikah%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%menikah%\' OR LOWER(CAST("{kawin_col}" AS VARCHAR)) LIKE \'%berkeluarga%\') AND LOWER(CAST("{kawin_col}" AS VARCHAR)) NOT LIKE \'%belum%\')')
            tags.append('Status: Sudah Menikah / Kawin')
        else:
            tags.append('Status: Sudah Menikah (Kolom N/A)')
        strip_from_residual(m_k.group(0))
    strip_from_residual(r'\b(?:status\s+(?:perkawinan|pernikahan|kawin|nikah)|perkawinan|pernikahan|status\s+nikah|status\s+kawin|status|kawin|nikah)\b')

    # 6. Usia & Kelompok Umur
    usia_col = find_col(['usia', 'umur', 'tanggal_lahir'])
    age_range_match = re.search(r'\b(?:usia|umur)?\s*(?:antara\s+)?(\d+)\s*(?:sampai|-|s/d|hingga)\s*(\d+)\s*(?:tahun|thn)?\b', q_low)
    age_op_match = re.search(r'\b(?:usia|umur)\s*(di\s+atas|lebih\s+dari|minimal|paling\s+sedikit|>=|>|di\s+bawah|kurang\s+dari|maksimal|paling\s+banyak|<=|<|=)?\s*(\d+)\s*(?:tahun|thn)?\b', q_low)
    
    if age_range_match and any(k in q_low for k in ['usia', 'umur', 'tahun', 'thn']):
        v1 = int(age_range_match.group(1))
        v2 = int(age_range_match.group(2))
        if v1 > v2: v1, v2 = v2, v1
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) BETWEEN {v1} AND {v2}')
            tags.append(f'Usia: {v1} - {v2} thn')
        else:
            tags.append(f'Usia: {v1} - {v2} thn (Kolom Usia N/A)')
        strip_from_residual(re.escape(age_range_match.group(0)))
    elif age_op_match:
        raw_op = (age_op_match.group(1) or '').strip()
        v1 = age_op_match.group(2)
        if any(k in raw_op for k in ['bawah', 'kurang', 'maksimal', 'paling banyak', '<', '<=']):
            sql_op, tag_op = '<=', '≤'
        elif any(k in raw_op for k in ['atas', 'lebih', 'minimal', 'paling sedikit', '>', '>=']):
            sql_op, tag_op = '>=', '≥'
        else:
            sql_op, tag_op = '=', ''
        
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) {sql_op} {v1}')
            tags.append(f'Usia: {tag_op} {v1} thn'.replace('  ', ' '))
        else:
            tags.append(f'Usia: {tag_op} {v1} thn (Kolom Usia N/A)'.replace('  ', ' '))
        strip_from_residual(re.escape(age_op_match.group(0)))

    # Age groups
    if re.search(r'\b(?:lansia|manula|lanjut\s+usia|kakek|nenek|sepuh)\b', q_low):
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) >= 60')
            tags.append('Kelompok: Lansia (≥ 60 thn)')
        else:
            tags.append('Kelompok: Lansia (Kolom Usia N/A)')
        strip_from_residual(r'\b(?:lansia|manula|lanjut\s+usia|kakek|nenek|sepuh)\b')
    elif re.search(r'\b(?:balita|baduta|bayi)\b', q_low):
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) <= 5')
            tags.append('Kelompok: Balita (≤ 5 thn)')
        else:
            tags.append('Kelompok: Balita (Kolom Usia N/A)')
        strip_from_residual(r'\b(?:balita|baduta|bayi)\b')
    elif re.search(r'\b(?:remaja|pemuda|abg)\b', q_low):
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) BETWEEN 12 AND 25')
            tags.append('Kelompok: Remaja / Pemuda (12-25 thn)')
        else:
            tags.append('Kelompok: Remaja (Kolom Usia N/A)')
        strip_from_residual(r'\b(?:remaja|pemuda|abg)\b')
    elif re.search(r'\b(?:usia\s+produktif|usia\s+kerja|dewasa)\b', q_low):
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) BETWEEN 15 AND 64')
            tags.append('Kelompok: Usia Produktif (15-64 thn)')
        else:
            tags.append('Kelompok: Usia Produktif (Kolom Usia N/A)')
        strip_from_residual(r'\b(?:usia\s+produktif|usia\s+kerja|dewasa)\b')
    elif re.search(r'\b(?:anak-anak|anak)\b', q_low) and not shdk_col:
        if usia_col:
            clauses.append(f'TRY_CAST("{usia_col}" AS INTEGER) < 18')
            tags.append('Kelompok: Anak-anak (< 18 thn)')
        strip_from_residual(r'\b(?:anak-anak|anak)\b')

    strip_from_residual(r'\b(?:usia|umur|tahun|thn)\b')
    strip_from_residual(r'\b(?:di\s+atas|lebih\s+dari|di\s+bawah|kurang\s+dari|antara|sampai|hingga|minimal|maksimal)\b')

    # 7. Pendidikan
    pdd_col = find_col(['ijazah_tertinggi_yang_dimiliki', 'pendidikan_akhir_ktp', 'pendidikan', 'ijazah', 'pendidikan_terakhir', 'jenjang_tertinggi_yang_diduduki'])
    pdd_rules = [
        (r'\b(?:tidak\s+sekolah|belum\s+sekolah|putus\s+sekolah|tanpa\s+ijazah|belum\s+tamat\s+sd|tidak\s+tamat\s+sd)\b', 'tidak', 'Tidak / Belum Sekolah'),
        (r'\b(?:sd|sekolah\s+dasar|mi|madrasah\s+ibtidaiyah|paket\s+a)\b', 'sd', 'SD / Sederajat'),
        (r'\b(?:smp|sltp|mts|madrasah\s+tsanawiyah|menengah\s+pertama|paket\s+b)\b', 'smp', 'SMP / Sederajat'),
        (r'\b(?:sma|slta|smk|aliyah|ma|menengah\s+atas|kejuruan|paket\s+c)\b', 'sma', 'SMA / SMK / Sederajat'),
        (r'\b(?:diploma|d1|d2|d3|d4|akademi)\b', 'diploma', 'Diploma (D1-D4)'),
        (r'\b(?:s1|sarjana|sarjana\s+s1|strata\s+1|kuliah|perguruan\s+tinggi|universitas)\b', 'sarjana', 'S1 / Sarjana'),
        (r'\b(?:s2|s3|pascasarjana|magister|master|doktor)\b', 'pasca', 'Pascasarjana (S2/S3)')
    ]
    for pattern, val_match, tag_name in pdd_rules:
        if re.search(pattern, q_low):
            if pdd_col:
                if val_match == 'sma':
                    clauses.append(f'(LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%sma%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%smk%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%slta%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%aliyah%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%kejuruan%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%menengah atas%\')')
                elif val_match == 'sd':
                    clauses.append(f'((LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%sd%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%dasar%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%ibtidaiyah%\') AND LOWER(CAST("{pdd_col}" AS VARCHAR)) NOT LIKE \'%tidak%\' AND LOWER(CAST("{pdd_col}" AS VARCHAR)) NOT LIKE \'%belum%\')')
                elif val_match == 'smp':
                    clauses.append(f'(LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%smp%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%sltp%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%tsanawiyah%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%menengah pertama%\')')
                elif val_match == 'sarjana':
                    clauses.append(f'(LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%s1%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%sarjana%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%universitas%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%perguruan tinggi%\')')
                elif val_match == 'pasca':
                    clauses.append(f'(LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%s2%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%s3%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%magister%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%master%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%doktor%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%pasca%\')')
                elif val_match == 'diploma':
                    clauses.append(f'(LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%diploma%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%d1%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%d2%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%d3%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%d4%\' OR LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%akademi%\')')
                elif val_match == 'tidak':
                    school_cols = find_all_cols([
                        'partisipasi_sekolah', 'ijazah_tertinggi_yang_dimiliki',
                        'jenjang_tertinggi_yang_diduduki', 'pendidikan_terakhir',
                    ])
                    if pdd_col not in school_cols:
                        school_cols.append(pdd_col)
                    school_terms = [
                        f'(LOWER(CAST("{c}" AS VARCHAR)) LIKE \'%tidak%\' OR '
                        f'LOWER(CAST("{c}" AS VARCHAR)) LIKE \'%belum%\' OR '
                        f'LOWER(CAST("{c}" AS VARCHAR)) LIKE \'%putus%\')'
                        for c in school_cols
                    ]
                    clauses.append('(' + ' OR '.join(school_terms) + ')')
                else:
                    clauses.append(f'LOWER(CAST("{pdd_col}" AS VARCHAR)) LIKE \'%{val_match}%\'')
                tags.append(f'Pendidikan: {tag_name}')
            else:
                tags.append(f'Pendidikan: {tag_name} (Kolom N/A)')
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:jenjang\s+pendidikan|tingkat\s+pendidikan|pendidikan\s+terakhir|ijazah\s+tertinggi|pendidikan|ijazah|lulusan|tamat|tertinggi|terakhir|jenjang|tingkat)\b')
            break
    strip_from_residual(r'\b(?:jenjang\s+pendidikan|tingkat\s+pendidikan|pendidikan\s+terakhir|ijazah\s+tertinggi|pendidikan|ijazah|lulusan|tamat|tertinggi|terakhir|jenjang|tingkat)\b')

    # 8. Ketenagakerjaan & Profesi (Dengan Pustaka Sinonim Lengkap & Multi-Kolom)
    kerja_col = find_col(['status_bekerja', 'pekerjaan'])
    prof_cols = find_all_cols(['status_bekerja_custom', 'status_bekerja_custom_1', 'lapangan_usaha_dari_pekerjaan_utama', 'pekerjaan_utama', 'pekerjaan_ktp', 'pekerjaan', 'status_bekerja'])
    if re.search(r'\b(?:tidak\s+bekerja|menganggur|belum\s+kerja|pengangguran|nganggur|belum\s*bekerja)\b', q_low):
        if kerja_col:
            clauses.append(f'(LOWER(CAST("{kerja_col}" AS VARCHAR)) LIKE \'%tidak%\' OR LOWER(CAST("{kerja_col}" AS VARCHAR)) LIKE \'%belum%\' OR LOWER(CAST("{kerja_col}" AS VARCHAR)) LIKE \'%nganggur%\')')
            tags.append('Status Kerja: Tidak Bekerja')
        else:
            tags.append('Status Kerja: Tidak Bekerja (Kolom N/A)')
        strip_from_residual(r'\b(?:tidak\s+bekerja|menganggur|belum\s+kerja|pengangguran|nganggur|belum\s*bekerja)\b')
    elif re.search(r'\b(?:sudah\s+kerja|aktif\s+bekerja|bekerja|kerja)\b', q_low) and not ('tidak' in q_low or 'belum' in q_low):
        if kerja_col:
            clauses.append(f'(LOWER(CAST("{kerja_col}" AS VARCHAR)) = \'ya\' OR LOWER(CAST("{kerja_col}" AS VARCHAR)) LIKE \'%bekerja%\')')
            tags.append('Status Kerja: Bekerja')
        strip_from_residual(r'\b(?:sudah\s+kerja|aktif\s+bekerja|bekerja|kerja)\b')
    
    prof_list = [
        ('irt', ['mengurus rumah tangga', 'ibu rumah tangga', 'rumah tangga', 'irt'], 'Ibu Rumah Tangga (IRT)'),
        ('pelajar', ['pelajar', 'mahasiswa', 'siswa', 'santri'], 'Pelajar / Mahasiswa'),
        ('petani', ['petani', 'pertanian', 'tani', 'pekebun', 'perkebunan'], 'Petani / Pekebun'),
        ('nelayan', ['nelayan', 'perikanan', 'tambak'], 'Nelayan / Perikanan'),
        ('peternak', ['peternak', 'peternakan'], 'Peternak'),
        ('pedagang', ['pedagang', 'perdagangan', 'dagang', 'jualan', 'toko', 'warung', 'kelontong', 'eceran'], 'Pedagang'),
        ('pns', ['pns', 'asn', 'pegawai negeri', 'aparatur sipil', 'pemerintahan', 'administrasi pemerintahan'], 'PNS / ASN'),
        ('tni_polri', ['tni', 'polri', 'polisi', 'tentara', 'militer', 'tni/polri'], 'TNI / POLRI'),
        ('guru', ['guru', 'dosen', 'pendidik', 'pengajar', 'ustadz'], 'Guru / Pendidik'),
        ('nakes', ['dokter', 'perawat', 'bidan', 'nakes', 'tenaga kesehatan', 'mantri'], 'Tenaga Kesehatan (Nakes)'),
        ('sopir', ['sopir', 'supir', 'driver', 'ojek', 'ojol', 'pengemudi', 'supir angkot'], 'Sopir / Pengemudi'),
        ('buruh', ['buruh', 'karyawan pabrik', 'kuli', 'tukang', 'buruh harian', 'pekerja kasar', 'konstruksi', 'pekerja bebas'], 'Buruh / Tukang'),
        ('karyawan', ['karyawan', 'pegawai swasta', 'pegawai'], 'Karyawan Swasta'),
        ('wiraswasta', ['wiraswasta', 'pengusaha', 'wirausaha', 'usaha sendiri', 'berusaha sendiri'], 'Wiraswasta / Pengusaha')
    ]
    for p_id, p_synonyms, p_tag in prof_list:
        p_pattern = r'\b(?:' + '|'.join(p_synonyms) + r')\b'
        if re.search(p_pattern, q_low):
            if prof_cols:
                prof_clauses = [f'LOWER(CAST("{c}" AS VARCHAR)) LIKE \'%{syn}%\'' for c in prof_cols for syn in p_synonyms]
                clauses.append('(' + ' OR '.join(prof_clauses) + ')')
                tags.append(f'Pekerjaan: {p_tag}')
            else:
                tags.append(f'Pekerjaan: {p_tag} (Kolom N/A)')
            strip_from_residual(p_pattern)
            strip_from_residual(r'\b(?:status\s+bekerja|status\s+pekerjaan|pekerjaan\s+utama|lapangan\s+usaha|mata\s+pencaharian|status\s+kerja|pekerjaan|profesi|bekerja|kerja)\b')
            break
    strip_from_residual(r'\b(?:status\s+bekerja|status\s+pekerjaan|pekerjaan\s+utama|lapangan\s+usaha|mata\s+pencaharian|status\s+kerja|pekerjaan|profesi|bekerja|kerja)\b')

    # Kepemilikan Usaha
    usaha_col = find_col(['kepemilikan_usaha', 'jumlah_usaha'])
    if re.search(r'\b(?:punya\s+usaha|memiliki\s+usaha|buka\s+usaha)\b', q_low):
        if usaha_col:
            clauses.append(f'(LOWER(CAST("{usaha_col}" AS VARCHAR)) = \'ya\' OR LOWER(CAST("{usaha_col}" AS VARCHAR)) = \'1\')')
            tags.append('Memiliki Usaha Sendiri')
        else:
            tags.append('Memiliki Usaha Sendiri (Kolom N/A)')
        strip_from_residual(r'\b(?:punya\s+usaha|memiliki\s+usaha|buka\s+usaha)\b')
    strip_from_residual(r'\b(?:punya\s+usaha|memiliki\s+usaha|buka\s+usaha|usaha\s+sendiri|kepemilikan\s+usaha|usaha)\b')

    # 9. Kesehatan, Gizi & Disabilitas
    gizi_col = find_col(['kondisi_gizi', 'stunting', 'status_gizi'])
    if re.search(r'\b(?:stunting|kerdil|pendek|gizi\s+buruk|wasting)\b', q_low):
        if gizi_col:
            clauses.append(f'LOWER(CAST("{gizi_col}" AS VARCHAR)) LIKE \'%stunting%\'')
            tags.append('Kondisi Gizi: Stunting / Gizi Buruk')
        else:
            tags.append('Kondisi Gizi: Stunting (Kolom N/A)')
        strip_from_residual(r'\b(?:stunting|kerdil|pendek|gizi\s+buruk|wasting)\b')
        strip_from_residual(r'\b(?:kondisi\s+gizi|status\s+gizi|gizi|kondisi)\b')
    strip_from_residual(r'\b(?:kondisi\s+gizi|status\s+gizi|gizi|kondisi)\b')

    disab_rules = [
        (['penglihatan', 'tunanetra'], r'\b(?:tunanetra|buta|gangguan\s+penglihatan|netra|rabun)\b', 'Disabilitas Penglihatan (Netra)'),
        (['pendengaran', 'tunarungu'], r'\b(?:tunarungu|tuli|gangguan\s+pendengaran|rungu)\b', 'Disabilitas Pendengaran (Rungu)'),
        (['berjalan_atau_naik_tangga', 'tunadaksa'], r'\b(?:tunadaksa|lumpuh|tidak\s+bisa\s+jalan|pincang|daksa)\b', 'Disabilitas Fisik (Daksa)'),
        (['belajar_kemampuan_intelektual', 'tunagrahita'], r'\b(?:tunagrahita|intelektual|down\s+syndrome|grahita)\b', 'Disabilitas Intelektual (Grahita)'),
        (['berbicara_komunikasi', 'tunawicara'], r'\b(?:tunawicara|bisu|gangguan\s+bicara|wicara|gagap)\b', 'Disabilitas Wicara'),
        (['kesedihan_depresi', 'gangguan_jiwa'], r'\b(?:depresi|gangguan\s+jiwa|stres\s+berat|tunalaras)\b', 'Kesehatan Mental / Depresi'),
        (['penyakit_kronis'], r'\b(?:penyakit\s+kronis|kronis|diabetes|hipertensi|stroke|jantung|tbc|kanker|ginjal)\b', 'Penyakit Kronis')
    ]
    for d_hints, d_pattern, d_tag in disab_rules:
        if re.search(d_pattern, q_low):
            d_col = find_col(d_hints)
            if d_col:
                clauses.append(f'(LOWER(CAST("{d_col}" AS VARCHAR)) = \'ya\' OR LOWER(CAST("{d_col}" AS VARCHAR)) LIKE \'%ada%\' OR LOWER(CAST("{d_col}" AS VARCHAR)) LIKE \'%berat%\')')
                tags.append(d_tag)
            else:
                tags.append(f'{d_tag} (Kolom N/A)')
            strip_from_residual(d_pattern)
            strip_from_residual(r'\b(?:penyandang\s+disabilitas|gangguan\s+kesehatan|penyakit\s+kronis|disabilitas|difabel|penyandang|gangguan|penyakit|kronis)\b')
    strip_from_residual(r'\b(?:penyandang\s+disabilitas|gangguan\s+kesehatan|penyakit\s+kronis|disabilitas|difabel|penyandang|gangguan|penyakit|kronis)\b')

    # 10. Bahan Bakar & Sanitasi FIRST (prevents 'kayu bakar' from matching 'dinding kayu')
    masak_col = find_col(['bahan_bakar_utama_memasak', 'bahan_bakar_memasak'])
    if re.search(r'\b(?:elpiji\s+3kg|lpg\s+3kg|gas\s+3kg|gas\s+melon)\b', q_low):
        if masak_col:
            clauses.append(f'LOWER(CAST("{masak_col}" AS VARCHAR)) LIKE \'%3kg%\'')
            tags.append('Bahan Bakar: Elpiji 3 Kg')
        else:
            tags.append('Bahan Bakar: Elpiji 3 Kg (Kolom N/A)')
        strip_from_residual(r'\b(?:elpiji\s+3kg|lpg\s+3kg|gas\s+3kg|gas\s+melon)\b')
        strip_from_residual(r'\b(?:bahan\s+bakar(?:\s+utama)?(?:\s+memasak)?|bahan\s+bakar|memasak)\b')
    elif re.search(r'\b(?:kayu\s+bakar|arang|minyak\s+tanah)\b', q_low):
        if masak_col:
            clauses.append(f'(LOWER(CAST("{masak_col}" AS VARCHAR)) LIKE \'%kayu%\' OR LOWER(CAST("{masak_col}" AS VARCHAR)) LIKE \'%arang%\' OR LOWER(CAST("{masak_col}" AS VARCHAR)) LIKE \'%minyak%\')')
            tags.append('Bahan Bakar: Tradisional (Kayu/Arang)')
        else:
            tags.append('Bahan Bakar: Tradisional (Kayu/Arang) (Kolom N/A)')
        strip_from_residual(r'\b(?:kayu\s+bakar|arang|minyak\s+tanah)\b')
        strip_from_residual(r'\b(?:bahan\s+bakar(?:\s+utama)?(?:\s+memasak)?|bahan\s+bakar|memasak)\b')
    strip_from_residual(r'\b(?:bahan\s+bakar(?:\s+utama)?(?:\s+memasak)?|bahan\s+bakar|memasak)\b')

    wc_col = find_col(['fasilitas_bab', 'jenis_kloset', 'jamban', 'wc'])
    if re.search(r'\b(?:tidak\s+ada\s+wc|tanpa\s+wc|bab\s+sembarangan|tanpa\s+jamban|jamban\s+cemplung|cemplung)\b', q_low):
        if wc_col:
            clauses.append(f'(LOWER(CAST("{wc_col}" AS VARCHAR)) LIKE \'%tidak%\' OR LOWER(CAST("{wc_col}" AS VARCHAR)) LIKE \'%cemplung%\')')
            tags.append('Sanitasi: Tanpa WC Layak / Cemplung')
        else:
            tags.append('Sanitasi: Tanpa WC Layak (Kolom N/A)')
        strip_from_residual(r'\b(?:tidak\s+ada\s+wc|tanpa\s+wc|bab\s+sembarangan|tanpa\s+jamban|jamban\s+cemplung|cemplung)\b')
        strip_from_residual(r'\b(?:fasilitas\s+bab|tempat\s+bab|jenis\s+kloset|fasilitas|kloset|jamban|wc|cemplung|layak)\b')
    elif re.search(r'\b(?:wc\s+sendiri|jamban\s+sendiri|leher\s+angsa|septic\s+tank)\b', q_low):
        if wc_col:
            clauses.append(f'(LOWER(CAST("{wc_col}" AS VARCHAR)) LIKE \'%sendiri%\' OR LOWER(CAST("{wc_col}" AS VARCHAR)) LIKE \'%angsa%\')')
            tags.append('Sanitasi: Jamban Sendiri (Layak)')
        strip_from_residual(r'\b(?:wc\s+sendiri|jamban\s+sendiri|leher\s+angsa|septic\s+tank)\b')
        strip_from_residual(r'\b(?:fasilitas\s+bab|tempat\s+bab|jenis\s+kloset|fasilitas|kloset|jamban|wc|cemplung|layak)\b')
    strip_from_residual(r'\b(?:fasilitas\s+bab|tempat\s+bab|jenis\s+kloset|fasilitas|kloset|jamban|wc|cemplung|layak)\b')

    # 11. Perumahan (Atap, Dinding, Lantai, Kepemilikan Rumah)
    atap_col = find_col(['jenis_atap_terluas', 'atap'])
    atap_rules = [
        (r'\b(?:genteng|genting|tanah\s+liat)\b', 'genteng', 'Atap: Genteng'),
        (r'\bseng\b', 'seng', 'Atap: Seng'),
        (r'\basbes\b', 'asbes', 'Atap: Asbes'),
        (r'\b(?:beton|cor|dak)\b', 'beton', 'Atap: Beton / Cor'),
        (r'\b(?:rumbia|ijuk|jerami|daun)\b', 'rumbia', 'Atap: Rumbia / Jerami')
    ]
    for pattern, val_match, tag_name in atap_rules:
        if re.search(pattern, q_low):
            if atap_col:
                clauses.append(f'LOWER(CAST("{atap_col}" AS VARCHAR)) LIKE \'%{val_match}%\'')
                tags.append(tag_name)
            else:
                tags.append(f'{tag_name} (Kolom N/A)')
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:jenis\s+atap(?:\s+terluas)?|atap\s*rumah|atap)\b')
            break
    strip_from_residual(r'\b(?:jenis\s+atap(?:\s+terluas)?|atap\s*rumah|atap)\b')

    dinding_col = find_col(['jenis_dinding_terluas', 'dinding'])
    dinding_rules = [
        (r'\b(?:tembok|bata|batako)\b', 'tembok', 'Dinding: Tembok'),
        (r'\b(?:dinding\s+kayu|kayu(?!\s*bakar)|papan)\b', 'kayu', 'Dinding: Kayu / Papan'),
        (r'\b(?:bambu|anyaman|gedek)\b', 'bambu', 'Dinding: Bambu / Anyaman')
    ]
    for pattern, val_match, tag_name in dinding_rules:
        if re.search(pattern, q_low):
            if dinding_col:
                clauses.append(f'LOWER(CAST("{dinding_col}" AS VARCHAR)) LIKE \'%{val_match}%\'')
                tags.append(tag_name)
            else:
                tags.append(f'{tag_name} (Kolom N/A)')
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:jenis\s+dinding(?:\s+terluas)?|dinding\s*rumah|dinding)\b')
            break
    strip_from_residual(r'\b(?:jenis\s+dinding(?:\s+terluas)?|dinding\s*rumah|dinding)\b')

    lantai_col = find_col(['jenis_lantai_terluas', 'lantai'])
    lantai_rules = [
        (r'\b(?:keramik|granit|marmer)\b', 'keramik', 'Lantai: Keramik / Marmer'),
        (r'\b(?:ubin|tegel)\b', 'ubin', 'Lantai: Ubin / Tegel'),
        (r'\b(?:semen|plester)\b', 'semen', 'Lantai: Semen'),
        (r'\b(?:lantai\s+tanah|tanah(?!\s*liat))\b', 'tanah', 'Lantai: Tanah')
    ]
    for pattern, val_match, tag_name in lantai_rules:
        if re.search(pattern, q_low):
            if lantai_col:
                clauses.append(f'LOWER(CAST("{lantai_col}" AS VARCHAR)) LIKE \'%{val_match}%\'')
                tags.append(tag_name)
            else:
                tags.append(f'{tag_name} (Kolom N/A)')
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:jenis\s+lantai(?:\s+terluas)?|lantai\s*rumah|lantai)\b')
            break
    strip_from_residual(r'\b(?:jenis\s+lantai(?:\s+terluas)?|lantai\s*rumah|lantai)\b')

    rumah_col = find_col(['status_kepemilikan_rumah', 'kepemilikan_rumah'])
    if re.search(r'\b(?:milik\s+sendiri|rumah\s+sendiri)\b', q_low):
        if rumah_col:
            clauses.append(f'LOWER(CAST("{rumah_col}" AS VARCHAR)) LIKE \'%sendiri%\'')
            tags.append('Rumah: Milik Sendiri')
        strip_from_residual(r'\b(?:milik\s+sendiri|rumah\s+sendiri)\b')
    elif re.search(r'\b(?:sewa|kontrak|ngontrak)\b', q_low):
        if rumah_col:
            clauses.append(f'(LOWER(CAST("{rumah_col}" AS VARCHAR)) LIKE \'%sewa%\' OR LOWER(CAST("{rumah_col}" AS VARCHAR)) LIKE \'%kontrak%\')')
            tags.append('Rumah: Sewa / Kontrak')
        strip_from_residual(r'\b(?:sewa|kontrak|ngontrak)\b')
    strip_from_residual(r'\b(?:status\s+kepemilikan(?:\s+bangunan|\s+tempat\s+tinggal|\s+rumah)?|kepemilikan\s+rumah|rumah\s+tinggal|rumah)\b')

    # 12. Sanitasi, Air, Penerangan & Fasilitas
    air_col = find_col(['sumber_air_minum_utama', 'sumber_air', 'air_minum'])
    air_rules = [
        (r'\b(?:kemasan|galon|isi\s+ulang)\b', 'kemasan', 'Air: Kemasan / Isi Ulang'),
        (r'\b(?:leding|pam|pdam)\b', 'leding', 'Air: PDAM / Leding'),
        (r'\b(?:sumur\s+bor|pompa|sanyo)\b', 'bor', 'Air: Sumur Bor / Pompa'),
        (r'\b(?:sumur|sumur\s+gali)\b', 'sumur', 'Air: Sumur Gali / Terlindung'),
        (r'\b(?:mata\s+air|air\s+hujan|sungai)\b', 'mata air', 'Air: Alami (Mata Air/Sungai)')
    ]
    for pattern, val_match, tag_name in air_rules:
        if re.search(pattern, q_low):
            if air_col:
                clauses.append(f'LOWER(CAST("{air_col}" AS VARCHAR)) LIKE \'%{val_match}%\'')
                tags.append(tag_name)
            else:
                tags.append(f'{tag_name} (Kolom N/A)')
            strip_from_residual(pattern)
            strip_from_residual(r'\b(?:sumber\s*air|air\s*minum|air)\b')
            break
    strip_from_residual(r'\b(?:sumber\s+air(?:\s+minum)?(?:\s+utama)?|air\s*minum|sumber\s+air|air)\b')

    listrik_col = find_col(['sumber_penerangan_utama', 'sumber_penerangan', 'daya_terpasang'])
    if re.search(r'\b(?:listrik\s+pln|pln)\b', q_low):
        if listrik_col:
            clauses.append(f'LOWER(CAST("{listrik_col}" AS VARCHAR)) LIKE \'%pln%\'')
            tags.append('Listrik: PLN')
        strip_from_residual(r'\b(?:listrik\s+pln|pln)\b')
    elif re.search(r'\b(?:bukan\s+listrik|tanpa\s+listrik|pelita|lilin)\b', q_low):
        if listrik_col:
            clauses.append(f'(LOWER(CAST("{listrik_col}" AS VARCHAR)) LIKE \'%bukan%\' OR LOWER(CAST("{listrik_col}" AS VARCHAR)) LIKE \'%non%\')')
            tags.append('Penerangan: Non-Listrik')
        strip_from_residual(r'\b(?:bukan\s+listrik|tanpa\s+listrik|pelita|lilin)\b')
    strip_from_residual(r'\b(?:sumber\s+penerangan(?:\s+utama)?|penerangan|sumber\s+listrik|daya\s+listrik|daya|listrik)\b')
    
    # Daya 450, 900, 1300
    daya_col = find_col(['daya_terpasang', 'daya_listrik', 'daya'])
    daya_match = re.search(r'\b(?:daya\s*)?(450|900|1300|2200)\s*(?:va|watt)?\b', q_low)
    if daya_match and ('daya' in q_low or daya_match.group(1) in ('450', '900')):
        d_val = daya_match.group(1)
        if daya_col:
            clauses.append(f'CAST("{daya_col}" AS VARCHAR) LIKE \'%{d_val}%\'')
            tags.append(f'Daya Listrik: {d_val} VA')
        else:
            tags.append(f'Daya Listrik: {d_val} VA (Kolom N/A)')
        strip_from_residual(re.escape(daya_match.group(0)))
        strip_from_residual(r'\b(?:daya|daya\s+listrik)\b')
    strip_from_residual(r'\b(?:daya|daya\s+listrik)\b')

    # 13. Aset Rumah Tangga & Elektronik (Multi-match: mobil, motor, ac, kulkas, dll.)
    asset_defs = [
        (['aset_bergerak_mobil', 'mobil', 'kendaraan_mobil'], r'\bmobil\b', 'Mobil'),
        (['aset_bergerak_sepeda_motor', 'sepeda_motor', 'motor'], r'\b(?:sepeda\s+motor|motor)\b', 'Sepeda Motor'),
        (['aset_bergerak_sepeda', 'sepeda'], r'\bsepeda\b', 'Sepeda'),
        (['aset_bergerak_ac', 'ac', 'pendingin_ruangan'], r'\bac\b', 'AC'),
        (['aset_bergerak_lemari_es', 'lemari_es', 'kulkas'], r'\b(?:lemari\s+es|kulkas)\b', 'Kulkas'),
        (['aset_bergerak_tv_datar', 'tv', 'televisi'], r'\b(?:tv\s+datar|tv|televisi)\b', 'TV'),
        (['aset_bergerak_tabung_gas', 'tabung_gas'], r'\btabung\s+gas\b', 'Tabung Gas >=5.5kg'),
        (['aset_bergerak_emas_perhiasan', 'emas', 'perhiasan'], r'\b(?:emas|perhiasan)\b', 'Emas / Perhiasan'),
        (['aset_bergerak_komputer_laptop_tablet', 'laptop', 'komputer'], r'\b(?:komputer|laptop|pc|tablet)\b', 'Laptop / Komputer'),
        (['aset_bergerak_smartphone', 'smartphone', 'hp'], r'\b(?:smartphone|handphone|hp)\b', 'Smartphone'),
        (['aset_bergerak_perahu', 'perahu'], r'\bperahu\b', 'Perahu'),
        (['aset_bergerak_kapal_perahu_motor', 'kapal'], r'\bkapal\b', 'Kapal Motor'),
        (['aset_tidak_bergerak_lahan_lainnya', 'lahan_lainnya', 'lahan'], r'\b(?:lahan|tanah)\s+lain(?:nya)?\b', 'Lahan Lainnya'),
        (['aset_tidak_bergerak_rumah_lainnya', 'rumah_lainnya', 'rumah_lain'], r'\brumah\s+lain(?:nya)?\b', 'Rumah Lainnya')
    ]
    for a_hints, a_pattern, a_tag in asset_defs:
        if re.search(a_pattern, q_low):
            a_col = find_col(a_hints)
            if a_col:
                clauses.append(f'(LOWER(CAST("{a_col}" AS VARCHAR)) = \'ya\' OR LOWER(CAST("{a_col}" AS VARCHAR)) = \'1\' OR LOWER(CAST("{a_col}" AS VARCHAR)) LIKE \'%punya%\' OR LOWER(CAST("{a_col}" AS VARCHAR)) LIKE \'%ada%\' OR LOWER(CAST("{a_col}" AS VARCHAR)) LIKE \'%{a_hints[-1]}%\')')
                tags.append(f'Aset: {a_tag}')
            else:
                tags.append(f'Aset: {a_tag} (Kolom N/A)')
            strip_from_residual(a_pattern)
            strip_from_residual(r'\b(?:kepemilikan\s+aset|aset\s+bergerak|aset\s+tidak\s+bergerak|kepemilikan\s+kendaraan|kendaraan|elektronik|barang|aset)\b')
    strip_from_residual(r'\b(?:kepemilikan\s+aset|aset\s+bergerak|aset\s+tidak\s+bergerak|kepemilikan\s+kendaraan|kendaraan|elektronik|barang|aset)\b')

    # 14. Kepemilikan Ternak (Sapi, Kambing, Kerbau, Kuda, Babi, Ayam)
    livestock_defs = [
        (['jumlah_ternak_sapi', 'sapi', 'ternak_sapi'], r'(\d+)\s*(?:ekor\s*)?(?:sapi|lembu)|(?:sapi|lembu)\s*(?:>=|>|minimal|di atas|sebanyak|punya)?\s*(\d+)', r'\b(?:sapi|lembu)\b', 'Sapi'),
        (['jumlah_ternak_kambing_domba', 'kambing', 'domba', 'ternak_kambing'], r'(\d+)\s*(?:ekor\s*)?(?:kambing|domba)|(?:kambing|domba)\s*(?:>=|>|minimal|di atas|sebanyak|punya)?\s*(\d+)', r'\b(?:kambing|domba)\b', 'Kambing / Domba'),
        (['jumlah_ternak_kerbau', 'kerbau', 'ternak_kerbau'], r'(\d+)\s*(?:ekor\s*)?kerbau|kerbau\s*(?:>=|>|minimal|di atas|sebanyak|punya)?\s*(\d+)', r'\bkerbau\b', 'Kerbau'),
        (['jumlah_ternak_kuda', 'kuda', 'ternak_kuda'], r'(\d+)\s*(?:ekor\s*)?kuda|kuda\s*(?:>=|>|minimal|di atas|sebanyak|punya)?\s*(\d+)', r'\bkuda\b', 'Kuda'),
        (['jumlah_ternak_babi', 'babi', 'ternak_babi'], r'(\d+)\s*(?:ekor\s*)?babi|babi\s*(?:>=|>|minimal|di atas|sebanyak|punya)?\s*(\d+)', r'\bbabi\b', 'Babi'),
        (['jumlah_ternak_ayam', 'ayam', 'unggas'], r'(\d+)\s*(?:ekor\s*)?(?:ayam|unggas)|(?:ayam|unggas)\s*(?:>=|>|minimal|di atas|sebanyak|punya)?\s*(\d+)', r'\b(?:ayam|unggas)\b', 'Ayam / Unggas')
    ]
    for ls_hints, num_pattern, simple_pattern, ls_tag in livestock_defs:
        ls_match = re.search(num_pattern, q_low)
        ls_simple = re.search(simple_pattern, q_low)
        if ls_match or ls_simple:
            ls_col = find_col(ls_hints)
            if ls_match:
                val = ls_match.group(1) or ls_match.group(2)
                if is_kk_scope or 'kk' in q_low or 'keluarga' in q_low:
                    if ls_col:
                        having_clauses.append(f'MAX(COALESCE(TRY_CAST("{ls_col}" AS DOUBLE), 0)) >= {val}')
                    tags.append(f'Aset {ls_tag} KK: ≥ {val} ekor' + ('' if ls_col else ' (Kolom N/A)'))
                    is_kk_scope = True
                else:
                    if ls_col:
                        clauses.append(f'COALESCE(TRY_CAST("{ls_col}" AS DOUBLE), 0) >= {val}')
                    tags.append(f'{ls_tag}: ≥ {val} ekor' + ('' if ls_col else ' (Kolom N/A)'))
                strip_from_residual(re.escape(ls_match.group(0)))
                strip_from_residual(simple_pattern)
            elif ls_simple:
                if ls_col:
                    clauses.append(f'COALESCE(TRY_CAST("{ls_col}" AS DOUBLE), 0) > 0')
                    tags.append(f'Memiliki {ls_tag}')
                else:
                    tags.append(f'Memiliki {ls_tag} (Kolom N/A)')
                strip_from_residual(simple_pattern)
            strip_from_residual(r'\b(?:kepemilikan\s+ternak|jumlah\s+ternak|ternak|hewan|peliharaan|ekor)\b')
    strip_from_residual(r'\b(?:kepemilikan\s+ternak|jumlah\s+ternak|ternak|hewan|peliharaan|ekor)\b')

    # 15. Desil Kesejahteraan & Bansos
    desil_col = find_col(['desil_nasional', 'desil_provinsi', 'desil_kabupaten_kota', 'desil'])
    desil_match = re.search(r'desil\s*(\d+)', q_low)
    if desil_match:
        d_val = desil_match.group(1)
        if desil_col:
            clauses.append(f'TRY_CAST("{desil_col}" AS INTEGER) = {d_val}')
            tags.append(f'Desil: {d_val}')
        else:
            tags.append(f'Desil: {d_val} (Kolom N/A)')
        strip_from_residual(re.escape(desil_match.group(0)))
        strip_from_residual(r'\b(?:miskin|prasejahtera|rentan|mampu|sejahtera)\b')
    elif re.search(r'\b(?:miskin\s+ekstrem)\b', q_low):
        if desil_col:
            clauses.append(f'TRY_CAST("{desil_col}" AS INTEGER) = 1')
            tags.append('Kategori: Miskin Ekstrem (Desil 1)')
        else:
            tags.append('Kategori: Miskin Ekstrem (Kolom N/A)')
        strip_from_residual(r'\b(?:miskin\s+ekstrem)\b')
    elif re.search(r'\b(?:miskin|prasejahtera)\b', q_low):
        if desil_col:
            clauses.append(f'TRY_CAST("{desil_col}" AS INTEGER) IN (1, 2)')
            tags.append('Kategori: Miskin (Desil 1-2)')
        else:
            tags.append('Kategori: Miskin (Kolom N/A)')
        strip_from_residual(r'\b(?:miskin|prasejahtera)\b')
    elif re.search(r'\b(?:rentan\s+miskin)\b', q_low):
        if desil_col:
            clauses.append(f'TRY_CAST("{desil_col}" AS INTEGER) IN (3, 4)')
            tags.append('Kategori: Rentan Miskin (Desil 3-4)')
        else:
            tags.append('Kategori: Rentan Miskin (Kolom N/A)')
        strip_from_residual(r'\b(?:rentan\s+miskin)\b')
    strip_from_residual(r'\b(?:desil\s+nasional|desil\s+kesejahteraan|tingkat\s+desil|desil)\b')

    # Bansos
    bansos_col = find_col(['status_bantuan', 'bantuan', 'bansos', 'pbi_nasional', 'pbi_pemda'])
    if re.search(r'\b(?:penerima\s+bansos|dapat\s+bansos|bansos|pkh|bpnt|blt|pbi|kis)\b', q_low) and not 'bukan' in q_low:
        if bansos_col:
            clauses.append(f'(LOWER(CAST("{bansos_col}" AS VARCHAR)) LIKE \'%penerima%\' OR LOWER(CAST("{bansos_col}" AS VARCHAR)) = \'ya\' OR LOWER(CAST("{bansos_col}" AS VARCHAR)) = \'1\')')
            tags.append('Bansos: Penerima')
        else:
            tags.append('Bansos: Penerima (Kolom N/A)')
        strip_from_residual(r'\b(?:penerima\s+bansos|dapat\s+bansos|bansos|pkh|bpnt|blt|pbi|kis)\b')
        strip_from_residual(r'\b(?:bantuan|penerima)\b')
    elif re.search(r'\b(?:bukan\s+penerima|tidak\s+dapat\s+bansos|non\s+bansos)\b', q_low):
        if bansos_col:
            clauses.append(f'(LOWER(CAST("{bansos_col}" AS VARCHAR)) LIKE \'%bukan%\' OR LOWER(CAST("{bansos_col}" AS VARCHAR)) = \'tidak\' OR LOWER(CAST("{bansos_col}" AS VARCHAR)) = \'0\')')
            tags.append('Bansos: Bukan Penerima')
        strip_from_residual(r'\b(?:bukan\s+penerima|tidak\s+dapat\s+bansos|non\s+bansos)\b')
    strip_from_residual(r'\b(?:status\s+penerima\s+bantuan|bantuan\s+sosial|penerima\s+bantuan|status\s+bantuan|bansos|bantuan|penerima)\b')

    # 16. Residual keywords handling (Safety net for unparsed location or specific search terms)
    domain_stop_words = {
        # Kata tugas, konjungsi, preposisi
        'dan', 'dengan', 'yang', 'di', 'ke', 'dari', 'pada', 'untuk', 'bagi', 'guna', 'agar', 'supaya',
        'oleh', 'karena', 'sebab', 'seperti', 'sebagai', 'tentang', 'mengenai', 'berupa', 'yaitu', 'yakni',
        'adapun', 'ialah', 'adalah', 'merupakan', 'ini', 'itu', 'tersebut', 'nya', 'atau', 'serta', 'tanpa',
        # Kuantitas & batasan
        'semua', 'seluruh', 'sebagian', 'setiap', 'tiap', 'masing', 'beberapa', 'banyak', 'sedikit',
        'hanya', 'saja', 'cuma', 'ada', 'punya', 'memiliki', 'terdapat', 'termasuk',
        # Perintah / percakapan
        'tolong', 'mohon', 'coba', 'bisa', 'bisakah', 'minta', 'berikan', 'ambilkan', 'sajikan',
        'saringkan', 'saring', 'filterkan', 'filter', 'carikan', 'cari', 'tampilkan', 'lihatkan', 'lihat',
        'munculkan', 'temukan', 'daftar', 'data', 'tabel', 'rekapan', 'informasi', 'laporan', 'hasil', 'total', 'jumlah',
        # Pengurutan
        'urutan', 'urutkan', 'urut', 'susun', 'kelompokkan', 'kelompok', 'sort', 'sesuai', 'berdasarkan',
        # Komparator & unit
        'atas', 'bawah', 'lebih', 'kurang', 'minimal', 'maksimal', 'paling', 'antara', 'sampai', 'hingga',
        'sd', 'sebesar', 'sekitar', 'kira', 'tahun', 'thn', 'bulan', 'bln', 'hari', 'ekor',
        'jt', 'juta', 'rb', 'ribu', 'rp', 'rupiah', 'va', 'watt',
        # Entitas
        'orang', 'warga', 'penduduk', 'masyarakat', 'jiwa', 'individu', 'keluarga', 'kk', 'rumah', 'tangga',
        # Atribut domain
        'wilayah', 'daerah', 'provinsi', 'kabupaten', 'kota', 'kecamatan', 'desa', 'kelurahan', 'alamat',
        'jenis', 'kelamin', 'gender', 'jk', 'status', 'hubungan', 'shdk', 'posisi', 'anggota', 'kepala',
        'perkawinan', 'pernikahan', 'kawin', 'nikah', 'usia', 'umur',
        'pendidikan', 'jenjang', 'tingkat', 'ijazah', 'tamat', 'lulusan', 'terakhir', 'tertinggi',
        'pekerjaan', 'profesi', 'lapangan', 'usaha', 'bekerja', 'kerja',
        'kesehatan', 'gizi', 'kondisi', 'disabilitas', 'difabel', 'penyakit',
        # Sanitasi, Bahan Bakar & Fasilitas
        'fasilitas', 'sanitasi', 'wc', 'jamban', 'kloset', 'air', 'minum', 'penerangan', 'listrik', 'daya',
        'bahan', 'bakar', 'memasak', 'cemplung', 'layak', 'leher', 'angsa', 'septic', 'tank', 'tangki', 'septik',
        'pdam', 'leding', 'sumur', 'bor', 'pompa', 'sanyo', 'kemasan', 'galon', 'ulang', 'pln', 'pelita', 'lilin',
        'elpiji', 'lpg', 'gas', 'melon', 'arang', 'minyak',
        # Perumahan & Material
        'perumahan', 'atap', 'dinding', 'lantai', 'bangunan', 'tempat', 'tinggal', 'kepemilikan', 'rumah',
        'genteng', 'genting', 'seng', 'asbes', 'beton', 'cor', 'dak', 'rumbia', 'ijuk', 'jerami',
        'tembok', 'bata', 'batako', 'kayu', 'papan', 'bambu', 'anyaman', 'gedek',
        'keramik', 'granit', 'marmer', 'ubin', 'tegel', 'semen', 'plester', 'tanah',
        'sendiri', 'sewa', 'kontrak', 'ngontrak', 'bebas',
        # Aset & Ternak
        'aset', 'kendaraan', 'ternak', 'hewan', 'peliharaan',
        'mobil', 'motor', 'sepeda', 'kulkas', 'tv', 'televisi', 'ac', 'laptop', 'komputer', 'pc', 'tablet',
        'hp', 'handphone', 'smartphone', 'perahu', 'kapal', 'lahan', 'emas', 'perhiasan',
        'sapi', 'lembu', 'kambing', 'domba', 'kerbau', 'kuda', 'babi', 'ayam', 'unggas', 'bebek',
        # Keluarga, Hubungan & Gender
        'laki', 'pria', 'cowok', 'bapak', 'ayah', 'perempuan', 'wanita', 'cewek', 'ibu',
        'suami', 'istri', 'anak', 'kandung', 'cucu', 'orangtua', 'mertua', 'famili', 'pembantu', 'sopir', 'art',
        'kawin', 'nikah', 'menikah', 'berkeluarga', 'lajang', 'single', 'bujang', 'gadis', 'cerai', 'duda', 'janda',
        # Pendidikan & Lembaga
        'sd', 'smp', 'sma', 'smk', 'slta', 'sltp', 'aliyah', 'mts', 'mi', 'diploma', 'akademi', 'sarjana', 'kuliah', 'magister', 'master', 'doktor', 'sekolah',
        # Kesehatan & Disabilitas
        'stunting', 'kerdil', 'pendek', 'gizi', 'buruk', 'wasting', 'tunanetra', 'buta', 'netra', 'rabun',
        'tunarungu', 'tuli', 'rungu', 'tunadaksa', 'lumpuh', 'daksa', 'pincang', 'tunagrahita', 'grahita',
        'tunawicara', 'bisu', 'wicara', 'depresi', 'jiwa', 'stres', 'kronis',
        # Kesejahteraan & Bansos
        'desil', 'kesejahteraan', 'kemiskinan', 'miskin', 'prasejahtera', 'rentan', 'mampu', 'sejahtera', 'ekstrem',
        'bansos', 'bantuan', 'sosial', 'penerima', 'pkh', 'bpnt', 'blt', 'pbi', 'kis',
        'non', 'bukan', 'sudah', 'belum', 'tidak', 'masih', 'sedang',
        # Pertanyaan, percakapan & kata pengisi informal
        'masih', 'lagi', 'gak', 'nggak', 'ngga', 'gk', 'tampil', 'muncul', 'keluar', 'udah', 'udh', 'blm',
        'benar', 'bener', 'betul', 'salah', 'gini', 'gitu', 'begini', 'begitu', 'kenapa', 'mengapa',
        'kok', 'dong', 'sih', 'tuh', 'nih', 'lah', 'kah', 'pun', 'coba', 'cek', 'periksa',
        'bisa', 'bisaan', 'gimana', 'bagaimana', 'apa', 'apakah', 'siapa', 'siapakah', 'kapan', 'mana'
    }
    tokens = [w.strip() for w in re.split(r'[^a-zA-Z0-9]+', cleaned_for_residuals) if w.strip()]
    residual_words = [w for w in tokens if len(w) >= 3 and w not in domain_stop_words]

    if residual_words:
        # Cari setiap istilah di seluruh kolom dataset, bukan hanya kolom yang
        # sudah dikenal parser. Ini mencakup variabel hasil mapping maupun yang
        # belum dipetakan, termasuk kolom wilayah dengan nama/urutan berbeda.
        # Lewati kolom teknis internal yang bukan isi data untuk dicari user.
        internal_cols = {'id', 'created_at', 'updated_at'}
        target_cols_for_residual = list(dict.fromkeys(
            c_orig for c_low, c_orig in col_map.items()
            if c_low not in internal_cols
        ))
        res_terms = []
        for rw in residual_words:
            rw_clean = rw.replace("'", "''")
            sub_terms = [f'LOWER(CAST("{c}" AS VARCHAR)) LIKE \'%{rw_clean}%\'' for c in target_cols_for_residual]
            sub_terms.extend(condition for c in target_cols_for_residual
                             if (condition := fuzzy_word_condition(c, rw_clean, allow_fuzzy)))
            if sub_terms:
                res_terms.append('(' + ' OR '.join(sub_terms) + ')')
                tags.append(f'Kata: {rw.title()}')
        if res_terms:
            clauses.append('(' + ' AND '.join(res_terms) + ')')

    if not tags and not nlq_order:
        return None, [], None, None

    kk_col = find_col(['nomor_kartu_keluarga', 'no_kk', 'kk', 'nomor_kartu_keluarga_kel']) or 'nomor_kartu_keluarga'
    
    if is_kk_scope and having_clauses:
        having_sql = " AND ".join(having_clauses)
        where_sub = f'"{kk_col}" IN (SELECT "{kk_col}" FROM {table_ref} GROUP BY "{kk_col}" HAVING {having_sql})'
        if clauses:
            final_sql = f"({where_sub}) AND (" + " AND ".join(clauses) + ")"
        else:
            final_sql = where_sub
    elif clauses:
        final_sql = " AND ".join(clauses)
    else:
        final_sql = None

    explanation = "Filter cerdas alami: " + ", ".join(tags)
    return final_sql, tags, explanation, nlq_order

def parse_aggregate_insight(search_str, existing_cols, con, table_ref):
    """
    Menganalisis kueri analitik / agregasi (misal: 'agregat jumlah tki laki-laki per kabupaten').
    Menghitung agregasi matematis via DuckDB OLAP, menghasilkan ringkasan eksekutif,
    dan mengembalikan daftar kolom fokus (wilayah + variabel terkait).
    """
    if not search_str or len(search_str.strip()) < 3:
        return None
    
    q_low = search_str.lower().strip()
    
    agg_triggers = ['agregat', 'agregasi', 'jumlah', 'total', 'rata-rata', 'rerata', 'sebaran', 'distribusi', 'rekap', 'rekapitulasi', 'banyaknya']
    dim_triggers = ['kabupaten', 'kab', 'kota', 'kecamatan', 'kec', 'provinsi', 'prov', 'desa', 'kelurahan']
    
    has_agg = any(t in q_low for t in agg_triggers)
    has_dim = 'per ' in q_low or any(t in q_low for t in dim_triggers)
    
    if not (has_agg and has_dim):
        return None

    # Identifikasi Dimensi (Grouping Column)
    dim_col = None
    dim_label = "Wilayah"
    
    if any(k in q_low for k in ['kabupaten', 'kab', 'kota']):
        for cand in ['r102n', 'kabupaten', 'kabupaten_kota', 'nama_kabupaten', 'kdkab', 'r102']:
            if cand in existing_cols:
                dim_col = existing_cols[cand]
                dim_label = "Kabupaten/Kota"
                break
    elif any(k in q_low for k in ['kecamatan', 'kec']):
        for cand in ['r103n', 'kecamatan', 'nama_kecamatan', 'kdkec', 'r103']:
            if cand in existing_cols:
                dim_col = existing_cols[cand]
                dim_label = "Kecamatan"
                break
    elif any(k in q_low for k in ['provinsi', 'prov']):
        for cand in ['r101n', 'provinsi', 'nama_provinsi', 'kdprov', 'r101']:
            if cand in existing_cols:
                dim_col = existing_cols[cand]
                dim_label = "Provinsi"
                break
    elif any(k in q_low for k in ['desa', 'kelurahan']):
        for cand in ['r104n', 'desa', 'kelurahan', 'nama_desa', 'kddesa', 'r104']:
            if cand in existing_cols:
                dim_col = existing_cols[cand]
                dim_label = "Desa/Kelurahan"
                break

    if not dim_col:
        for cand in ['r102n', 'kabupaten', 'r103n', 'kecamatan', 'r101n', 'provinsi']:
            if cand in existing_cols:
                dim_col = existing_cols[cand]
                dim_label = "Kabupaten/Kota" if '102' in cand or 'kab' in cand else ("Kecamatan" if '103' in cand or 'kec' in cand else "Provinsi")
                break

    if not dim_col:
        return None

    # Muat kamus variabel PODES
    dict_labels = {}
    dict_path = os.path.join(os.path.dirname(__file__), '..', 'storage', 'app', 'bast_metadata', 'podes_2021_dictionary.json')
    if os.path.exists(dict_path):
        try:
            with open(dict_path, 'r', encoding='utf-8') as f:
                dict_json = json.load(f)
                dict_labels = dict_json.get('flat_labels', {})
        except Exception:
            pass

    stopwords = {'agregat', 'agregasi', 'jumlah', 'total', 'rata-rata', 'rerata', 'sebaran', 'distribusi', 
                 'rekap', 'rekapitulasi', 'banyaknya', 'per', 'kabupaten', 'kab', 'kota', 'kecamatan', 'kec', 
                 'provinsi', 'prov', 'desa', 'kelurahan', 'dan', 'di', 'pada', 'yang', 'ada', 'cari', 'data'}
    
    tokens = [w for w in re.split(r'[^a-zA-Z0-9_-]+', q_low) if len(w) >= 2 and w not in stopwords]
    
    target_col = None
    target_label = None

    # Sinonim khusus TKI / PMI
    if any(t in q_low for t in ['laki', 'pria', 'cowok']) and any(t in q_low for t in ['tki', 'pmi', 'migran']):
        if 'r402b1' in existing_cols:
            target_col = existing_cols['r402b1']
            target_label = "Jumlah TKI Laki-Laki"
    elif any(t in q_low for t in ['perempuan', 'wanita', 'cewek']) and any(t in q_low for t in ['tki', 'pmi', 'migran']):
        if 'r402b2' in existing_cols:
            target_col = existing_cols['r402b2']
            target_label = "Jumlah TKI Perempuan"
    elif any(t in q_low for t in ['tki', 'pmi', 'migran']):
        if 'r402b1' in existing_cols:
            target_col = existing_cols['r402b1']
            target_label = "Jumlah TKI Laki-Laki"

    # Pencarian target column berdasarkan kamus jika belum ketemu
    if not target_col and tokens:
        candidate_scores = {}
        for col_k, orig_col in existing_cols.items():
            if col_k in ['id', 'created_at', 'updated_at', 'quality_status', 'quality_issues', 'extra_attributes', 
                         'r101', 'r101n', 'r102', 'r102n', 'r103', 'r103n', 'r104', 'r104n', 'nik', 'kk']:
                continue
            lbl = dict_labels.get(col_k, orig_col).lower()
            score = sum(3 if t == col_k else (2 if re.search(r'\b' + re.escape(t) + r'\b', lbl) else (1 if t in lbl else 0)) for t in tokens)
            if score > 0:
                candidate_scores[orig_col] = (score, -len(lbl), dict_labels.get(col_k, orig_col))

        if candidate_scores:
            sorted_cands = sorted(candidate_scores.items(), key=lambda x: (x[1][0], x[1][1]), reverse=True)
            target_col = sorted_cands[0][0]
            target_label = sorted_cands[0][1][2]

    if not target_col:
        return None

    clean_target_label = re.sub(r'^[A-Z0-9_]+\s*-\s*', '', target_label).strip()

    is_avg = any(w in q_low for w in ['rata-rata', 'rerata', 'avg', 'rata'])
    agg_fn = "AVG" if is_avg else "SUM"
    agg_title = "Rata-Rata" if is_avg else "Total Akumulasi"

    try:
        num_expr = f'TRY_CAST(REGEXP_REPLACE(CAST("{target_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS DOUBLE)'
        
        query_sql = f"""
            SELECT 
                COALESCE(NULLIF(TRIM(CAST("{dim_col}" AS VARCHAR)), ''), 'Tidak Terdefinisi') AS dimensi,
                ROUND({agg_fn}({num_expr}), 1) AS nilai_agregat,
                COUNT(*) AS total_desa,
                SUM(CASE WHEN {num_expr} > 0 THEN 1 ELSE 0 END) AS desa_dengan_data,
                MAX({num_expr}) AS nilai_tertinggi
            FROM {table_ref}
            WHERE "{dim_col}" IS NOT NULL AND TRIM(CAST("{dim_col}" AS VARCHAR)) != ''
            GROUP BY 1
            ORDER BY nilai_agregat DESC, total_desa DESC;
        """
        rows = con.execute(query_sql).fetchall()
        if not rows:
            return None

        grand_total = sum(r[1] or 0 for r in rows)
        total_desa_all = sum(r[2] or 0 for r in rows)
        total_desa_aktif = sum(r[3] or 0 for r in rows)

        breakdown = []
        for r in rows:
            val = float(r[1] or 0)
            pct = round((val / grand_total * 100), 1) if grand_total > 0 else 0
            breakdown.append({
                "name": str(r[0]),
                "value": val,
                "formatted_value": f"{val:,.0f}".replace(",", ".") if val.is_integer() else f"{val:,.1f}".replace(",", "."),
                "percent": pct,
                "desa_count": int(r[2]),
                "desa_with_data": int(r[3]),
                "max_value": float(r[4] or 0)
            })

        top_1 = breakdown[0] if breakdown else None
        
        non_zero_rows = [b for b in breakdown if b['value'] > 0]
        bot_1 = non_zero_rows[-1] if len(non_zero_rows) > 1 else (breakdown[-1] if breakdown else None)

        avg_val = round(grand_total / len(breakdown), 1) if breakdown else 0

        if grand_total > 0:
            narrative = (
                f"Berdasarkan rekapitulasi data dari total {total_desa_all} desa/kelurahan terdaftar, "
                f"total {clean_target_label} di seluruh wilayah adalah sebanyak {f'{grand_total:,.0f}'.replace(',', '.')} jiwa/unit. "
                f"Konsentrasi terbesar berada di {dim_label} {top_1['name']} sebanyak {top_1['formatted_value']} "
                f"({top_1['percent']}%), sementara catatan terendah berada di {dim_label} {bot_1['name']} "
                f"dengan {bot_1['formatted_value']}."
            )
        else:
            narrative = (
                f"Berdasarkan rekapitulasi data pada {total_desa_all} desa/kelurahan, "
                f"tidak tercatat adanya angka {clean_target_label} yang aktif pada wilayah yang diperiksa."
            )

        focus_cols = []
        for w_col in ['r101n', 'provinsi', 'r102n', 'kabupaten', 'r103n', 'kecamatan', 'r104n', 'desa']:
            if w_col in existing_cols and existing_cols[w_col] not in focus_cols:
                focus_cols.append(existing_cols[w_col])
        
        if target_col not in focus_cols:
            focus_cols.append(target_col)
            
        # Kolom pendukung di blok yang sama (misal R402A jika target R402B1)
        prefix_cand = re.sub(r'[0-9]+$', '', target_col.lower())
        if len(prefix_cand) >= 4:
            for k, orig in existing_cols.items():
                if k.startswith(prefix_cand) and orig not in focus_cols and len(focus_cols) < 8:
                    focus_cols.append(orig)

        return {
            "is_aggregate": True,
            "query": search_str,
            "target_col": target_col,
            "target_label": target_label,
            "clean_target_label": clean_target_label,
            "dimension_col": dim_col,
            "dimension_label": dim_label,
            "agg_type": agg_fn,
            "agg_title": agg_title,
            "grand_total": grand_total,
            "formatted_total": f"{grand_total:,.0f}".replace(",", "."),
            "total_entities": len(breakdown),
            "total_desa": total_desa_all,
            "desa_with_data": total_desa_aktif,
            "top_1": top_1,
            "bottom_1": bot_1,
            "average": avg_val,
            "formatted_average": f"{avg_val:,.1f}".replace(",", "."),
            "breakdown": breakdown,
            "human_narrative": narrative,
            "focus_columns": focus_cols
        }
    except Exception:
        return None

def build_where_clause(con, table_ref, params, metadata_checks=()):
    try:
        cols_info = con.execute(f"DESCRIBE {table_ref};").fetchall()
        existing_cols = {r[0].lower(): r[0] for r in cols_info}
    except Exception:
        existing_cols = {}

    where_clauses = []
    nlq_info = {"is_nlq": False, "tags": [], "explanation": ""}
    missing_col = (params.get('filters') or {}).get('missing_column')
    if missing_col and str(missing_col).lower() in existing_cols:
        from missing_values import missing_sql
        where_clauses.append(missing_sql(existing_cols[str(missing_col).lower()]))
    qc_col = (params.get('filters') or {}).get('qc_column')
    if qc_col:
        for check in metadata_checks:
            if check["column"].lower() == str(qc_col).lower():
                where_clauses.append(check["condition"])
                break

    # 1. Search filter & Search By
    search = clean_str(params.get('search'))
    search_by = clean_str(params.get('search_by', 'all')).lower()
    if not search:
        filters_map = params.get('filters', {})
        if isinstance(filters_map, dict):
            search = clean_str(filters_map.get('salary_search'))
            if not search:
                search = clean_str(filters_map.get('search'))
            if not search_by or search_by == 'all':
                search_by = clean_str(filters_map.get('search_by', 'all')).lower()

    allow_fuzzy_search = bool(params.get('enable_fuzzy_search', False))
    if search:
        search_clean = search.lower().replace("'", "''")
        nik_col = existing_cols.get('nomor_induk_kependudukan', existing_cols.get('nik', 'nik'))
        kk_col = existing_cols.get('nomor_kartu_keluarga', existing_cols.get('no_kk', existing_cols.get('kk', 'kk')))
        nama_col = existing_cols.get('nama', existing_cols.get('nama_lengkap', 'nama'))

        if search_by == 'nik':
            digits = ''.join(c for c in search if c.isdigit())
            target_str = digits if digits else search_clean
            where_clauses.append(f'CAST("{nik_col}" AS VARCHAR) LIKE \'%{target_str}%\'')
        elif search_by in ('kk', 'no_kk'):
            digits = ''.join(c for c in search if c.isdigit())
            target_str = digits if digits else search_clean
            where_clauses.append(f'CAST("{kk_col}" AS VARCHAR) LIKE \'%{target_str}%\'')
        elif search_by in ('nama', 'nama_lengkap'):
            exact = f'LOWER(CAST("{nama_col}" AS VARCHAR)) LIKE \'%{search_clean}%\''
            fuzzy = fuzzy_word_condition(nama_col, search, allow_fuzzy_search)
            where_clauses.append(f'({exact} OR {fuzzy})' if fuzzy else exact)
        elif search_by in ('wilayah', 'daerah'):
            prov_col = existing_cols.get('provinsi')
            kab_col = existing_cols.get('kabupaten_kota', existing_cols.get('kabupaten'))
            kec_col = existing_cols.get('kecamatan')
            desa_col = existing_cols.get('desa_kelurahan', existing_cols.get('desa'))
            alamat_col = existing_cols.get('alamat')
            w_parts = []
            if prov_col: w_parts.append(f'LOWER(CAST("{prov_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
            if kab_col: w_parts.append(f'LOWER(CAST("{kab_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
            if kec_col: w_parts.append(f'LOWER(CAST("{kec_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
            if desa_col: w_parts.append(f'LOWER(CAST("{desa_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
            if alamat_col: w_parts.append(f'LOWER(CAST("{alamat_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
            for column in (prov_col, kab_col, kec_col, desa_col, alamat_col):
                if column:
                    fuzzy = fuzzy_word_condition(column, search, allow_fuzzy_search)
                    if fuzzy:
                        w_parts.append(fuzzy)
            if w_parts:
                where_clauses.append('(' + ' OR '.join(w_parts) + ')')
        elif search_by in ('jenis_kelamin', 'jk', 'gender'):
            jk_col = existing_cols.get('jenis_kelamin', existing_cols.get('jk', existing_cols.get('gender')))
            if jk_col:
                if any(x in search_clean for x in ['perempuan', 'wanita', 'cewek', 'ibu', 'female', 'p', 'w']):
                    where_clauses.append(f'(LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%perempuan%\' OR LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%wanita%\' OR LOWER(TRIM(CAST("{jk_col}" AS VARCHAR))) IN (\'p\', \'w\', \'female\'))')
                elif any(x in search_clean for x in ['laki', 'pria', 'cowok', 'bapak', 'male', 'l', 'm']):
                    where_clauses.append(f'(LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%laki%\' OR LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%pria%\' OR LOWER(TRIM(CAST("{jk_col}" AS VARCHAR))) IN (\'l\', \'m\', \'male\'))')
                else:
                    where_clauses.append(f'LOWER(CAST("{jk_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
        elif search_by in ('status_kawin', 'status_pernikahan', 'perkawinan'):
            sk_col = existing_cols.get('status_kawin', existing_cols.get('status_pernikahan'))
            if sk_col:
                if any(x in search_clean for x in ['belum', 'lajang', 'single', 'bujang', 'gadis']):
                    where_clauses.append(f'(LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%belum%\' OR LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%lajang%\' OR LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%single%\')')
                elif any(x in search_clean for x in ['cerai', 'janda', 'duda', 'mati']):
                    where_clauses.append(f'(LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%cerai%\' OR LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%janda%\' OR LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%duda%\')')
                elif any(x in search_clean for x in ['kawin', 'menikah', 'nikah', 'berkeluarga']):
                    where_clauses.append(f'((LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%kawin%\' OR LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%nikah%\' OR LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%menikah%\') AND LOWER(CAST("{sk_col}" AS VARCHAR)) NOT LIKE \'%belum%\')')
                else:
                    where_clauses.append(f'LOWER(CAST("{sk_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
        elif search_by in ('status_bekerja', 'pekerjaan'):
            sb_col = existing_cols.get('status_bekerja', existing_cols.get('pekerjaan'))
            if sb_col:
                if any(x in search_clean for x in ['irt', 'ibu rumah tangga', 'mengurus rumah tangga']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%rumah tangga%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%irt%\')')
                elif any(x in search_clean for x in ['tani', 'petani', 'pekebun']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%petani%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%tani%\')')
                elif any(x in search_clean for x in ['sopir', 'supir', 'driver', 'ojek']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%sopir%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%supir%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%driver%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%ojek%\')')
                elif any(x in search_clean for x in ['tidak', 'belum', 'nganggur', 'pengangguran']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%tidak%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%belum%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%nganggur%\')')
                elif any(x in search_clean for x in ['pns', 'asn']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%pns%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%asn%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%pegawai negeri%\')')
                elif any(x in search_clean for x in ['guru', 'dosen']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%guru%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%dosen%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%pendidik%\')')
                elif any(x in search_clean for x in ['dagang', 'pedagang', 'toko', 'warung', 'wiraswasta']):
                    where_clauses.append(f'(LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%dagang%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%toko%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%warung%\' OR LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%wiraswasta%\')')
                else:
                    where_clauses.append(f'LOWER(CAST("{sb_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
        elif search_by in ('status_bantuan', 'bantuan'):
            sba_col = existing_cols.get('status_bantuan')
            if sba_col:
                where_clauses.append(f'LOWER(CAST("{sba_col}" AS VARCHAR)) LIKE \'%{search_clean}%\'')
        elif search_by in existing_cols:
            actual_col = existing_cols[search_by]
            exact = f'LOWER(CAST("{actual_col}" AS VARCHAR)) LIKE \'%{search_clean}%\''
            fuzzy = fuzzy_word_condition(actual_col, search, allow_fuzzy_search)
            where_clauses.append(f'({exact} OR {fuzzy})' if fuzzy else exact)
        else:
            # 1. Cek Kueri Analitik / Agregasi Otomatis (Tanpa LLM)
            agg_insight = parse_aggregate_insight(search, existing_cols, con, table_ref)
            if agg_insight:
                t_col = agg_insight['target_col']
                try:
                    num_check = con.execute(f'SELECT COUNT(*) FROM {table_ref} WHERE TRY_CAST("{t_col}" AS DOUBLE) > 0;').fetchone()[0]
                    if num_check > 0:
                        where_clauses.append(f'TRY_CAST("{t_col}" AS DOUBLE) > 0')
                    else:
                        where_clauses.append(f'("{t_col}" IS NOT NULL AND TRIM(CAST("{t_col}" AS VARCHAR)) != \'\')')
                except Exception:
                    where_clauses.append(f'("{t_col}" IS NOT NULL AND TRIM(CAST("{t_col}" AS VARCHAR)) != \'\')')

                nlq_info = {
                    "is_nlq": True,
                    "is_aggregate": True,
                    "tags": ["Analisis Agregat", agg_insight["clean_target_label"], agg_insight["dimension_label"]],
                    "explanation": f"Menampilkan data {agg_insight['clean_target_label']} menurut {agg_insight['dimension_label']}",
                    "order_by": f'TRY_CAST("{t_col}" AS DOUBLE) DESC NULLS LAST',
                    "aggregate_insight": agg_insight
                }
            else:
                # Global 'all' search: first check Smart Semantic NLQ Parser
                nlq_sql, nlq_tags, nlq_expl, nlq_order = parse_semantic_nlq(
                    search, existing_cols, table_ref, allow_fuzzy=allow_fuzzy_search
                )
                if nlq_tags or nlq_order:
                    if nlq_sql:
                        where_clauses.append(f'({nlq_sql})')
                    nlq_info = {
                        "is_nlq": True,
                        "tags": nlq_tags,
                        "explanation": nlq_expl,
                        "order_by": nlq_order
                    }
                elif len(search) == 16 and search.isdigit():
                    where_clauses.append(f'(CAST("{nik_col}" AS VARCHAR) = \'{search}\' OR CAST("{kk_col}" AS VARCHAR) = \'{search}\')')
                else:
                    skip_cols = {'id', 'quality_issues', 'extra_attributes', 'created_at', 'updated_at'}
                    searchable_cols = [col_orig for col_lower, col_orig in existing_cols.items() if col_lower not in skip_cols]
                    if searchable_cols:
                        or_terms = [f'LOWER(CAST("{c}" AS VARCHAR)) LIKE \'%{search_clean}%\'' for c in searchable_cols]
                        or_terms.extend(condition for c in searchable_cols
                                        if (condition := fuzzy_word_condition(c, search, allow_fuzzy_search)))
                        where_clauses.append('(' + ' OR '.join(or_terms) + ')')

    # 1b. Bulk Search (NIK / KK)
    bulk_raw = params.get('bulk_search')
    if not bulk_raw:
        filters_map = params.get('filters', {})
        if isinstance(filters_map, dict):
            bulk_raw = filters_map.get('bulk_search')
    
    if bulk_raw:
        bulk_field = clean_str(params.get('bulk_field', 'nik')).lower()
        if not bulk_field or bulk_field == 'nik':
            filters_map = params.get('filters', {})
            if isinstance(filters_map, dict):
                bulk_field = clean_str(filters_map.get('bulk_field', 'nik')).lower()
        
        import re
        if isinstance(bulk_raw, list):
            raw_items = bulk_raw
        else:
            raw_items = re.split(r'[\r\n,;\s]+', str(bulk_raw).strip())
        
        cleaned_items = []
        for it in raw_items:
            c = re.sub(r'[^0-9A-Za-z]', '', str(it).strip())
            if c:
                cleaned_items.append(c)
        
        # Deduplicate preserving order (up to 5000 items)
        cleaned_items = list(dict.fromkeys(cleaned_items))[:5000]
        if cleaned_items:
            if bulk_field in ('kk', 'no_kk', 'nomor_kartu_keluarga'):
                target_bulk_col = existing_cols.get('nomor_kartu_keluarga', existing_cols.get('no_kk', existing_cols.get('kk', 'kk')))
            else:
                target_bulk_col = existing_cols.get('nomor_induk_kependudukan', existing_cols.get('nik', 'nik'))
            
            in_vals = ", ".join(["'" + v.replace("'", "''") + "'" for v in cleaned_items])
            where_clauses.append(f'CAST("{target_bulk_col}" AS VARCHAR) IN ({in_vals})')

    # 2. Quality status filter
    quality_status = clean_str(params.get('quality_status'))
    if not quality_status:
        filters_map_qs = params.get('filters', {})
        if isinstance(filters_map_qs, dict):
            quality_status = clean_str(filters_map_qs.get('quality_status'))

    if quality_status and quality_status.lower() != 'semua':
        qs_col = existing_cols.get('quality_status', 'quality_status')
        if quality_status.lower() in ('error', 'bermasalah', 'anomali', 'issues'):
            where_clauses.append(f'("{qs_col}" != \'Valid\' AND "{qs_col}" IS NOT NULL)')
        else:
            qs_escaped = quality_status.replace("'", "''").lower()
            where_clauses.append(f'LOWER(CAST("{qs_col}" AS VARCHAR)) = \'{qs_escaped}\'')

    # 3. Dynamic multi-checkbox / column filters
    filters_map = params.get('filters', {})
    if isinstance(filters_map, dict):
        # Dynamic custom filter pair
        c_col = clean_str(filters_map.get('salary_filter_col', filters_map.get('custom_filter_col', '')))
        c_val = clean_str(filters_map.get('salary_filter_val', filters_map.get('custom_filter_val', '')))
        if c_col and c_val and c_val.lower() != 'semua':
            target_custom = resolve_target_column(c_col, existing_cols)
            if target_custom:
                c_clean = c_val.lower().replace("'", "''")
                where_clauses.append(f'LOWER(CAST("{target_custom}" AS VARCHAR)) LIKE \'%{c_clean}%\'')

        excluded_param_keys = (
            'page', 'search', 'search_by', 'bulk_search', 'bulk_field', 'quality_status', '_token', 'missing_column', 'qc_column',
            'salary_filter_col', 'salary_filter_val', 'custom_filter_col', 'custom_filter_val',
            'order_by', 'sort_by', 'salary_sort', 'per_page', 'limit', 'salary_limit',
            'salary_metric_var', 'salary_group_col', 'salary_search', 'export', 'selected_columns', 'columns_mode'
        )

        for req_key, user_val in filters_map.items():
            if user_val is None or req_key in excluded_param_keys:
                continue
            
            if isinstance(user_val, list):
                val_arr = [clean_str(v) for v in user_val if clean_str(v) and clean_str(v).lower() != 'semua']
            else:
                val_arr = [clean_str(v) for v in str(user_val).split(',') if clean_str(v) and clean_str(v).lower() != 'semua']
            
            if not val_arr:
                continue

            raw_key = str(req_key).strip().lower()
            col_key = raw_key[7:] if raw_key.startswith('salary_') else raw_key

            # Wilayah / Daerah multi-column filter handling
            if col_key in ('wilayah', 'daerah') or raw_key in ('wilayah', 'daerah', 'salary_wilayah', 'salary_daerah'):
                prov_col = existing_cols.get('provinsi')
                kab_col = existing_cols.get('kabupaten_kota', existing_cols.get('kabupaten'))
                kec_col = existing_cols.get('kecamatan')
                w_parts = []
                for item in val_arr:
                    item_clean = str(item).strip().lower().replace("'", "''")
                    sub_parts = []
                    if prov_col: sub_parts.append(f'LOWER(CAST("{prov_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    if kab_col: sub_parts.append(f'LOWER(CAST("{kab_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    if kec_col: sub_parts.append(f'LOWER(CAST("{kec_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    if sub_parts:
                        w_parts.append('(' + ' OR '.join(sub_parts) + ')')
                if w_parts:
                    where_clauses.append('(' + ' OR '.join(w_parts) + ')')
                continue

            target_col = resolve_target_column(col_key, existing_cols)
            if not target_col:
                continue

            # Process filter values for target_col
            or_parts = []
            for item in val_arr:
                item_str = str(item).strip()
                item_clean = item_str.lower().replace("'", "''")
                
                # Age / Umur filter handling
                if any(x in col_key for x in ['usia', 'umur', 'age']) or target_col in ('usia', 'umur'):
                    if 'balita' in item_clean or '< 6' in item_clean or '<6' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) < 6')
                    elif 'anak' in item_clean or 'sekolah' in item_clean or '6-17' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) BETWEEN 6 AND 17')
                    elif 'produktif' in item_clean or 'kerja' in item_clean or 'dewasa' in item_clean or '18-59' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) BETWEEN 18 AND 59')
                    elif 'lansia' in item_clean or '> 60' in item_clean or '>= 60' in item_clean or '>=60' in item_clean or '>60' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) >= 60')
                    elif '<' in item_clean:
                        num_str = ''.join(c for c in item_clean if c.isdigit())
                        if num_str:
                            or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) < {int(num_str)}')
                        else:
                            or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    elif '>' in item_clean or '≥' in item_clean or '>=' in item_clean:
                        num_str = ''.join(c for c in item_clean if c.isdigit())
                        if num_str:
                            op = '>=' if ('≥' in item_clean or '>=' in item_clean) else '>'
                            or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) {op} {int(num_str)}')
                        else:
                            or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    elif '-' in item_str:
                        parts = item_str.split('-')
                        p0 = ''.join(c for c in parts[0] if c.isdigit())
                        p1 = ''.join(c for c in parts[1] if c.isdigit())
                        if p0 and p1:
                            or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) BETWEEN {int(p0)} AND {int(p1)}')
                        else:
                            or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    elif item_str.isdigit():
                        or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) = {int(item_str)}')
                    else:
                        or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')

                # Desil filter handling
                elif 'desil' in col_key or target_col in ('desil', 'desil_nasional'):
                    if '-' in item_str:
                        parts = item_str.split('-')
                        p0 = ''.join(c for c in parts[0] if c.isdigit())
                        p1 = ''.join(c for c in parts[1] if c.isdigit())
                        if p0 and p1:
                            or_parts.append(f'TRY_CAST("{target_col}" AS INTEGER) BETWEEN {int(p0)} AND {int(p1)}')
                        else:
                            or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    else:
                        digits = ''.join(c for c in item_str if c.isdigit())
                        if digits and 1 <= int(digits) <= 10:
                            or_parts.append(f'(TRY_CAST("{target_col}" AS INTEGER) = {int(digits)} OR CAST("{target_col}" AS VARCHAR) = \'{digits}\')')
                        else:
                            or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')

                # Gender / Jenis Kelamin filter handling
                elif any(x in col_key for x in ['jenis_kelamin', 'gender', 'jk', 'sex']) or target_col in ('jenis_kelamin', 'jk'):
                    if item_clean in ('laki-laki', 'l', 'pria', 'laki'):
                        or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) IN (\'laki-laki\', \'l\', \'pria\')')
                    elif item_clean in ('perempuan', 'p', 'wanita'):
                        or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) IN (\'perempuan\', \'p\', \'wanita\')')
                    else:
                        or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')

                # NIK / KK digit prefix or exact match
                elif any(x in col_key for x in ['nik', 'nomor_induk_kependudukan', 'kk', 'nomor_kartu_keluarga']) or target_col in ('nik', 'nomor_induk_kependudukan', 'kk', 'nomor_kartu_keluarga', 'no_kk'):
                    digits = ''.join(c for c in item_str if c.isdigit())
                    if digits:
                        or_parts.append(f'CAST("{target_col}" AS VARCHAR) LIKE \'%{digits}%\'')
                    else:
                        or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')

                # Salary / Gaji filter handling (ONLY when col_key is really a salary dimension)
                elif any(x in col_key for x in ['gaji', 'pendapatan', 'penghasilan', 'salary', 'income']) or target_col in ('gaji', 'gaji_bulanan'):
                    num_only = item_str.replace('.', '').replace(',', '')
                    if '< 1.5' in item_clean or '< 1,5' in item_clean or '< 1500000' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) < 1500000')
                    elif '< 3' in item_clean or '<3' in item_clean or '< 3000000' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) < 3000000')
                    elif ('1.5' in item_clean or '1,5' in item_clean) and '3' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) BETWEEN 1500000 AND 3000000')
                    elif '3' in item_clean and '5' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) BETWEEN 3000000 AND 5000000')
                    elif '5' in item_clean and '10' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) BETWEEN 5000000 AND 10000000')
                    elif '> 10' in item_clean or '>10' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) > 10000000')
                    elif '> 5' in item_clean or '>5' in item_clean:
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) > 5000000')
                    elif '-' in item_str and not any(c.isalpha() for c in item_str):
                        parts = item_str.split('-')
                        p0 = ''.join(c for c in parts[0] if c.isdigit())
                        p1 = ''.join(c for c in parts[1] if c.isdigit())
                        if p0 and p1:
                            or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) BETWEEN {float(p0)} AND {float(p1)}')
                        else:
                            or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')
                    elif num_only.isdigit():
                        exact_val = float(num_only)
                        or_parts.append(f'TRY_CAST("{target_col}" AS DOUBLE) = {exact_val}')
                    else:
                        or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')

                # General text filter (Nama, Alamat, Wilayah, Pekerjaan, dll)
                else:
                    or_parts.append(f'LOWER(CAST("{target_col}" AS VARCHAR)) LIKE \'%{item_clean}%\'')

            if or_parts:
                where_clauses.append('(' + ' OR '.join(or_parts) + ')')

    where_sql = (' WHERE ' + ' AND '.join(where_clauses)) if where_clauses else ''
    return where_sql, existing_cols, nlq_info

def run_duckdb_query():
    db_path = sys.argv[1] if len(sys.argv) > 1 else 'database/database.sqlite'
    mode = sys.argv[2] if len(sys.argv) > 2 else 'distinct_values'
    params_str = sys.argv[3] if len(sys.argv) > 3 else '{}'

    try:
        if params_str.startswith('@'):
            with open(params_str[1:], 'r', encoding='utf-8') as params_file:
                params = json.load(params_file)
        elif params_str.startswith('{'):
            params = json.loads(params_str)
        else:
            params = json.loads(base64.b64decode(params_str).decode('utf-8'))
    except Exception:
        params = {}

    dataset_specs = params.get('dataset_specs') if isinstance(params.get('dataset_specs'), list) else []
    first_spec_path = dataset_specs[0].get('path') if mode in ('aggregate_summary', 'aggregate_options') and dataset_specs and isinstance(dataset_specs[0], dict) else None
    duck_file = params.get('dataset_path') or first_spec_path or os.path.join(os.path.dirname(db_path), 'dataset.duckdb')
    
    if os.path.exists(duck_file) and os.path.getsize(duck_file) > 0:
        con = duckdb.connect(duck_file, read_only=True)
        table_ref = "individus"
    else:
        # Fallback empty response if DuckDB dataset does not exist
        print(f"[DUCKDB_EMPTY] Dataset duckdb file missing", flush=True)
        sys.exit(0)

    missing_columns = []
    positions = {}
    metadata_checks = []
    coverage = None
    metadata_error = None
    if mode in ('page_data', 'export_search_csv', 'kpi_metrics', 'salary_breakdown', 'preview'):
        missing_columns = data_columns(con)
        positions = column_positions(con)
        try:
            metadata_checks, coverage = compile_checks(con, missing_columns, active_variables(), positions)
        except (OSError, ValueError, TypeError, AttributeError) as exc:
            metadata_error = str(exc)
        table_ref = prepare_quality_view(con, missing_columns, metadata_checks,
                                         preserve_metadata=bool(metadata_error), include_issues=mode == 'export_search_csv',
                                         positions=positions)
    where_sql, existing_cols, nlq_info = build_where_clause(con, table_ref, params, metadata_checks)
    # The unfiltered table can show exact per-row QC without scanning every
    # column of every row for aggregate insights on each page load.
    summary_cacheable = (mode == 'page_data' and not where_sql and not clean_str(params.get('search'))
                         and params.get('order_by', 'id_desc') in ('id_desc', 'id_asc', ''))
    defer_summary = bool(summary_cacheable and params.get('defer_summary'))
    if defer_summary:
        table_ref = "individus"

    if mode == 'total_system_rows':
        try:
            total = con.execute(f"SELECT COUNT(*) FROM {table_ref};").fetchone()[0]
            print(f"[DUCKDB_COUNT_RESULT] {json.dumps({'total_system_rows': total})}", flush=True)
        except Exception as e:
            print(f"[DUCKDB_ERROR] Count failed: {e}", flush=True)

    elif mode in ('aggregate_summary', 'aggregate_options'):
        try:
            specs = [spec for spec in dataset_specs if isinstance(spec, dict) and isinstance(spec.get('path'), str)] or [
                {'id': 'single', 'path': duck_file, 'title': os.path.basename(duck_file), 'year': None}
            ]
            connections = []
            for index, spec in enumerate(specs):
                if not os.path.isfile(spec['path']) or os.path.getsize(spec['path']) <= 0:
                    continue
                db_con = con if os.path.abspath(spec['path']) == os.path.abspath(duck_file) else duckdb.connect(spec['path'], read_only=True)
                connections.append((spec, db_con))
            if not connections:
                raise RuntimeError('Tidak ada database dataset terpilih yang dapat dibuka.')
            excluded = {'id', 'quality_status', 'quality_issues', 'created_at', 'updated_at', 'extra_attributes'}
            column_maps = []
            all_columns = []
            for _, db_con in connections:
                found = [str(row[1]) for row in db_con.execute("PRAGMA table_info('individus')").fetchall() if str(row[1]).lower() not in excluded]
                column_maps.append({column.lower(): column for column in found})
                for column in found:
                    if column.lower() not in {existing.lower() for existing in all_columns}:
                        all_columns.append(column)
            columns = all_columns
            by_lower = {column.lower(): column for column in all_columns}
            region_aliases = {
                'provinsi': ['r101n', 'nama_provinsi', 'provinsi', 'province', 'r101c', 'kode_provinsi'],
                'kabupaten_kota': ['r102n', 'nama_kabupaten', 'kabupaten_kota', 'kabupaten', 'kota', 'r102c', 'kode_kabupaten'],
                'kecamatan': ['r103n', 'nama_kecamatan', 'kecamatan', 'r103c', 'kode_kecamatan'],
                'desa': ['r104n', 'nama_desa', 'kelurahan_desa', 'desa', 'kelurahan', 'village', 'r104c', 'kode_desa', 'r106b', 'kode_desa_permendagri'],
            }
            region_label_terms = {
                'provinsi': ['provinsi', 'province'],
                'kabupaten_kota': ['kabupaten', 'kabupaten kota', 'regency'],
                'kecamatan': ['kecamatan', 'district'],
                'desa': ['nama desa', 'kode desa', 'kelurahan desa', 'village'],
            }
            column_labels = params.get('column_labels') if isinstance(params.get('column_labels'), dict) else {}
            def normalize_column_name(value):
                return ''.join(character for character in str(value).lower() if character.isalnum())
            region_maps = []
            region_dimensions = []
            for cols in column_maps:
                normalized_columns = {normalize_column_name(column): column for column in cols.values()}
                region_map = {}
                for dimension, aliases in region_aliases.items():
                    for alias in aliases:
                        match = normalized_columns.get(normalize_column_name(alias))
                        if match:
                            region_map[dimension] = match
                            break
                    if dimension not in region_map:
                        for raw_column, actual_column in cols.items():
                            semantic_label = normalize_column_name(column_labels.get(raw_column, ''))
                            if any(normalize_column_name(term) in semantic_label for term in region_label_terms[dimension]):
                                region_map[dimension] = actual_column
                                break
                region_maps.append(region_map)
                for dimension in region_map:
                    if dimension not in region_dimensions:
                        region_dimensions.append(dimension)
            requested = params.get('group_by') or []
            requested_group_by = list(dict.fromkeys(by_lower[value.lower()] for value in requested
                                                    if isinstance(value, str) and value.lower() in by_lower))[:3]
            automatic_region_columns = []
            for dimension in ('provinsi', 'kabupaten_kota', 'kecamatan', 'desa'):
                for region_map in region_maps:
                    column = region_map.get(dimension)
                    if column and column.lower() in by_lower and column not in automatic_region_columns:
                        automatic_region_columns.append(by_lower[column.lower()])
                        break
            auto_lower = {item.lower() for item in automatic_region_columns}
            include_geography = bool(params.get('include_geography'))
            combine_target_values = bool(params.get('combine_target_values'))
            group_by = (automatic_region_columns if include_geography else []) + [item for item in requested_group_by if item.lower() not in auto_lower]
            requested_variables = params.get('variables') or []
            variables = list(dict.fromkeys(by_lower[value.lower()] for value in requested_variables
                                           if isinstance(value, str) and value.lower() in by_lower))[:12]
            filters = params.get('value_filters') if isinstance(params.get('value_filters'), dict) else {}
            filters_active = bool(params.get('filters_active'))
            dimension_filters = params.get('dimension_filters') if isinstance(params.get('dimension_filters'), dict) else {}
            aggregate_method = params.get('aggregate_method') if params.get('aggregate_method') in ('count', 'sum') else 'count'
            variable_values = {}
            output_rows = []
            total_groups = 0
            truncated = False
            group_select_parts = []
            group_clause_parts = []
            for col in group_by:
                quoted_group = '"' + col.replace('"', '""') + '"'
                group_select_parts.append(f"COALESCE(NULLIF(TRIM(CAST({quoted_group} AS VARCHAR)), ''), '(Kosong)') AS {quoted_group}")
                group_clause_parts.append(quoted_group)
            group_select = ''.join(', ' + part for part in group_select_parts)
            group_clause = ''.join(', ' + part for part in group_clause_parts)
            for column in variables:
                merged_values = {}
                for (spec, db_con), cols, region_map in zip(connections, column_maps, region_maps):
                    actual_column = cols.get(column.lower())
                    if not actual_column: continue
                    quoted = '"' + actual_column.replace('"', '""') + '"'
                    values = db_con.execute(f"SELECT COALESCE(NULLIF(TRIM(CAST({quoted} AS VARCHAR)), ''), '(Kosong)') AS value, COUNT(*) AS jumlah FROM individus GROUP BY 1").fetchall()
                    for value, count in values:
                        value = str(value)
                        merged_values[value] = merged_values.get(value, 0) + int(count)
                # Return every observed value. A fixed top-N cap can silently hide
                # valid categories from the aggregate value picker.
                variable_values[column] = [
                    {'value': value, 'count': count}
                    for value, count in sorted(merged_values.items(), key=lambda item: (-item[1], item[0]))
                ]
                if mode == 'aggregate_options':
                    continue
                selected_values = filters.get(column, filters.get(column.lower())) if isinstance(filters, dict) else None
                for (spec, db_con), cols, region_map in zip(connections, column_maps, region_maps):
                    actual_column = cols.get(column.lower())
                    if not actual_column: continue
                    quoted = '"' + actual_column.replace('"', '""') + '"'
                    where_parts = []
                    missing_dimension = False
                    for dimension, dimension_value in dimension_filters.items():
                        if not isinstance(dimension, str) or not isinstance(dimension_value, (str, int, float)) or not str(dimension_value).strip():
                            continue
                        actual_dimension = cols.get(dimension.lower())
                        if not actual_dimension:
                            missing_dimension = True
                            break
                        quoted_dimension = '"' + actual_dimension.replace('"', '""') + '"'
                        escaped_dimension_value = str(dimension_value).strip().replace("'", "''").lower()
                        where_parts.append("LOWER(COALESCE(NULLIF(TRIM(CAST(" + quoted_dimension + " AS VARCHAR)), ''), '(Kosong)')) = '" + escaped_dimension_value + "'")
                    if missing_dimension:
                        continue
                    if filters_active and isinstance(selected_values, list):
                        safe_values = [str(value).replace("'", "''") for value in selected_values if isinstance(value, (str, int, float)) and str(value) != '__padu_values_present__']
                        if not safe_values: continue
                        where_parts.append("COALESCE(NULLIF(TRIM(CAST(" + quoted + " AS VARCHAR)), ''), '(Kosong)') IN (" + ','.join("'" + value + "'" for value in safe_values) + ')')
                    where_values = ' WHERE ' + ' AND '.join(where_parts) if where_parts else ''
                    dataset_id = str(spec.get('id') or '')
                    dataset_title = str(spec.get('title') or os.path.basename(spec['path']))
                    dataset_year = str(spec.get('year') or '')
                    local_groups = [item for item in group_by if item.lower() in cols]
                    local_group_select = ''.join(', COALESCE(NULLIF(TRIM(CAST("' + cols[item.lower()].replace('"', '""') + '" AS VARCHAR)), \'\'), \'(Kosong)\') AS "' + item.replace('"', '""') + '"' for item in local_groups)
                    local_group_clause = ''.join(', "' + item.replace('"', '""') + '"' for item in local_groups)
                    if aggregate_method == 'sum':
                        total_value_label = 'Total terpilih' if combine_target_values else 'Total'
                        query = (f"SELECT '{column.replace(chr(39), chr(39)*2)}' AS variable, '{total_value_label}' AS value"
                                 f"{local_group_select}, COALESCE(SUM(TRY_CAST({quoted} AS DOUBLE)), 0) AS count FROM individus{where_values} "
                                 f"GROUP BY 1, 2{local_group_clause} ORDER BY count DESC LIMIT 1000")
                    else:
                        target_value_expression = "'Total terpilih'" if combine_target_values else f"COALESCE(NULLIF(TRIM(CAST({quoted} AS VARCHAR)), ''), '(Kosong)')"
                        query = (f"SELECT '{column.replace(chr(39), chr(39)*2)}' AS variable, "
                                 f"{target_value_expression} AS value"
                                 f"{local_group_select}, COUNT(*) AS count FROM individus{where_values} "
                                 f"GROUP BY 1, 2{local_group_clause} ORDER BY count DESC LIMIT 1000")
                    rows = db_con.execute(query).fetchall()
                    if len(rows) == 1000: truncated = True
                    keys = ['variable', 'value'] + local_groups + ['count']
                    for row in rows:
                        item = dict(zip(keys, [str(value) if isinstance(value, str) else value for value in row]))
                        item.update({'dataset_id': dataset_id, 'dataset_title': dataset_title, 'year': dataset_year})
                        for missing_group in group_by:
                            item.setdefault(missing_group, '(Kosong)')
                        output_rows.append(item)
                    total_groups += len(rows)
                    if len(output_rows) >= 15000:
                        output_rows = output_rows[:15000]
                        truncated = True
                        break
                if len(output_rows) >= 15000: break
            for spec, db_con in connections:
                if db_con is not con: db_con.close()
            print('[DUCKDB_AGGREGATE_RESULT] ' + json.dumps({
                'columns': columns, 'group_by': group_by, 'variables': variables,
                'region_dimensions': region_dimensions,
                'region_columns': automatic_region_columns,
                'variable_values': variable_values, 'rows': output_rows, 'total_rows': int(total_groups),
                'truncated': truncated,
            }, ensure_ascii=True), flush=True)
        except Exception as exc:
            print('[DUCKDB_AGGREGATE_RESULT] ' + json.dumps({
                'columns': [], 'rows': [], 'total_rows': 0, 'error': str(exc),
            }), flush=True)

    elif mode == 'page_data':
        page = int(params.get('page', 1))
        per_page = int(params.get('per_page', 15))
        offset = (page - 1) * per_page

        try:
            # 1. Total system rows
            total_system_rows = con.execute(f"SELECT COUNT(*) FROM {table_ref};").fetchone()[0]

            # 2. Filtered total count
            filtered_total = con.execute(f"SELECT COUNT(*) FROM {table_ref}{where_sql};").fetchone()[0]
            if filtered_total == 0 and clean_str(params.get('search')) and not params.get('enable_fuzzy_search'):
                fuzzy_params = dict(params)
                fuzzy_params['enable_fuzzy_search'] = True
                fuzzy_where, fuzzy_cols, fuzzy_nlq = build_where_clause(
                    con, table_ref, fuzzy_params, metadata_checks
                )
                fuzzy_total = con.execute(f"SELECT COUNT(*) FROM {table_ref}{fuzzy_where};").fetchone()[0]
                if fuzzy_total:
                    where_sql, existing_cols, nlq_info = fuzzy_where, fuzzy_cols, fuzzy_nlq
                    filtered_total = fuzzy_total

            # 3. Paginated items
            cols_list = list(existing_cols.values())
            select_cols = ", ".join([f'"{c}"' for c in cols_list])
            
            order_param = str(params.get('order_by', params.get('sort_by', ''))).lower().strip()
            if nlq_info and nlq_info.get('order_by'):
                order_param = nlq_info['order_by']

            salary_col = existing_cols.get('gaji_bulanan', existing_cols.get('gaji', None))
            usia_col = existing_cols.get('usia', existing_cols.get('umur', None))
            nama_col = existing_cols.get('nama', existing_cols.get('nama_lengkap', None))
            kk_col = existing_cols.get('nomor_kartu_keluarga', existing_cols.get('no_kk', existing_cols.get('kk', None)))
            kec_col = existing_cols.get('kecamatan', existing_cols.get('kabupaten_kota', None))
            
            if 'gaji' in existing_cols:
                num_salary = '"gaji"'
            elif salary_col:
                num_salary = f'TRY_CAST(REGEXP_REPLACE(CAST("{salary_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS DOUBLE)'
            else:
                num_salary = 'id'

            if 'umur' in existing_cols:
                num_usia = '"umur"'
            elif usia_col:
                num_usia = f'TRY_CAST(REGEXP_REPLACE(CAST("{usia_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS INTEGER)'
            else:
                num_usia = 'id'

            nik_col = existing_cols.get('nomor_induk_kependudukan', existing_cols.get('nik', 'nik'))
            tgl_col = existing_cols.get('tanggal_lahir', existing_cols.get('tgl_lahir', None))
            desil_col = existing_cols.get('desil_nasional', existing_cols.get('desil', None))
            num_desil = f'TRY_CAST("{desil_col}" AS INTEGER)' if desil_col else 'id'

            if nlq_info and nlq_info.get('order_by') and ' ' in str(nlq_info['order_by']):
                order_clause = f"{nlq_info['order_by']}, id ASC"
            elif order_param in ('kk_asc', 'kk', 'per_kk', 'no_kk', 'nomor_kk', 'kk_sama') and kk_col:
                order_clause = f'CAST("{kk_col}" AS VARCHAR) ASC, id ASC'
            elif order_param in ('kk_desc', 'no_kk_desc') and kk_col:
                order_clause = f'CAST("{kk_col}" AS VARCHAR) DESC, id DESC'
            elif order_param in ('wilayah_asc', 'kecamatan_asc', 'wilayah', 'kecamatan') and kec_col:
                order_clause = f'"{kec_col}" ASC, id ASC'
            elif order_param in ('gaji_desc', 'salary_desc', 'max_gaji', 'avg_desc', 'tertinggi'):
                order_clause = f"{num_salary} DESC NULLS LAST, id DESC"
            elif order_param in ('gaji_asc', 'salary_asc', 'min_gaji', 'avg_asc', 'terendah'):
                order_clause = f"{num_salary} ASC NULLS LAST, id ASC"
            elif order_param in ('usia_desc', 'umur_desc'):
                order_clause = f"{num_usia} DESC NULLS LAST, id DESC"
            elif order_param in ('usia_asc', 'umur_asc'):
                order_clause = f"{num_usia} ASC NULLS LAST, id ASC"
            elif order_param in ('nama_asc', 'name_asc') and nama_col:
                order_clause = f'LOWER(CAST("{nama_col}" AS VARCHAR)) ASC, id ASC'
            elif order_param in ('nama_desc', 'name_desc') and nama_col:
                order_clause = f'LOWER(CAST("{nama_col}" AS VARCHAR)) DESC, id DESC'
            elif order_param in ('nik_asc', 'nik_up'):
                order_clause = f'CAST("{nik_col}" AS VARCHAR) ASC, id ASC'
            elif order_param in ('nik_desc', 'nik_down'):
                order_clause = f'CAST("{nik_col}" AS VARCHAR) DESC, id DESC'
            elif order_param in ('tgl_asc', 'tgl_lahir_asc', 'lahir_asc') and tgl_col:
                order_clause = f'"{tgl_col}" ASC NULLS LAST, id ASC'
            elif order_param in ('tgl_desc', 'tgl_lahir_desc', 'lahir_desc') and tgl_col:
                order_clause = f'"{tgl_col}" DESC NULLS LAST, id DESC'
            elif order_param in ('desil_asc', 'desil_up') and desil_col:
                order_clause = f"{num_desil} ASC NULLS LAST, id ASC"
            elif order_param in ('desil_desc', 'desil_down') and desil_col:
                order_clause = f"{num_desil} DESC NULLS LAST, id DESC"
            elif order_param == 'id_asc':
                order_clause = "id ASC"
            else:
                order_clause = "id DESC"

            rows = con.execute(f"SELECT {select_cols} FROM {table_ref}{where_sql} ORDER BY {order_clause} LIMIT {per_page} OFFSET {offset};").fetchall()
            findings_by_id = page_findings(con, [r[cols_list.index('id')] for r in rows], missing_columns, metadata_checks, positions)

            items = []
            for r in rows:
                row_dict = {}
                for idx, col_name in enumerate(cols_list):
                    val = r[idx]
                    if isinstance(val, (list, dict)):
                        row_dict[col_name] = val
                    elif val is None:
                        row_dict[col_name] = None
                    else:
                        row_dict[col_name] = str(val)
                if defer_summary:
                    original = row_dict.get("quality_issues") or []
                    previous = [issue for issue in original if not str(issue).startswith(
                        ("[KOSONG] ",) if metadata_error else ("[KOSONG] ", "[METADATA] "))]
                    findings = findings_by_id.get(r[cols_list.index('id')], [])
                    prior_warning = row_dict.get("quality_status") == "Warning" and (not original or bool(previous))
                    if row_dict.get("quality_status") != "Critical":
                        row_dict["quality_status"] = "Warning" if prior_warning or findings else "Valid"
                    row_dict["quality_issues"] = previous + findings
                else:
                    row_dict["quality_issues"] = (row_dict.get("quality_issues") or []) + findings_by_id.get(r[cols_list.index('id')], [])
                items.append(row_dict)

            # 4. Filtered summary stats
            kk_col = existing_cols.get('nomor_kartu_keluarga', existing_cols.get('no_kk', existing_cols.get('kk', 'kk')))
            stats_row = (total_system_rows, 0, 0, 0, 0, 0) if defer_summary else con.execute(f"""
                SELECT 
                    COUNT(*) as total_rows,
                    COUNT(DISTINCT "{kk_col}") as total_kk,
                    SUM(CASE WHEN quality_status = 'Valid' THEN 1 ELSE 0 END) as valid_cnt,
                    SUM(CASE WHEN quality_status = 'Warning' THEN 1 ELSE 0 END) as warn_cnt,
                    SUM(CASE WHEN quality_status = 'Critical' THEN 1 ELSE 0 END) as critical_cnt,
                    SUM(CASE WHEN len(quality_issues) >= 3 THEN 1 ELSE 0 END) as multi_err_cnt
                FROM {table_ref}{where_sql};
            """).fetchone()

            stats = {
                "total_rows": int(stats_row[0] or 0),
                "total_kk": int(stats_row[1] or 0),
                "valid_count": int(stats_row[2] or 0),
                "warning_count": int(stats_row[3] or 0),
                "critical_count": int(stats_row[4] or 0),
                "multi_error_count": int(stats_row[5] or 0),
                "error_count": int((stats_row[3] or 0) + (stats_row[4] or 0))
            }

            # 5. Top 6 issue records for audit sidebar
            issue_rows = [] if defer_summary else con.execute(f"SELECT {select_cols} FROM {table_ref} WHERE quality_status = 'Critical' ORDER BY id DESC LIMIT 6;").fetchall()
            critical_findings = page_findings(con, [r[cols_list.index('id')] for r in issue_rows], missing_columns, metadata_checks, positions)
            issue_items = []
            for r in issue_rows:
                row_dict = {}
                for idx, col_name in enumerate(cols_list):
                    val = r[idx]
                    row_dict[col_name] = val if isinstance(val, (list, dict)) else (str(val) if val is not None else None)
                row_dict["quality_issues"] = (row_dict.get("quality_issues") or []) + critical_findings.get(r[cols_list.index('id')], [])
                issue_items.append(row_dict)

            result = {
                "total_system_rows": total_system_rows,
                "filtered_total": filtered_total,
                "page": page,
                "per_page": per_page,
                "items": items,
                "stats": stats,
                "issue_items": issue_items,
                "db_columns": cols_list,
                "filter_columns": filtered_variable_columns(params.get('filters'), existing_cols),
                "matched_columns": (
                    params.get('matched_columns_cache')
                    if isinstance(params.get('matched_columns_cache'), list)
                    else matching_search_columns(
                        con, table_ref, where_sql, cols_list, clean_str(params.get('search'))
                    )
                ) if clean_str(params.get('search')) and filtered_total else [],
                "nlq_info": nlq_info,
                "aggregate_insight": nlq_info.get("aggregate_insight", None)
            }
            missing, findings = ([], []) if defer_summary else quality_summaries(con, table_ref, missing_columns, metadata_checks, where_sql, positions)
            result["summary_deferred"] = bool(defer_summary)
            result["summary_cacheable"] = bool(summary_cacheable)
            result["missing_values"] = missing
            result["metadata_qc"] = {
                "coverage": coverage, "error": metadata_error,
                "findings": findings,
            }

            print(f"[DUCKDB_PAGE_RESULT] {json.dumps(result)}", flush=True)
        except Exception as e:
            print(f"[DUCKDB_ERROR] Page data failed: {e}", flush=True)

    elif mode == 'distinct_values':
        target_cols = params.get('columns', [])
        result = {}
        source = table_ref
        if params.get('sample_values'):
            names = list(dict.fromkeys(resolve_target_column(str(c).strip().lower(), existing_cols) for c in target_cols))
            names = [c for c in names if c and c.lower() not in
                     ('id', 'quality_issues', 'quality_status', 'nik', 'nomor_induk_kependudukan', 'kk', 'nomor_kartu_keluarga', 'no_nik', 'no_kk')]
            if names:
                projection = ', '.join('"' + c.replace('"', '""') + '"' for c in names)
                con.execute(f'CREATE TEMP TABLE suggestion_sample AS SELECT {projection} FROM individus LIMIT 5000')
                source = 'suggestion_sample'
        for col in target_cols:
            col_clean = str(col).strip().lower()
            target_name = resolve_target_column(col_clean, existing_cols)
            if target_name and col_clean not in ('id', 'created_at', 'updated_at', 'extra_attributes', 'quality_issues', 'nik', 'nomor_induk_kependudukan', 'kk', 'nomor_kartu_keluarga', 'no_nik', 'no_kk'):
                try:
                    rows = con.execute(f'SELECT DISTINCT "{target_name}" FROM {source} WHERE "{target_name}" IS NOT NULL AND TRIM(CAST("{target_name}" AS VARCHAR)) != \'\' ORDER BY "{target_name}" ASC LIMIT 100;').fetchall()
                    vals = [str(r[0]).strip() for r in rows if r[0] is not None and str(r[0]).strip() != '']
                    if vals:
                        result[col] = vals
                except Exception:
                    pass

        print(f"[DUCKDB_DISTINCT_RESULT] {json.dumps({'distinct_map': result})}", flush=True)

    elif mode == 'column_samples':
        target_cols = params.get('columns', [])[:50]
        sample_limit = max(1, min(int(params.get('sample_limit', 6)), 12))
        result = {}
        names = list(dict.fromkeys(resolve_target_column(str(c).strip().lower(), existing_cols) for c in target_cols))
        names = [c for c in names if c]
        if names:
            projection = ', '.join('"' + c.replace('"', '""') + '"' for c in names)
            con.execute(f'CREATE TEMP TABLE column_sample AS SELECT {projection} FROM individus LIMIT 5000')
        for col in target_cols:
            col_clean = str(col).strip().lower()
            target_name = resolve_target_column(col_clean, existing_cols)
            if not target_name:
                continue
            try:
                rows = con.execute(f'''SELECT DISTINCT CAST("{target_name}" AS VARCHAR)
                    FROM (SELECT "{target_name}" FROM column_sample
                          WHERE "{target_name}" IS NOT NULL
                            AND TRIM(CAST("{target_name}" AS VARCHAR)) != ''
                          LIMIT 5000)
                    LIMIT {sample_limit}''').fetchall()
                result[col_clean] = [str(row[0]).strip() for row in rows if row[0] is not None]
            except Exception:
                result[col_clean] = []
        print(f"[DUCKDB_COLUMN_SAMPLES] {json.dumps({'sample_map': result})}", flush=True)

    elif mode == 'kpi_metrics':
        kpi_var = params.get('kpi_var', 'gaji_bulanan').lower()
        col_name = existing_cols.get(kpi_var, existing_cols.get('gaji_bulanan', existing_cols.get('gaji', None)))

        if not col_name:
            # Fallback scan for any numeric-like column
            for candidate in ['penghasilan', 'pendapatan', 'gaji_pokok', 'upah', 'salary', 'income', 'usia', 'umur', 'desil_nasional', 'desil']:
                if candidate in existing_cols:
                    col_name = existing_cols[candidate]
                    break

        if not col_name:
            # Fallback to first non-id column
            for k, v in existing_cols.items():
                if k not in ['id', 'quality_status', 'quality_issues', 'nik', 'no_kk', 'kk', 'nama_lengkap']:
                    col_name = v
                    break

        if not col_name:
            res = {'max': 0.0, 'min': 0.0, 'avg': 0.0, 'sum': 0.0, 'count': 0, 'top5': [], 'bot5': []}
            print(f"[DUCKDB_KPI_RESULT] {json.dumps(res)}", flush=True)
            con.close()
            return

        try:
            if 'gaji' in existing_cols and col_name in ('gaji', 'gaji_bulanan', 'pendapatan', 'penghasilan', 'salary', 'income'):
                num_expr = '"gaji"'
            elif 'umur' in existing_cols and col_name in ('umur', 'usia', 'age'):
                num_expr = '"umur"'
            elif 'desil' in existing_cols and col_name in ('desil', 'desil_nasional'):
                num_expr = '"desil"'
            else:
                num_expr = f'TRY_CAST(REGEXP_REPLACE(CAST("{col_name}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS DOUBLE)'
            
            where_not_null = f"{where_sql} AND {num_expr} IS NOT NULL" if where_sql else f" WHERE {num_expr} IS NOT NULL"
            where_gt_zero = f"{where_sql} AND {num_expr} > 0" if where_sql else f" WHERE {num_expr} > 0"

            row = con.execute(f"""
                SELECT 
                    MAX({num_expr}) AS k_max,
                    MIN({num_expr}) AS k_min,
                    AVG({num_expr}) AS k_avg,
                    SUM({num_expr}) AS k_sum,
                    COUNT(CASE WHEN {num_expr} > 0 THEN 1 END) AS k_count
                FROM {table_ref}{where_not_null};
            """).fetchone()

            nik_col = existing_cols.get('nomor_induk_kependudukan', existing_cols.get('nik', 'nik'))
            kk_col = existing_cols.get('nomor_kartu_keluarga', existing_cols.get('no_kk', existing_cols.get('kk', 'kk')))
            nama_col = existing_cols.get('nama', existing_cols.get('nama_lengkap', 'nama'))

            # 1. Distinct Top 5 Values (Peringkat 1 s/d 5 berjenjang dengan angka tertinggi di kelompok terfilter)
            top_rows = con.execute(f'SELECT id, "{nik_col}", "{kk_col}", "{nama_col}", {num_expr} FROM {table_ref}{where_not_null} ORDER BY {num_expr} DESC NULLS LAST, id ASC LIMIT 5;').fetchall()

            # 2. Distinct Bottom 5 Values (Peringkat 1 s/d 5 berjenjang dengan angka terendah > 0 di kelompok terfilter)
            bot_rows = con.execute(f'SELECT id, "{nik_col}", "{kk_col}", "{nama_col}", {num_expr} FROM {table_ref}{where_gt_zero} ORDER BY {num_expr} ASC NULLS LAST, id ASC LIMIT 5;').fetchall()

            # 3. Macro Demographics Summary
            demographics = {}
            try:
                jk_col = existing_cols.get('jenis_kelamin', existing_cols.get('jk', existing_cols.get('gender', None)))
                if jk_col:
                    demographics['gender'] = [{'name': str(r[0]), 'count': int(r[1])} for r in con.execute(f'SELECT COALESCE(CAST("{jk_col}" AS VARCHAR), \'Lainnya\'), COUNT(*) FROM {table_ref}{where_sql} GROUP BY 1 ORDER BY 2 DESC;').fetchall()]

                desil_col = existing_cols.get('desil_nasional', existing_cols.get('desil', None))
                if desil_col:
                    demographics['desil'] = [{'name': 'Desil ' + str(r[0]), 'count': int(r[1])} for r in con.execute(f'SELECT COALESCE(CAST("{desil_col}" AS VARCHAR), \'-\') AS d_name, COUNT(*) AS d_cnt FROM {table_ref}{where_sql} GROUP BY d_name ORDER BY TRY_CAST(REGEXP_REPLACE(d_name, \'[^0-9]\', \'\', \'g\') AS INTEGER) ASC;').fetchall()]

                usia_col = existing_cols.get('usia', existing_cols.get('umur', None))
                if usia_col:
                    u_expr = f'TRY_CAST(REGEXP_REPLACE(CAST("{usia_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS DOUBLE)'
                    u_row = con.execute(f'''
                        SELECT 
                            ROUND(AVG({u_expr}), 1),
                            COUNT(CASE WHEN {u_expr} < 6 THEN 1 END),
                            COUNT(CASE WHEN {u_expr} BETWEEN 6 AND 17 THEN 1 END),
                            COUNT(CASE WHEN {u_expr} BETWEEN 18 AND 59 THEN 1 END),
                            COUNT(CASE WHEN {u_expr} >= 60 THEN 1 END)
                        FROM {table_ref}{where_sql}
                        WHERE {u_expr} IS NOT NULL;
                    ''').fetchone()
                    if u_row:
                        demographics['age'] = {
                            'avg_age': float(u_row[0]) if u_row[0] is not None else 0.0,
                            'balita': int(u_row[1] or 0),
                            'anak': int(u_row[2] or 0),
                            'produktif': int(u_row[3] or 0),
                            'lansia': int(u_row[4] or 0)
                        }

                kerja_col = existing_cols.get('status_bekerja', existing_cols.get('pekerjaan', None))
                if kerja_col:
                    demographics['employment'] = [{'name': str(r[0]), 'count': int(r[1])} for r in con.execute(f'SELECT COALESCE(CAST("{kerja_col}" AS VARCHAR), \'Lainnya\'), COUNT(*) FROM {table_ref}{where_sql} GROUP BY 1 ORDER BY 2 DESC LIMIT 6;').fetchall()]

                kawin_col = existing_cols.get('status_kawin', existing_cols.get('status_pernikahan', None))
                if kawin_col:
                    demographics['marital'] = [{'name': str(r[0]), 'count': int(r[1])} for r in con.execute(f'SELECT COALESCE(CAST("{kawin_col}" AS VARCHAR), \'Lainnya\'), COUNT(*) FROM {table_ref}{where_sql} GROUP BY 1 ORDER BY 2 DESC LIMIT 6;').fetchall()]
            except Exception as e_demo:
                demographics['error'] = str(e_demo)

            res = {
                'max': float(row[0]) if row and row[0] is not None else 0.0,
                'min': float(row[1]) if row and row[1] is not None else 0.0,
                'avg': round(float(row[2]), 2) if row and row[2] is not None else 0.0,
                'sum': float(row[3]) if row and row[3] is not None else 0.0,
                'count': int(row[4]) if row and row[4] is not None else 0,
                'top5': [{'id': r[0], 'nik': r[1], 'kk': r[2], 'nama': r[3], 'val': r[4]} for r in top_rows],
                'bot5': [{'id': r[0], 'nik': r[1], 'kk': r[2], 'nama': r[3], 'val': r[4]} for r in bot_rows],
                'demographics': demographics
            }
            print(f"[DUCKDB_KPI_RESULT] {json.dumps(res)}", flush=True)
        except Exception as e:
            print(f"[DUCKDB_ERROR] KPI Query failed: {e}", flush=True)

    elif mode == 'preview':
        record_id = int(params.get('id', 0))
        try:
            cols_list = list(existing_cols.values())
            select_cols = ", ".join([f'"{c}"' for c in cols_list])
            r = con.execute(f"SELECT {select_cols} FROM {table_ref} WHERE id = {record_id};").fetchone()
            if r:
                row_dict = {}
                for idx, col_name in enumerate(cols_list):
                    val = r[idx]
                    row_dict[col_name] = val if isinstance(val, (list, dict)) else (str(val) if val is not None else None)
                findings = page_findings(con, [record_id], missing_columns, metadata_checks, positions)
                row_dict["quality_issues"] = (row_dict.get("quality_issues") or []) + findings.get(record_id, [])
                print(f"[DUCKDB_PREVIEW_RESULT] {json.dumps({'item': row_dict})}", flush=True)
            else:
                print(f"[DUCKDB_PREVIEW_RESULT] {json.dumps({'item': None})}", flush=True)
        except Exception as e:
            print(f"[DUCKDB_ERROR] Preview Query failed: {e}", flush=True)

    elif mode == 'salary_breakdown':
        group_key = params.get('group_col', '').lower().strip()
        group_col = existing_cols.get(group_key)
        if not group_col:
            for cand in ['jenis_kelamin', 'status_bekerja', 'desil_nasional', 'status_kawin', 'pendidikan', 'kecamatan']:
                if cand in existing_cols:
                    group_col = existing_cols[cand]
                    group_key = cand
                    break
        if not group_col and existing_cols:
            group_col = list(existing_cols.values())[0]
            group_key = list(existing_cols.keys())[0]

        salary_key = params.get('salary_var', 'gaji_bulanan').lower().strip()
        salary_col = existing_cols.get(salary_key, existing_cols.get('gaji_bulanan', existing_cols.get('gaji', None)))
        if not salary_col:
            for cand in ['penghasilan', 'pendapatan', 'gaji_pokok', 'upah', 'salary', 'income']:
                if cand in existing_cols:
                    salary_col = existing_cols[cand]
                    break

        if not group_col or not salary_col:
            res = {'group_col': group_key, 'group_label': group_key, 'salary_col': salary_key, 'items': [], 'summary': {}}
            print(f"[DUCKDB_BREAKDOWN_RESULT] {json.dumps(res)}", flush=True)
            con.close()
            return

        try:
            if 'gaji' in existing_cols and salary_col in ('gaji', 'gaji_bulanan', 'pendapatan', 'penghasilan', 'salary', 'income'):
                num_expr = '"gaji"'
            else:
                num_expr = f'TRY_CAST(REGEXP_REPLACE(CAST("{salary_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS DOUBLE)'
            where_cond = f"{where_sql} AND {num_expr} IS NOT NULL" if where_sql else f" WHERE {num_expr} IS NOT NULL"

            sort_by = params.get('sort_by', 'avg_desc')
            if sort_by == 'avg_asc':
                order_clause = "avg_salary ASC"
            elif sort_by == 'count_desc':
                order_clause = "subject_count DESC"
            elif sort_by == 'count_asc':
                order_clause = "subject_count ASC"
            elif sort_by == 'sum_desc':
                order_clause = "total_salary DESC"
            elif sort_by == 'sum_asc':
                order_clause = "total_salary ASC"
            elif sort_by == 'category_asc':
                order_clause = "category ASC"
            else:
                order_clause = "avg_salary DESC"

            limit = int(params.get('limit', 100))

            query = f"""
                SELECT 
                    COALESCE(NULLIF(TRIM(CAST("{group_col}" AS VARCHAR)), ''), 'Tidak Terisi') AS category,
                    COUNT(*) AS subject_count,
                    ROUND(AVG({num_expr}), 2) AS avg_salary,
                    MIN({num_expr}) AS min_salary,
                    MAX({num_expr}) AS max_salary,
                    SUM({num_expr}) AS total_salary,
                    ROUND(MEDIAN({num_expr}), 2) AS median_salary
                FROM {table_ref}
                {where_cond}
                GROUP BY 1
                ORDER BY {order_clause}
                LIMIT {limit};
            """
            rows = con.execute(query).fetchall()

            tot_query = f"""
                SELECT 
                    COUNT(*) AS total_count,
                    ROUND(AVG({num_expr}), 2) AS total_avg,
                    MIN({num_expr}) AS total_min,
                    MAX({num_expr}) AS total_max,
                    SUM({num_expr}) AS grand_sum,
                    COUNT(DISTINCT COALESCE(NULLIF(TRIM(CAST("{group_col}" AS VARCHAR)), ''), 'Tidak Terisi')) AS distinct_categories
                FROM {table_ref}
                {where_cond};
            """
            tot_row = con.execute(tot_query).fetchone()

            grand_count = int(tot_row[0] or 0) if tot_row else 0
            grand_sum = float(tot_row[4] or 0) if tot_row else 0.0

            items = []
            max_avg_in_items = max([float(r[2] or 0) for r in rows], default=1.0)
            if max_avg_in_items <= 0:
                max_avg_in_items = 1.0

            for r in rows:
                cnt = int(r[1] or 0)
                avg_val = float(r[2] or 0)
                min_val = float(r[3] or 0)
                max_val = float(r[4] or 0)
                sum_val = float(r[5] or 0)
                med_val = float(r[6] or 0)

                pct_count = round((cnt / grand_count) * 100, 2) if grand_count > 0 else 0.0
                pct_sum = round((sum_val / grand_sum) * 100, 2) if grand_sum > 0 else 0.0
                bar_pct = round((avg_val / max_avg_in_items) * 100, 1)

                items.append({
                    'category': str(r[0]),
                    'count': cnt,
                    'pct_count': pct_count,
                    'avg': avg_val,
                    'min': min_val,
                    'max': max_val,
                    'sum': sum_val,
                    'pct_sum': pct_sum,
                    'median': med_val,
                    'bar_pct': bar_pct
                })

            summary = {
                'total_count': grand_count,
                'total_avg': float(tot_row[1] or 0) if tot_row else 0.0,
                'total_min': float(tot_row[2] or 0) if tot_row else 0.0,
                'total_max': float(tot_row[3] or 0) if tot_row else 0.0,
                'grand_sum': grand_sum,
                'category_count': int(tot_row[5] or 0) if tot_row else len(items)
            }

            res = {
                'group_col': group_key,
                'group_label': group_col,
                'salary_col': salary_col,
                'items': items,
                'summary': summary
            }
            print(f"[DUCKDB_BREAKDOWN_RESULT] {json.dumps(res)}", flush=True)
        except Exception as e:
            print(f"[DUCKDB_ERROR] Breakdown Query failed: {e}", flush=True)

    elif mode == 'export_search_csv':
        export_progress(params, 8, 'Memeriksa pencarian dan kolom...')
        if clean_str(params.get('search')) and not params.get('enable_fuzzy_search'):
            exact_total = con.execute(f"SELECT COUNT(*) FROM {table_ref}{where_sql};").fetchone()[0]
            if exact_total == 0:
                fuzzy_params = dict(params)
                fuzzy_params['enable_fuzzy_search'] = True
                fuzzy_where, fuzzy_cols, fuzzy_nlq = build_where_clause(
                    con, table_ref, fuzzy_params, metadata_checks
                )
                if con.execute(f"SELECT COUNT(*) FROM {table_ref}{fuzzy_where};").fetchone()[0]:
                    where_sql, existing_cols, nlq_info = fuzzy_where, fuzzy_cols, fuzzy_nlq
        export_file = params.get('export_path')
        if not export_file:
            export_file = os.path.join(os.path.dirname(db_path), 'search_export.csv')
        
        limit_rows = int(params.get('limit', 100000))
        limit_sql = f' LIMIT {limit_rows}' if limit_rows > 0 else ''
        cols_list = list(existing_cols.values())
        if params.get('columns_mode') == 'filters':
            cols_list = filtered_variable_columns(params.get('filters'), existing_cols) or cols_list
        if params.get('columns_mode') == 'search':
            cols_list = matching_search_columns(con, table_ref, where_sql, cols_list, clean_str(params.get('search')))
            if not cols_list:
                print('[DUCKDB_ERROR] No matching data columns', flush=True)
                con.close()
                return
        if params.get('columns_mode') == 'visible':
            requested = params.get('selected_columns', [])
            if not isinstance(requested, list) or not requested:
                print('[DUCKDB_ERROR] No visible columns selected', flush=True)
                con.close()
                return
            cols_list = list(dict.fromkeys(existing_cols[str(c).lower()] for c in requested if str(c).lower() in existing_cols))
            if not cols_list:
                print('[DUCKDB_ERROR] Selected columns not found', flush=True)
                con.close()
                return
        label_path = params.get('label_path')
        labels = {}
        if label_path:
            with open(label_path, encoding='utf-8') as label_file:
                labels = json.load(label_file)
        qc_report_path = params.get('qc_report_path')
        if params.get('qc_output', 'data') == 'qc_txt':
            export_progress(params, 15, 'Menulis laporan QC...')
            if not write_qc_report(con, table_ref, where_sql, existing_cols, qc_report_path, labels,
                                   lambda n: export_progress(params, 15, 'Menulis laporan QC...', n)):
                print('[DUCKDB_ERROR] QC report could not be generated', flush=True)
                con.close()
                return
            qc_columns = {existing_cols.get('quality_status'), existing_cols.get('quality_issues')}
            cols_list = [column for column in cols_list if column not in qc_columns]
            if not cols_list and existing_cols.get('id'):
                cols_list = [existing_cols['id']]
            if not cols_list:
                print('[DUCKDB_ERROR] No data columns selected', flush=True)
                con.close()
                return
        else:
            for qc_name in ('quality_status', 'quality_issues'):
                qc_column = existing_cols.get(qc_name)
                if qc_column and qc_column not in cols_list:
                    cols_list.append(qc_column)
        if label_path:
            projections = []
            for column in cols_list:
                quoted_column = column.replace('"', '""')
                label = export_column_label(column, labels).replace('"', '""')
                projections.append(f'"{quoted_column}" AS "{label}"')
            select_cols = ", ".join(projections)
        else:
            select_cols = ", ".join([f'"{c}"' for c in cols_list])
        
        order_param = str(params.get('order_by', params.get('sort_by', ''))).lower().strip()
        if nlq_info and nlq_info.get('order_by'):
            order_param = nlq_info['order_by']

        salary_col = existing_cols.get('gaji_bulanan', existing_cols.get('gaji', None))
        usia_col = existing_cols.get('usia', existing_cols.get('umur', None))
        nama_col = existing_cols.get('nama', existing_cols.get('nama_lengkap', None))
        nik_col = existing_cols.get('nomor_induk_kependudukan', existing_cols.get('nik', 'nik'))
        kk_col = existing_cols.get('nomor_kartu_keluarga', existing_cols.get('no_kk', existing_cols.get('kk', None)))
        kec_col = existing_cols.get('kecamatan', existing_cols.get('kabupaten_kota', None))
        
        if 'gaji' in existing_cols:
            num_salary = '"gaji"'
        elif salary_col:
            num_salary = f'TRY_CAST(REGEXP_REPLACE(CAST("{salary_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS DOUBLE)'
        else:
            num_salary = 'id'

        if 'umur' in existing_cols:
            num_usia = '"umur"'
        elif usia_col:
            num_usia = f'TRY_CAST(REGEXP_REPLACE(CAST("{usia_col}" AS VARCHAR), \'[^0-9.]\', \'\', \'g\') AS INTEGER)'
        else:
            num_usia = 'id'

        tgl_col = existing_cols.get('tanggal_lahir', existing_cols.get('tgl_lahir', None))
        desil_col = existing_cols.get('desil_nasional', existing_cols.get('desil', None))
        num_desil = f'TRY_CAST("{desil_col}" AS INTEGER)' if desil_col else 'id'

        if order_param in ('kk_asc', 'kk', 'per_kk', 'no_kk', 'nomor_kk', 'kk_sama') and kk_col:
            order_clause = f'CAST("{kk_col}" AS VARCHAR) ASC, id ASC'
        elif order_param in ('kk_desc', 'no_kk_desc') and kk_col:
            order_clause = f'CAST("{kk_col}" AS VARCHAR) DESC, id DESC'
        elif order_param in ('wilayah_asc', 'kecamatan_asc', 'wilayah', 'kecamatan') and kec_col:
            order_clause = f'"{kec_col}" ASC, id ASC'
        elif order_param in ('gaji_desc', 'salary_desc', 'max_gaji', 'avg_desc', 'tertinggi'):
            order_clause = f"{num_salary} DESC NULLS LAST, id DESC"
        elif order_param in ('gaji_asc', 'salary_asc', 'min_gaji', 'avg_asc', 'terendah'):
            order_clause = f"{num_salary} ASC NULLS LAST, id ASC"
        elif order_param in ('usia_desc', 'umur_desc'):
            order_clause = f"{num_usia} DESC NULLS LAST, id DESC"
        elif order_param in ('usia_asc', 'umur_asc'):
            order_clause = f"{num_usia} ASC NULLS LAST, id ASC"
        elif order_param in ('nama_asc', 'name_asc') and nama_col:
            order_clause = f'LOWER(CAST("{nama_col}" AS VARCHAR)) ASC, id ASC'
        elif order_param in ('nama_desc', 'name_desc') and nama_col:
            order_clause = f'LOWER(CAST("{nama_col}" AS VARCHAR)) DESC, id DESC'
        elif order_param in ('nik_asc', 'nik_up'):
            order_clause = f'CAST("{nik_col}" AS VARCHAR) ASC, id ASC'
        elif order_param in ('nik_desc', 'nik_down'):
            order_clause = f'CAST("{nik_col}" AS VARCHAR) DESC, id DESC'
        elif order_param in ('tgl_asc', 'tgl_lahir_asc', 'lahir_asc') and tgl_col:
            order_clause = f'"{tgl_col}" ASC NULLS LAST, id ASC'
        elif order_param in ('tgl_desc', 'tgl_lahir_desc', 'lahir_desc') and tgl_col:
            order_clause = f'"{tgl_col}" DESC NULLS LAST, id DESC'
        elif order_param in ('desil_asc', 'desil_up') and desil_col:
            order_clause = f"{num_desil} ASC NULLS LAST, id ASC"
        elif order_param in ('desil_desc', 'desil_down') and desil_col:
            order_clause = f"{num_desil} DESC NULLS LAST, id DESC"
        elif order_param == 'id_asc':
            order_clause = "id ASC"
        else:
            order_clause = "id DESC"

        try:
            is_xlsx = export_file.lower().endswith(('.xlsx', '.xls'))
            temp_csv = (export_file + '.tmp.csv') if is_xlsx else export_file
            temp_csv_clean = temp_csv.replace('\\', '/')
            export_progress(params, 30, 'DuckDB menulis data hasil filter...')
            exported_count = con.execute(f"COPY (SELECT {select_cols} FROM {table_ref}{where_sql} ORDER BY {order_clause}{limit_sql}) TO '{temp_csv_clean}' (HEADER, DELIMITER ',');").fetchone()[0]

            qc_issue_column = existing_cols.get('quality_issues')
            if params.get('qc_output', 'data') != 'qc_txt' and qc_issue_column and qc_issue_column in cols_list:
                issue_header = export_column_label(qc_issue_column, labels)
                export_progress(params, 55, 'Menerjemahkan temuan QC...')
                translate_export_quality_column(temp_csv, issue_header, labels,
                    lambda n: export_progress(params, 55, 'Menerjemahkan temuan QC...', n))
            
            if is_xlsx:
                export_progress(params, 60, 'Menulis berkas Excel...')
                write_formatted_excel(temp_csv, export_file, lambda n: export_progress(
                    params, 60 + int(30 * min(n / max(1, exported_count), 1)), 'Menulis berkas Excel...', n))
                try:
                    os.remove(temp_csv)
                except Exception:
                    pass

            export_progress(params, 91, 'Berkas data selesai ditulis.', exported_count)
            print(f"[DUCKDB_EXPORT_RESULT] {json.dumps({'export_path': export_file, 'rows': exported_count})}", flush=True)
        except Exception as e:
            print(f"[DUCKDB_ERROR] Export search CSV failed: {e}", flush=True)

    con.close()

if __name__ == '__main__':
    run_duckdb_query()
