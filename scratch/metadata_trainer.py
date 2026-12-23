#!/usr/bin/env python3
# -*- coding: utf-8 -*-
"""
PADU v2.0 Enterprise - Universal Variable Metadata & Training Engine
File: scratch/metadata_trainer.py

Sistem otomatis untuk pelatihan metadata kamus variabel dan pencegahan variabel baru
yang tidak terbaca pada pembaruan dataset atau revisi BAST DTSEN/BPS.

Kemampuan Utama:
1. Universal Codebook Trainer: Membaca file kamus/BAST Excel (.xlsx, .xls), CSV, JSON
   dengan deteksi sheet cerdas dan identifikasi kolom semantik adaptif.
2. Dynamic Variable Profiler & Auto-Learner: Memindai dataset mentah (DuckDB, CSV, Excel, DBF)
   dan secara otomatis mempelajari variabel baru (tipe data, sebaran nilai kategorikal,
   label ramah manusia, sinonim pencarian, dan aturan validasi mutu).
3. Universal Variable Knowledge Vault: Menyimpan seluruh variabel ke variable_registry.json
   serta mengekspor active_rules.json, semantic_synonyms.json, dan learned_variables_log.json.
"""

import sys
import os
import json
import re
import time
import argparse
from datetime import datetime

# Path default relatif terhadap root proyek
BASE_DIR = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
STORAGE_DIR = os.path.join(BASE_DIR, 'storage', 'app', 'bast_metadata')
REGISTRY_FILE = os.path.join(STORAGE_DIR, 'variable_registry.json')
ACTIVE_RULES_FILE = os.path.join(STORAGE_DIR, 'active_rules.json')
SYNONYMS_FILE = os.path.join(STORAGE_DIR, 'semantic_synonyms.json')
LOG_FILE = os.path.join(STORAGE_DIR, 'learned_variables_log.json')
PODES_DICT_FILE = os.path.join(STORAGE_DIR, 'podes_2021_dictionary.json')
DEFAULT_EXCEL = os.path.join(STORAGE_DIR, 'Versi_3_2026_Lampiran_BAST_Metadata_DTSEN.xlsx')

# Kamus singkatan umum administrasi BPS, DTSEN, & Kemensos untuk sintesis label manusiawi
ABBREVIATION_EXPANSIONS = {
    'jml': 'Jumlah',
    'st': 'Status',
    'stat': 'Status',
    'kd': 'Kode',
    'nm': 'Nama',
    'thn': 'Tahun',
    'umr': 'Umur',
    'pddk': 'Pendidikan',
    'pnddk': 'Pendidikan',
    'ijz': 'Ijazah',
    'pend': 'Pendapatan',
    'gj': 'Gaji',
    'sal': 'Gaji',
    'pekrj': 'Pekerjaan',
    'pkrj': 'Pekerja',
    'ds': 'Desa',
    'kel': 'Kelurahan',
    'kec': 'Kecamatan',
    'kab': 'Kabupaten',
    'kot': 'Kota',
    'prov': 'Provinsi',
    'art': 'Anggota Rumah Tangga',
    'krt': 'Kepala Rumah Tangga',
    'shdk': 'Status Hubungan Keluarga',
    'blt': 'Bantuan Langsung Tunai (BLT)',
    'pkh': 'Program Keluarga Harapan (PKH)',
    'bpnt': 'Bantuan Pangan Non-Tunai (BPNT)',
    'bansos': 'Bantuan Sosial',
    'bnt': 'Bantuan',
    'disab': 'Disabilitas',
    'ast': 'Aset',
    'tki': 'Tenaga Kerja Indonesia (TKI)',
    'tkw': 'Tenaga Kerja Wanita (TKW)',
    'lk': 'Laki-laki',
    'l': 'Laki-laki',
    'pr': 'Perempuan',
    'p': 'Perempuan',
    'umkm': 'Usaha Mikro Kecil Menengah (UMKM)',
    'pln': 'Pelanggan Listrik PLN',
    'bb': 'Berat Badan',
    'tb': 'Tinggi Badan',
    'rt': 'Rukun Tetangga (RT)',
    'rw': 'Rukun Warga (RW)',
    'desil': 'Desil Kesejahteraan',
    'nas': 'Nasional',
    'pbi': 'Penerima Bantuan Iuran (PBI)',
    'jk': 'Jenis Kelamin',
    'int': 'Internet',
    'hp': 'Handphone/Ponsel',
}

# Tag semantik domain umum untuk semantic NLQ
SEMANTIC_DOMAIN_TAGS = {
    'tki': ['tki', 'tenaga kerja', 'migran', 'pekerja luar negeri', 'tkw'],
    'disabilitas': ['disabilitas', 'difabel', 'cacat', 'kebutuhan khusus'],
    'gaji': ['gaji', 'pendapatan', 'penghasilan', 'upah', 'salary', 'income'],
    'bantuan': ['bansos', 'bantuan', 'pkh', 'blt', 'sembako', 'bpnt'],
    'pendidikan': ['sekolah', 'pendidikan', 'ijazah', 'lulusan', 'kuliah', 'sarjana', 'sma', 'smp', 'sd'],
    'kesehatan': ['kesehatan', 'stunting', 'gizi', 'penyakit', 'kronis', 'pbi', 'bpjs'],
    'pekerjaan': ['pekerjaan', 'profesi', 'usaha', 'omzet', 'bekerja', 'buruh', 'tani'],
    'aset': ['aset', 'rumah', 'mobil', 'motor', 'ternak', 'lahan', 'tabung', 'kulkas'],
    'usia': ['usia', 'umur', 'balita', 'anak', 'remaja', 'lansia'],
    'kelamin': ['jenis kelamin', 'gender', 'pria', 'wanita', 'laki-laki', 'perempuan'],
}


def ensure_storage():
    """Memastikan folder penyimpanan metadata tersedia."""
    if not os.path.exists(STORAGE_DIR):
        os.makedirs(STORAGE_DIR, exist_ok=True)


def load_registry():
    """Memuat Master Variable Registry."""
    ensure_storage()
    if os.path.exists(REGISTRY_FILE):
        try:
            with open(REGISTRY_FILE, 'r', encoding='utf-8') as f:
                return json.load(f)
        except Exception:
            pass
    return {
        'registry_version': '2.0',
        'last_updated': datetime.now().strftime('%Y-%m-%d %H:%M:%S'),
        'total_variables': 0,
        'variables': {},
        'sources': {}
    }


def save_registry(registry):
    """Menyimpan Master Variable Registry dan menyinkronkan file turunannya."""
    ensure_storage()
    registry['last_updated'] = datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    registry['total_variables'] = len(registry.get('variables', {}))

    with open(REGISTRY_FILE, 'w', encoding='utf-8') as f:
        json.dump(registry, f, indent=2, ensure_ascii=False)

    # Sinkronisasi ke active_rules.json untuk kompatibilitas service Laravel
    sync_to_active_rules(registry)

    # Sinkronisasi ke semantic_synonyms.json untuk DuckDB NLQ & fast_import
    sync_to_semantic_synonyms(registry)


def sync_to_active_rules(registry):
    """Mengekspor variable_registry ke format active_rules.json yang kompatibel."""
    keluarga_vars = []
    anggota_vars = []
    other_vars = []

    for key, v in registry.get('variables', {}).items():
        cat = str(v.get('category', '')).lower()
        item = {
            'no': v.get('no', 0),
            'key': key,
            'label': v.get('label', key),
            'definition': v.get('definition', ''),
            'datatype': v.get('datatype', 'varchar(100)'),
            'keterangan': v.get('keterangan', ''),
            'is_new': v.get('is_new', False),
            'source': v.get('source', 'dataset_auto_learned'),
            'rules': v.get('rules', {
                'required': False,
                'datatype': v.get('datatype', 'varchar(100)'),
                'max_length': 100,
                'allowed_codes': v.get('allowed_codes', []),
                'error_type': 'Warning'
            })
        }
        if 'keluarga' in cat or 'rumah tangga' in cat:
            keluarga_vars.append(item)
        elif 'individu' in cat or 'anggota' in cat:
            anggota_vars.append(item)
        else:
            other_vars.append(item)

    # Urutkan berdasarkan no atau key
    keluarga_vars.sort(key=lambda x: (x['no'] if x['no'] > 0 else 9999, x['key']))
    anggota_vars.sort(key=lambda x: (x['no'] if x['no'] > 0 else 9999, x['key']))
    other_vars.sort(key=lambda x: (x['no'] if x['no'] > 0 else 9999, x['key']))

    active_rules_payload = {
        'metadata_info': {
            'version': registry.get('last_codebook_version', 'Versi 3.0+ Dynamic Trained'),
            'title': registry.get('last_codebook_title', 'Metadata DTSEN & Variabel Dinamis Terlatih'),
            'source': 'BPS-Bappenas & PADU Dynamic Trainer',
            'last_sync': datetime.now().strftime('%Y-%m-%d %H:%M:%S')
        },
        'datasets': {
            'keluarga': {'title': 'Set Data Keluarga', 'variables': keluarga_vars},
            'anggota_keluarga': {'title': 'Set Data Anggota Keluarga', 'variables': anggota_vars},
            'variabel_tambahan': {'title': 'Variabel Dinamis / Baru Terlatih', 'variables': other_vars}
        },
        'total_variables': len(registry.get('variables', {})),
        'total_keluarga_vars': len(keluarga_vars),
        'total_anggota_vars': len(anggota_vars),
        'total_extra_vars': len(other_vars),
        'parsed_at': datetime.now().strftime('%Y-%m-%d %H:%M:%S')
    }

    with open(ACTIVE_RULES_FILE, 'w', encoding='utf-8') as f:
        json.dump(active_rules_payload, f, indent=2, ensure_ascii=False)


def sync_to_semantic_synonyms(registry):
    """Mengekspor peta sinonim dinamis untuk modul pencarian DuckDB (fast_duckdb.py)."""
    syn_map = {}
    label_map = {}

    for key, v in registry.get('variables', {}).items():
        syns = set(v.get('synonyms', []))
        syns.add(key)
        lbl = v.get('label', '')
        if lbl:
            label_map[key] = lbl
            # Tambahkan frasa label ke sinonim
            clean_lbl = re.sub(r'[^a-zA-Z0-9\s]', ' ', lbl).lower()
            syns.add(clean_lbl.strip())
            for part in clean_lbl.split():
                if len(part) >= 3:
                    syns.add(part)

        for alias in v.get('raw_aliases', []):
            syns.add(str(alias).lower().strip())

        syn_map[key] = sorted(list(syns))

    payload = {
        'updated_at': datetime.now().strftime('%Y-%m-%d %H:%M:%S'),
        'total_mapped': len(syn_map),
        'labels': label_map,
        'synonyms': syn_map
    }

    with open(SYNONYMS_FILE, 'w', encoding='utf-8') as f:
        json.dump(payload, f, indent=2, ensure_ascii=False)


def synthesize_human_label(raw_key):
    """
    Mengubah nama kolom teknis/mentah menjadi label bahasa Indonesia yang rapi dan mudah dibaca.
    Contoh:
    'jml_tki_l' -> 'Jumlah TKI Laki-laki'
    'stat_bantuan_umkm' -> 'Status Bantuan UMKM'
    'r803d' -> 'R803D (Instrumen PODES)'
    """
    clean = str(raw_key).strip().lower()
    clean = re.sub(r'[^a-zA-Z0-9_]', '_', clean)
    clean = re.sub(r'_+', '_', clean).strip('_')

    # Jangan mengklaim kode teknis sebagai label semantik jika codebook belum memberi artinya.
    if re.match(r'^[a-z]{1,6}_?\d{2,}[a-z0-9_]*$', clean):
        return 'Variabel belum dipetakan'

    # Periksa apakah format kode instrumen PODES (misal r101, r803d)
    if re.match(r'^r[0-9]{3,4}[a-z]?$', clean):
        # Coba ambil label dari kamus PODES jika ada
        if os.path.exists(PODES_DICT_FILE):
            try:
                with open(PODES_DICT_FILE, 'r', encoding='utf-8') as pf:
                    pdict = json.load(pf)
                    p_lbl = pdict.get('flat_labels', {}).get(clean) or pdict.get('variables', {}).get(clean, {}).get('label')
                    if p_lbl:
                        return f"{p_lbl} ({clean.upper()})"
            except Exception:
                pass
        return f"Indikator {clean.upper()} (PODES BPS)"

    # Periksa prefix DTSEN b1_r101, b4_r409, dll.
    dtsen_m = re.match(r'^b([1-8])_r([0-9]{3,4}[a-z]?)_?(.*)$', clean)
    if dtsen_m:
        blok_no, r_no, rest = dtsen_m.groups()
        suffix_label = synthesize_human_label(rest) if rest else ''
        return f"Blok {blok_no} R{r_no.upper()}: {suffix_label}".strip(': ')

    tokens = clean.split('_')
    expanded_tokens = []
    for t in tokens:
        if not t:
            continue
        if t in ABBREVIATION_EXPANSIONS:
            expanded_tokens.append(ABBREVIATION_EXPANSIONS[t])
        elif t.isdigit():
            expanded_tokens.append(f"#{t}")
        elif len(t) <= 3 and t.isalpha():
            expanded_tokens.append(t.upper())
        else:
            expanded_tokens.append(t.capitalize())

    label = " ".join(expanded_tokens)
    return label or raw_key.capitalize()


def generate_semantic_synonyms(key, label):
    """Menghasilkan kata kunci pencarian alami untuk variabel tertentu."""
    syns = set()
    syns.add(key.lower().strip())

    # Ekstrak dari key
    for part in key.lower().split('_'):
        if len(part) >= 3:
            syns.add(part)
        if part in ABBREVIATION_EXPANSIONS:
            syns.add(ABBREVIATION_EXPANSIONS[part].lower())

    # Ekstrak dari label
    clean_lbl = re.sub(r'[^a-zA-Z0-9\s]', ' ', label).lower()
    for word in clean_lbl.split():
        if len(word) >= 3:
            syns.add(word)

    # Cocokkan domain tags
    for tag_key, keywords in SEMANTIC_DOMAIN_TAGS.items():
        if tag_key in key.lower() or any(k in clean_lbl for k in keywords):
            for kw in keywords:
                syns.add(kw)

    return sorted(list(syns))


def parse_allowed_codes_from_text(text):
    """
    Mengekstrak opsi nilai kategorikal dari teks keterangan.
    Mendukung format:
    1. Laki-laki
    2. Perempuan
    atau 1 = Ya, 2 = Tidak
    atau [1] Ada, [0] Tidak
    """
    if not text:
        return []
    codes = []
    # Pola: '1. Label' atau '01. Label'
    m1 = re.findall(r'(?:^|\n|;)\s*(\d+)\s*[\.\:\-\=]\s*([^\n\r;]+)', str(text))
    for c, l in m1:
        clean_l = l.strip().rstrip('.,;')
        if clean_l:
            codes.append({'code': c.strip(), 'label': clean_l})

    if not codes:
        # Pola: '[1] Label' atau '(1) Label'
        m2 = re.findall(r'[\(\[]\s*(\d+)\s*[\)\]]\s*([^\n\r;,]+)', str(text))
        for c, l in m2:
            clean_l = l.strip().rstrip('.,;')
            if clean_l:
                codes.append({'code': c.strip(), 'label': clean_l})

    return codes


def train_from_codebook(filepath, version_note=None):
    """
    Melatih dan mengekstrak aturan kamus dari berkas codebook Excel (.xlsx, .xls), CSV, atau JSON.
    Menerapkan pencarian sheet & kolom adaptif/fuzzy sehingga tahan terhadap perubahan format kementerian.
    """
    if not os.path.exists(filepath):
        raise FileNotFoundError(f"Berkas codebook tidak ditemukan: {filepath}")

    ext = os.path.splitext(filepath)[1].lower()
    registry = load_registry()
    newly_learned = []
    updated_count = 0

    codebook_title = version_note or f"Codebook {os.path.basename(filepath)}"
    codebook_version = version_note or "Versi Revisi Terbaru"

    if ext in ('.xlsx', '.xls'):
        import openpyxl
        wb = openpyxl.load_workbook(filepath, data_only=True)
        sheet_names = wb.sheetnames

        # Cek rekap sheet jika ada
        for sname in sheet_names:
            if 'rekap' in sname.lower():
                r_ws = wb[sname]
                t_val = r_ws.cell(1, 5).value or r_ws.cell(1, 1).value or r_ws.cell(2, 2).value
                if t_val and not version_note:
                    codebook_title = str(t_val).strip()
                    v_match = re.search(r'Versi\s*([\d\.\/\w]+)', codebook_title, re.IGNORECASE)
                    if v_match:
                        codebook_version = v_match.group(1)

        # Proses setiap sheet yang mengandung variabel
        for sname in sheet_names:
            # Lewati sheet rekap, cover, atau ringkasan karena hanya memuat metadata judul
            if any(w in sname.lower() for w in ['rekap', 'cover', 'ringkasan', 'summary']):
                continue

            ws = wb[sname]
            rows = list(ws.iter_rows(values_only=True))
            if len(rows) < 3:
                continue

            # Cari baris header (biasanya baris 1 s.d. 5)
            header_idx = -1
            col_map = {}
            for r_i in range(min(6, len(rows))):
                r_vals = [str(cell or '').strip().lower() for cell in rows[r_i]]
                # Cek apakah baris ini memuat header indikasi
                has_var = any('variabel' in v or 'field' in v or 'kolom' in v or 'nama' in v for v in r_vals)
                has_type = any('tipe' in v or 'type' in v or 'format' in v or 'definisi' in v for v in r_vals)
                if has_var and (has_type or len(r_vals) >= 4):
                    header_idx = r_i
                    for c_i, c_val in enumerate(r_vals):
                        if any(w in c_val for w in ['nama variabel', 'field', 'nama kolom', 'kode', 'col_name', 'key']):
                            if 'key' not in col_map:
                                col_map['key'] = c_i
                        elif any(w in c_val for w in ['label', 'nama indikator', 'nama']) and 'label' not in col_map:
                            col_map['label'] = c_i
                        elif any(w in c_val for w in ['definisi', 'deskripsi', 'konsep', 'penjelasan']) and 'definition' not in col_map:
                            col_map['definition'] = c_i
                        elif any(w in c_val for w in ['tipe', 'type', 'format', 'panjang']) and 'datatype' not in col_map:
                            col_map['datatype'] = c_i
                        elif any(w in c_val for w in ['keterangan', 'opsi', 'kategori', 'pilihan', 'nilai', 'coding']) and 'keterangan' not in col_map:
                            col_map['keterangan'] = c_i
                    break

            if header_idx == -1 or 'key' not in col_map:
                # Fallback mapping jika header standar
                col_map = {'no': 0, 'label': 1, 'key': 2, 'definition': 3, 'datatype': 4, 'keterangan': 5}
                header_idx = 1 if len(rows) > 3 else 0

            # Ekstrak data baris variabel
            for r_i in range(header_idx + 1, len(rows)):
                row = rows[r_i]
                if not row:
                    continue

                k_idx = col_map.get('key', 2)
                raw_key = str(row[k_idx] if k_idx < len(row) and row[k_idx] is not None else '').strip().lower()
                if not raw_key or raw_key.startswith('-') or len(raw_key) < 2:
                    continue

                clean_key = re.sub(r'[^a-zA-Z0-9_]', '_', raw_key)
                clean_key = re.sub(r'_+', '_', clean_key).strip('_').lower()
                if not clean_key or len(clean_key) > 50 or clean_key[0].isdigit() or clean_key.count('_') > 8:
                    continue

                lbl_idx = col_map.get('label', 1)
                def_idx = col_map.get('definition', 3)
                typ_idx = col_map.get('datatype', 4)
                ket_idx = col_map.get('keterangan', 5)

                label = str(row[lbl_idx] if lbl_idx < len(row) and row[lbl_idx] is not None else '').strip() or synthesize_human_label(clean_key)
                definition = str(row[def_idx] if def_idx < len(row) and row[def_idx] is not None else '').strip()
                datatype = str(row[typ_idx] if typ_idx < len(row) and row[typ_idx] is not None else '').strip().lower() or 'varchar(100)'
                keterangan = str(row[ket_idx] if ket_idx < len(row) and row[ket_idx] is not None else '').strip()

                allowed_codes = parse_allowed_codes_from_text(keterangan)

                # Ekstrak panjang maksimal
                len_m = re.search(r'\((\d+)\)', datatype)
                max_len = int(len_m.group(1)) if len_m else 100

                # Susun aturan validasi
                rules = {
                    'required': clean_key in ('nomor_induk_kependudukan', 'nomor_kartu_keluarga', 'nama'),
                    'max_length': max_len,
                    'datatype': datatype,
                    'allowed_codes': allowed_codes,
                    'error_type': 'Critical' if clean_key in ('nomor_induk_kependudukan', 'nomor_kartu_keluarga', 'nama', 'desil_nasional', 'usia') else 'Warning'
                }

                if clean_key in ('nomor_induk_kependudukan', 'nomor_kartu_keluarga'):
                    rules['exact_length'] = 16
                    rules['regex'] = '^[0-9]{16}$'
                elif 'desil' in clean_key:
                    rules['range'] = [1, 10]
                elif 'usia' in clean_key or 'umur' in clean_key:
                    rules['range'] = [0, 120]

                category = sname
                is_brand_new = clean_key not in registry['variables']

                var_data = {
                    'key': clean_key,
                    'label': label,
                    'category': category,
                    'definition': definition,
                    'datatype': datatype,
                    'keterangan': keterangan,
                    'allowed_codes': allowed_codes,
                    'rules': rules,
                    'synonyms': generate_semantic_synonyms(clean_key, label),
                    'raw_aliases': [raw_key, clean_key],
                    'is_new': is_brand_new,
                    'source': 'codebook_trained',
                    'learned_from': os.path.basename(filepath),
                    'learned_at': datetime.now().strftime('%Y-%m-%d %H:%M:%S')
                }

                if is_brand_new:
                    newly_learned.append(var_data)
                else:
                    updated_count += 1

                registry['variables'][clean_key] = var_data

    elif ext == '.json':
        with open(filepath, 'r', encoding='utf-8') as jf:
            jdata = json.load(jf)
            # Dukung format flat dictionary atau format variables list
            items = jdata.get('variables', jdata)
            if isinstance(items, dict):
                for k, v in items.items():
                    clean_k = re.sub(r'[^a-zA-Z0-9_]', '_', str(k)).strip('_').lower()
                    label = v.get('label') if isinstance(v, dict) else str(v)
                    is_new = clean_k not in registry['variables']
                    var_payload = {
                        'key': clean_k,
                        'label': label or synthesize_human_label(clean_k),
                        'category': 'JSON Kamus Eksternal',
                        'definition': v.get('definition', '') if isinstance(v, dict) else '',
                        'datatype': v.get('datatype', 'varchar(100)') if isinstance(v, dict) else 'varchar(100)',
                        'allowed_codes': v.get('allowed_codes', []) if isinstance(v, dict) else [],
                        'rules': v.get('rules', {'required': False, 'error_type': 'Warning'}) if isinstance(v, dict) else {'required': False, 'error_type': 'Warning'},
                        'synonyms': generate_semantic_synonyms(clean_k, label or clean_k),
                        'raw_aliases': [k, clean_k],
                        'is_new': is_new,
                        'source': 'json_codebook',
                        'learned_from': os.path.basename(filepath),
                        'learned_at': datetime.now().strftime('%Y-%m-%d %H:%M:%S')
                    }
                    if is_new:
                        newly_learned.append(var_payload)
                    else:
                        updated_count += 1
                    registry['variables'][clean_k] = var_payload

    registry['last_codebook_version'] = codebook_version
    registry['last_codebook_title'] = codebook_title
    registry['last_trained_file'] = os.path.basename(filepath)

    save_registry(registry)
    log_learning_event('codebook_training', filepath, len(newly_learned), updated_count, newly_learned)

    return {
        'success': True,
        'version': codebook_version,
        'title': codebook_title,
        'total_variables': len(registry['variables']),
        'newly_learned_count': len(newly_learned),
        'updated_count': updated_count,
        'newly_learned_variables': [v['key'] for v in newly_learned],
        'registry_path': REGISTRY_FILE
    }


def profile_and_learn_columns_from_dataset_file(dataset_path):
    """
    Memindai berkas dataset mentah (CSV, XLSX, Parquet) tanpa perlu disimpan permanen ke database,
    dan mendaftarkan seluruh variabel baru ke registry.
    """
    if not os.path.exists(dataset_path):
        return {'success': False, 'message': f"Berkas dataset tidak ditemukan: {dataset_path}"}

    ext = os.path.splitext(dataset_path)[1].lower()
    import duckdb
    mem_con = duckdb.connect(':memory:')

    try:
        if ext in ('.csv', '.tsv', '.txt', '.dat', '.tab', '.semicolon', '.pipe'):
            mem_con.execute(f"CREATE TABLE temp_dataset AS SELECT * FROM read_csv_auto('{dataset_path.replace(chr(92), '/')}', sample_size=5000);")
        elif ext in ('.parquet', '.pq'):
            mem_con.execute(f"CREATE TABLE temp_dataset AS SELECT * FROM read_parquet('{dataset_path.replace(chr(92), '/')}');")
        elif ext in ('.json', '.jsonl', '.ndjson'):
            mem_con.execute(f"CREATE TABLE temp_dataset AS SELECT * FROM read_json_auto('{dataset_path.replace(chr(92), '/')}');")
        elif ext in ('.xlsx', '.xls', '.xlsm'):
            import openpyxl
            wb = openpyxl.load_workbook(dataset_path, data_only=True)
            ws = wb.active
            rows = list(ws.iter_rows(values_only=True))
            if len(rows) < 2:
                return {'success': False, 'message': 'Dataset Excel kosong atau tidak memiliki baris data.'}
            header = [re.sub(r'[^a-zA-Z0-9_]', '_', str(c or f'col_{i+1}')).strip('_').lower() for i, c in enumerate(rows[0])]
            col_defs = ", ".join([f'"{h}" VARCHAR' for h in header])
            mem_con.execute(f"CREATE TABLE temp_dataset ({col_defs});")
            for r in rows[1:1000]:
                if any(r):
                    vals = [str(cell) if cell is not None else '' for cell in r[:len(header)]]
                    # pad if shorter
                    while len(vals) < len(header):
                        vals.append('')
                    mem_con.execute(f"INSERT INTO temp_dataset VALUES ({','.join(['?' for _ in vals])});", vals)
        else:
            # Fallback membaca file terstruktur apapun via read_csv_auto
            try:
                mem_con.execute(f"CREATE TABLE temp_dataset AS SELECT * FROM read_csv_auto('{dataset_path.replace(chr(92), '/')}', sample_size=5000);")
            except Exception:
                return {'success': False, 'message': f"Format berkas {ext} tidak didukung untuk pemindaian langsung."}

        # Simpan ke temp file duckdb sementara untuk dijalankan profiler
        temp_duck = os.path.join(STORAGE_DIR, f"_temp_scan_{int(time.time())}.duckdb")
        mem_con.execute(f"ATTACH '{temp_duck.replace(chr(92), '/')}' AS disk_db;")
        mem_con.execute("CREATE TABLE disk_db.individus AS SELECT * FROM temp_dataset;")
        mem_con.close()

        res = profile_and_learn_columns_from_duckdb(temp_duck, 'individus')
        if os.path.exists(temp_duck):
            try:
                os.remove(temp_duck)
            except Exception:
                pass
        return res
    except Exception as e:
        return {'success': False, 'message': f"Gagal memindai dataset: {str(e)}"}


def profile_and_learn_columns_from_duckdb(duckdb_path, table_name='individus'):
    """
    Memindai database DuckDB untuk mendeteksi variabel baru yang belum terdaftar di registry,
    menganalisis tipe datanya, dan menyusun aturan serta label secara dinamis.
    """
    if not os.path.exists(duckdb_path):
        return {'success': False, 'message': f"Database DuckDB tidak ditemukan: {duckdb_path}"}

    import duckdb
    con = duckdb.connect(duckdb_path, read_only=True)
    registry = load_registry()

    # Dapatkan seluruh kolom dari tabel
    cols_meta = con.execute(f"PRAGMA table_info('{table_name}');").fetchall()
    table_cols = [c[1] for c in cols_meta]

    system_cols = {'id', 'quality_status', 'quality_issues'}
    newly_discovered = []
    updated_cols = 0

    for col in table_cols:
        col_clean = col.lower().strip()
        if col_clean in system_cols:
            continue

        is_registered = col_clean in registry['variables']

        # Jika sudah terdaftar tapi belum punya profil nilai lengkap, kita perbarui
        if not is_registered or not registry['variables'][col_clean].get('allowed_codes'):
            # Sampling data untuk profil nilai (maks 5.000 baris)
            try:
                sample_rows = con.execute(f"""
                    SELECT DISTINCT "{col}" 
                    FROM (SELECT "{col}" FROM {table_name} WHERE "{col}" IS NOT NULL LIMIT 5000)
                    WHERE TRIM(CAST("{col}" AS VARCHAR)) != ''
                    LIMIT 25;
                """).fetchall()
                sample_vals = [r[0] for r in sample_rows if r[0] is not None]
            except Exception:
                sample_vals = []

            # Inferensi Tipe Data & Pola Nilai
            inferred_type = 'varchar(100)'
            allowed_codes = []
            is_categorical = False
            is_numeric = False
            is_date = False

            str_vals = [str(v).strip() for v in sample_vals]
            preview_values = []
            for value in str_vals:
                if re.fullmatch(r'\d{8,}', value):
                    value = value[:4] + '********' + value[-4:]
                else:
                    value = value[:60]
                if value not in preview_values:
                    preview_values.append(value)
                if len(preview_values) >= 6:
                    break
            if str_vals:
                # Cek apakah 16 digit ID (NIK/KK)
                if all(re.match(r'^\d{16}$', v) for v in str_vals[:5]):
                    inferred_type = 'varchar(16)'
                # Cek apakah format tanggal
                elif all(re.match(r'^\d{4}-\d{2}-\d{2}', v) or re.match(r'^\d{2}/\d{2}/\d{4}', v) for v in str_vals[:5]):
                    inferred_type = 'date'
                    is_date = True
                # Cek apakah seluruhnya angka integer
                elif all(re.match(r'^-?\d+$', v) for v in str_vals):
                    is_numeric = True
                    int_vals = [int(v) for v in str_vals]
                    # Jika jumlah nilai unik sedikit (2-12 nilai), kemungkinan kode kategorikal
                    if 1 < len(int_vals) <= 12 and min(int_vals) >= 0 and max(int_vals) <= 30:
                        is_categorical = True
                        inferred_type = f"int_code({len(int_vals)})"
                        for iv in sorted(int_vals):
                            lbl = "Ya" if iv == 1 and len(int_vals) <= 2 else ("Tidak" if iv == 2 and len(int_vals) <= 2 else f"Kategori {iv}")
                            allowed_codes.append({'code': str(iv), 'label': lbl})
                    else:
                        inferred_type = 'integer'
                # Cek apakah desimal/mata uang
                elif all(re.match(r'^-?\d+(?:\.\d+)?$', v) for v in str_vals):
                    inferred_type = 'double'
                    is_numeric = True

            existing_item = registry['variables'].get(col_clean, {})
            label_locked = bool(existing_item.get('label_locked'))
            human_label = (existing_item.get('label') if label_locked else None) or synthesize_human_label(col_clean)
            synonyms = generate_semantic_synonyms(col_clean, human_label)

            rules = {
                'required': False,
                'datatype': inferred_type,
                'allowed_codes': allowed_codes,
                'error_type': 'Warning'
            }

            if '16' in inferred_type:
                rules['exact_length'] = 16
                rules['regex'] = '^[0-9]{16}$'
            elif is_numeric:
                rules['range'] = [0, 999999999]

            var_item = {
                'key': col_clean,
                'label': human_label,
                'category': 'Variabel Dinamis / Baru Terlatih (Dataset)',
                'definition': f"Variabel {human_label} terdeteksi dan dipelajari otomatis dari dataset aktif.",
                'datatype': inferred_type,
                'keterangan': f"Tipe inferensi: {inferred_type}, Sampel unik: {len(sample_vals)}",
                'sample_values': preview_values,
                'allowed_codes': allowed_codes,
                'rules': rules,
                'synonyms': synonyms,
                'raw_aliases': [col, col_clean],
                'is_new': not is_registered,
                'source': 'dataset_auto_learned',
                'label_locked': label_locked,
                'learned_from': os.path.basename(duckdb_path),
                'learned_at': datetime.now().strftime('%Y-%m-%d %H:%M:%S')
            }

            if label_locked:
                var_item['source'] = existing_item.get('source', 'user_mapped')
                var_item['category'] = existing_item.get('category', 'Pemetaan Manual Pengguna')
                var_item['definition'] = existing_item.get('definition', f'Label {human_label} ditetapkan pengguna.')
                old_aliases = existing_item.get('raw_aliases', [])
                if not isinstance(old_aliases, list):
                    old_aliases = [old_aliases]
                var_item['raw_aliases'] = list(dict.fromkeys(old_aliases + [col, col_clean]))

            if not is_registered:
                newly_discovered.append(var_item)
            else:
                updated_cols += 1

            registry['variables'][col_clean] = var_item

    con.close()

    if newly_discovered or updated_cols > 0:
        save_registry(registry)
        log_learning_event('duckdb_scan', duckdb_path, len(newly_discovered), updated_cols, newly_discovered)

    return {
        'success': True,
        'scanned_columns': len(table_cols),
        'newly_discovered_count': len(newly_discovered),
        'newly_discovered_variables': [v['key'] for v in newly_discovered],
        'total_registered_variables': len(registry['variables'])
    }


def log_learning_event(event_type, source_file, new_count, updated_count, sample_vars):
    """Mencatat riwayat audit pembelajaran variabel baru."""
    ensure_storage()
    history = []
    if os.path.exists(LOG_FILE):
        try:
            with open(LOG_FILE, 'r', encoding='utf-8') as f:
                history = json.load(f)
        except Exception:
            history = []

    event = {
        'timestamp': datetime.now().strftime('%Y-%m-%d %H:%M:%S'),
        'event_type': event_type,
        'source_file': os.path.basename(source_file),
        'new_variables_count': new_count,
        'updated_count': updated_count,
        'sample_new_keys': [v['key'] for v in sample_vars[:15]],
    }
    history.insert(0, event)
    # Simpan maksimal 50 log terakhir
    history = history[:50]

    with open(LOG_FILE, 'w', encoding='utf-8') as f:
        json.dump(history, f, indent=2, ensure_ascii=False)


def seed_initial_registry_if_empty():
    """Menginisialisasi registry dengan kamus resmi default (BAST v3 dan PODES) jika masih kosong."""
    reg = load_registry()
    if len(reg.get('variables', {})) >= 50:
        return reg

    # 1. Muat dari active_rules.json jika ada
    if os.path.exists(ACTIVE_RULES_FILE):
        try:
            with open(ACTIVE_RULES_FILE, 'r', encoding='utf-8') as arf:
                ar = json.load(arf)
                for ds_key, ds_data in ar.get('datasets', {}).items():
                    for v in ds_data.get('variables', []):
                        k = v['key'].lower().strip()
                        reg['variables'][k] = {
                            'no': v.get('no', 0),
                            'key': k,
                            'label': v.get('label', synthesize_human_label(k)),
                            'category': ds_data.get('title', ds_key),
                            'definition': v.get('definition', ''),
                            'datatype': v.get('datatype', 'varchar(100)'),
                            'keterangan': v.get('keterangan', ''),
                            'allowed_codes': v.get('rules', {}).get('allowed_codes', []),
                            'rules': v.get('rules', {}),
                            'synonyms': generate_semantic_synonyms(k, v.get('label', k)),
                            'raw_aliases': [k],
                            'is_new': False,
                            'source': 'official_bast',
                            'learned_from': 'Versi_3_2026_Lampiran_BAST_Metadata_DTSEN.xlsx',
                            'learned_at': datetime.now().strftime('%Y-%m-%d %H:%M:%S')
                        }
        except Exception:
            pass

    # 2. Muat dari Excel bawaan jika masih sedikit
    if len(reg.get('variables', {})) < 20 and os.path.exists(DEFAULT_EXCEL):
        try:
            train_from_codebook(DEFAULT_EXCEL, "Versi 3/2026 BPS-Bappenas")
            reg = load_registry()
        except Exception:
            pass

    save_registry(reg)
    return reg


def main():
    parser = argparse.ArgumentParser(description="PADU v2.0 Universal Variable Training & Profiler Engine")
    parser.add_argument('codebook_file', nargs='?', help="Path ke berkas Excel/CSV/JSON codebook metadata BAST untuk dilatih.")
    parser.add_argument('--scan-duckdb', dest='duckdb_path', nargs='?', const='database/dataset.duckdb', help="Scan database DuckDB untuk mendeteksi & mempelajari variabel baru dari dataset aktif.")
    parser.add_argument('--scan-dataset', dest='dataset_path', help="Scan file dataset mentah (CSV/Excel) untuk mengekstrak & mendaftarkan kolom baru.")
    parser.add_argument('--version-note', dest='version_note', help="Catatan versi atau nama addendum codebook.")
    parser.add_argument('--stats', action='store_true', help="Tampilkan statistik ringkasan variabel terdaftar.")
    parser.add_argument('--export-json', action='store_true', help="Cetak registry dalam format JSON.")

    args = parser.parse_args()

    # Pastikan inisialisasi awal berjalan
    seed_initial_registry_if_empty()

    if args.stats:
        reg = load_registry()
        print(json.dumps({
            'status': 'OK',
            'total_variables': reg.get('total_variables', len(reg.get('variables', {}))),
            'last_updated': reg.get('last_updated'),
            'last_codebook_version': reg.get('last_codebook_version', 'N/A'),
            'sources': {
                'official_bast': sum(1 for v in reg['variables'].values() if v.get('source') == 'official_bast' or v.get('source') == 'codebook_trained'),
                'dataset_auto_learned': sum(1 for v in reg['variables'].values() if v.get('source') == 'dataset_auto_learned'),
                'other': sum(1 for v in reg['variables'].values() if v.get('source') not in ('official_bast', 'codebook_trained', 'dataset_auto_learned'))
            }
        }, indent=2))
        return

    if args.export_json:
        reg = load_registry()
        print(json.dumps(reg, indent=2, ensure_ascii=False))
        return

    if args.duckdb_path:
        db_p = args.duckdb_path
        if not os.path.isabs(db_p):
            db_p = os.path.join(BASE_DIR, db_p)
        res = profile_and_learn_columns_from_duckdb(db_p)
        print(json.dumps(res, indent=2))
        return

    if args.dataset_path:
        ds_p = args.dataset_path
        if not os.path.isabs(ds_p):
            ds_p = os.path.join(BASE_DIR, ds_p)
        res = profile_and_learn_columns_from_dataset_file(ds_p)
        print(json.dumps(res, indent=2))
        return

    if args.codebook_file:
        cb_p = args.codebook_file
        if not os.path.isabs(cb_p):
            cb_p = os.path.join(BASE_DIR, cb_p)
        res = train_from_codebook(cb_p, args.version_note)
        print(json.dumps(res, indent=2))
        return

    # Default action: Re-verify default excel
    if os.path.exists(DEFAULT_EXCEL):
        res = train_from_codebook(DEFAULT_EXCEL, "Versi 3/2026 BPS-Bappenas")
        print(json.dumps(res, indent=2))
    else:
        print(json.dumps({'error': 'Tidak ada argumen yang diberikan. Gunakan --help untuk melihat panduan.'}))


if __name__ == '__main__':
    main()
