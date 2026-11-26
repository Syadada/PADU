import sys
import os
import json
import time
import csv
import duckdb
from datetime import datetime

def run_fast_export(db_path, export_dir, mode="as_is", params_json="{}"):
    start_time = time.time()
    timestamp = datetime.now().strftime("%Y%m%d_%H%M%S")

    if not os.path.exists(export_dir):
        os.makedirs(export_dir, exist_ok=True)

    duck_file = os.path.join(os.path.dirname(db_path), 'dataset.duckdb')
    
    if not os.path.exists(duck_file) or os.path.getsize(duck_file) == 0:
        print(f"Error: Database DuckDB '{duck_file}' tidak ditemukan atau kosong.", flush=True)
        sys.exit(1)

    con = duckdb.connect(duck_file)

    try:
        filters = json.loads(params_json) if isinstance(params_json, str) else params_json
    except Exception:
        filters = {}

    format_ext = filters.get('format', 'csv').lower().strip()
    if format_ext in ('excel', 'xlsx', 'xls'):
        is_excel = True
        file_ext = 'xlsx'
    else:
        is_excel = False
        file_ext = 'csv'

    cols_info = con.execute("DESCRIBE SELECT * FROM individus;").fetchall()
    avail_cols = {r[0].lower(): r[0] for r in cols_info}

    nik_col = avail_cols.get('nomor_induk_kependudukan', avail_cols.get('nik', 'nik'))
    kk_col = avail_cols.get('nomor_kartu_keluarga', avail_cols.get('no_kk', avail_cols.get('kk', 'kk')))
    nama_col = avail_cols.get('nama', avail_cols.get('nama_lengkap', 'nama_lengkap'))
    desil_col = avail_cols.get('desil_nasional', avail_cols.get('desil', 'desil'))

    # Wilayah
    wilayah_parts = []
    if 'provinsi' in avail_cols:
        wilayah_parts.append(f'COALESCE(CAST("{avail_cols["provinsi"]}" AS VARCHAR), \'\')')
    if 'kabupaten_kota' in avail_cols:
        wilayah_parts.append(f'COALESCE(CAST("{avail_cols["kabupaten_kota"]}" AS VARCHAR), \'\')')
    if 'kecamatan' in avail_cols:
        wilayah_parts.append(f'COALESCE(CAST("{avail_cols["kecamatan"]}" AS VARCHAR), \'\')')
    wilayah_expr = " || ' / ' || ".join(wilayah_parts) if wilayah_parts else "'-'"

    # MODE 1: EXPORT AUDIT REPORT (CSV ONLY)
    if mode == 'errors_only':
        file_name = f"laporan_audit_kualitas_data_dtsen_{timestamp}.csv"
        file_path = os.path.join(export_dir, file_name)
        file_path_escaped = file_path.replace('\\', '/')

        print(f"[*] Memulai Export Laporan Audit Error ke: {file_path}", flush=True)
        try:
            sql = f"""
            COPY (
                SELECT 
                    id AS "No. Baris",
                    quality_status AS "Tingkat Validitas",
                    CAST("{nik_col}" AS VARCHAR) AS "NIK",
                    CAST("{kk_col}" AS VARCHAR) AS "No. KK",
                    "{nama_col}" AS "Nama Lengkap",
                    "{desil_col}" AS "Desil Kesejahteraan",
                    {wilayah_expr} AS "Wilayah (Prov/Kab/Kec)",
                    CAST(quality_issues AS VARCHAR) AS "Rincian Temuan Error / Corrupt",
                    'Perbaiki NIK/KK agar 16 digit & lengkapi data subjek' AS "Rekomendasi Tindakan Perbaikan"
                FROM individus
                WHERE quality_status != 'Valid'
                ORDER BY id ASC
            ) TO '{file_path_escaped}' (HEADER);
            """
            con.execute(sql)
            total_exported = con.execute("SELECT COUNT(*) FROM individus WHERE quality_status != 'Valid';").fetchone()[0]
        except Exception as e:
            print(f"Error during export audit report: {e}", flush=True)
            con.close()
            sys.exit(1)

        con.close()
        elapsed = time.time() - start_time
        csv_size = os.path.getsize(file_path)
        csv_size_mb = f"{csv_size / 1024 / 1024:.2f} MB"
        print(f"[EXPORT_SUCCESS] {file_name} | {total_exported:,} baris | {csv_size_mb} | {elapsed:.2f} detik", flush=True)
        return

    # MODE 2 & 3: DIRECT EXPORT (CSV / XLSX TANPA ZIP)
    where_clauses = []
    
    search = filters.get('search', '').strip()
    if search:
        search_escaped = search.lower().replace("'", "''")
        where_clauses.append(f"(LOWER(CAST(\"{nama_col}\" AS VARCHAR)) LIKE '%{search_escaped}%' OR LOWER(CAST(\"{nik_col}\" AS VARCHAR)) LIKE '%{search_escaped}%' OR LOWER(CAST(\"{kk_col}\" AS VARCHAR)) LIKE '%{search_escaped}%')")

    quality_status = filters.get('quality_status', 'semua')
    if quality_status and quality_status != 'semua':
        qs_escaped = quality_status.replace("'", "''")
        where_clauses.append(f"quality_status = '{qs_escaped}'")

    if mode == 'cleaned_only':
        where_clauses.append("quality_status = 'Valid'")

    where_str = (" WHERE " + " AND ".join(where_clauses)) if where_clauses else ""

    export_file_name = f"data_dtsen_{mode}_{timestamp}.{file_ext}"
    export_file_path = os.path.join(export_dir, export_file_name)
    temp_csv_path = export_file_path if not is_excel else os.path.join(export_dir, f"_temp_exp_{timestamp}.csv")
    temp_csv_escaped = temp_csv_path.replace('\\', '/')

    print(f"[*] Memulai High-Speed DuckDB Native Exporter ({file_ext.upper()}) ke: {export_file_path}", flush=True)

    try:
        con.execute(f"COPY (SELECT * FROM individus{where_str}) TO '{temp_csv_escaped}' (HEADER);")
        
        total_exported = con.execute(f"SELECT COUNT(*) FROM individus{where_str};").fetchone()[0]

        if is_excel:
            import openpyxl
            wb = openpyxl.Workbook(write_only=True)
            ws = wb.create_sheet(title="Data DTSEN 2026")
            with open(temp_csv_path, 'r', encoding='utf-8') as f:
                reader = csv.reader(f)
                for row in reader:
                    ws.append(row)
            wb.save(export_file_path)
            wb.close()
            try:
                os.remove(temp_csv_path)
            except Exception:
                pass

    except Exception as e:
        print(f"Error during native export query: {e}", flush=True)
        con.close()
        sys.exit(1)

    con.close()

    elapsed = time.time() - start_time
    file_size = os.path.getsize(export_file_path)
    file_size_mb = f"{file_size / 1024 / 1024:.2f} MB"

    print(f"[EXPORT_SUCCESS] {export_file_name} | {total_exported:,} baris | {file_size_mb} | {elapsed:.2f} detik", flush=True)

if __name__ == '__main__':
    db_f = sys.argv[1] if len(sys.argv) > 1 else 'database/database.sqlite'
    exp_d = sys.argv[2] if len(sys.argv) > 2 else 'src-export'
    m_str = sys.argv[3] if len(sys.argv) > 3 else 'as_is'
    p_str = sys.argv[4] if len(sys.argv) > 4 else '{}'
    run_fast_export(db_f, exp_d, m_str, p_str)
