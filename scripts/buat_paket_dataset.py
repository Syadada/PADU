"""Buat ZIP dataset sintetis dan metadata untuk diunggah ke PADU."""

import argparse
import csv
import io
import json
import random
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile


VARIABLES = [
    {"key": "U001", "label": "Kode Desa Uji", "datatype": "varchar(20)",
     "rules": {"required": True, "max_length": 20}},
    {"key": "U002", "label": "Provinsi", "datatype": "varchar(50)",
     "rules": {"required": True, "max_length": 50}},
    {"key": "U003", "label": "Nama Desa", "datatype": "varchar(100)",
     "rules": {"required": True, "max_length": 100}},
    {"key": "U004", "label": "Jumlah Penduduk", "datatype": "integer",
     "rules": {"required": True, "range": [0, 50000]}},
    {"key": "U005", "label": "Ketersediaan Sekolah", "datatype": "integer",
     "rules": {"required": True, "allowed_codes": {"1": "Ada", "2": "Tidak ada"}}},
    {"key": "U006", "label": "Jenis Akses Jalan", "datatype": "integer",
     "rules": {"required": True, "allowed_codes": {"1": "Aspal", "2": "Beton", "3": "Tanah"}}},
]


def make_row(index, rng):
    provinces = ["Banten", "Jawa Barat", "Jawa Tengah", "Lampung"]
    return [f"DS{index + 1:08d}", rng.choice(provinces), f"Desa Uji {index + 1:05d}",
            rng.randint(500, 18000), rng.choice([1, 2]), rng.choice([1, 2, 3])]


def add_error(row, kind):
    if kind == 0:
        row[2] = ""                 # Nama belum diisi
    elif kind == 1:
        row[3] = -12                # Jumlah penduduk tidak valid
    elif kind == 2:
        row[4] = 9                  # Kode sekolah di luar kamus
    else:
        row[5] = 9                  # Kode jalan di luar kamus


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--rows", type=int, default=100, help="Jumlah baris data")
    parser.add_argument("--errors", type=int, default=None, help="Jumlah baris dengan satu kesalahan")
    parser.add_argument("--seed", type=int, default=42, help="Seed agar hasil dapat diulang")
    parser.add_argument("--output", type=Path, default=Path("paket_dataset_uji.zip"))
    parser.add_argument("--overwrite", action="store_true", help="Izinkan mengganti ZIP yang sudah ada")
    parser.add_argument("--dataset", type=Path, help="Berkas dataset buatan sendiri untuk dikemas")
    parser.add_argument("--metadata", type=Path, help="Berkas metadata buatan sendiri untuk dikemas")
    args = parser.parse_args()
    if bool(args.dataset) != bool(args.metadata):
        parser.error("Gunakan --dataset dan --metadata bersama-sama.")
    if args.dataset:
        data_exts = {".csv", ".xlsx", ".xls", ".dbf", ".parquet", ".pq", ".json", ".jsonl", ".ndjson", ".tsv", ".txt", ".dat", ".ods"}
        if not args.dataset.is_file() or args.dataset.suffix.lower() not in data_exts:
            parser.error("Berkas dataset tidak ditemukan atau formatnya tidak didukung.")
        if not args.metadata.is_file() or args.metadata.suffix.lower() not in {".csv", ".xlsx", ".xls", ".json"}:
            parser.error("Berkas metadata tidak ditemukan atau formatnya tidak didukung.")
        try:
            with ZipFile(args.output, "w" if args.overwrite else "x", ZIP_DEFLATED, allowZip64=True) as archive:
                archive.write(args.dataset, "dataset_uji" + args.dataset.suffix.lower())
                archive.write(args.metadata, "metadata_uji" + args.metadata.suffix.lower())
        except FileExistsError:
            parser.error("File output sudah ada. Pilih nama lain atau gunakan --overwrite.")
        except OSError as exc:
            parser.error(str(exc))
        print(f"ZIP siap di {args.output.resolve()}.")
        return

    errors = min(4, args.rows) if args.errors is None else args.errors
    if args.rows < 1 or not 0 <= errors <= args.rows:
        parser.error("--rows harus positif dan --errors harus antara 0 dan jumlah baris")

    rng = random.Random(args.seed)
    error_rows = {row: kind % 4 for kind, row in enumerate(rng.sample(range(args.rows), errors))}
    metadata = {"variables": VARIABLES}
    try:
        with ZipFile(args.output, "w" if args.overwrite else "x", ZIP_DEFLATED, allowZip64=True) as archive:
            with archive.open("dataset_desa_uji.csv", "w") as entry:
                with io.TextIOWrapper(entry, encoding="utf-8-sig", newline="") as text:
                    writer = csv.writer(text)
                    writer.writerow([variable["key"] for variable in VARIABLES])
                    for index in range(args.rows):
                        row = make_row(index, rng)
                        if index in error_rows:
                            add_error(row, error_rows[index])
                        writer.writerow(row)
            archive.writestr("metadata_desa_uji.json", json.dumps(metadata, ensure_ascii=False, indent=2))
    except FileExistsError:
        parser.error("File output sudah ada. Pilih nama lain atau gunakan --overwrite.")
    except OSError as exc:
        parser.error(str(exc))
    print(f"ZIP siap di {args.output.resolve()} dengan {args.rows} baris dan {errors} baris anomali.")


if __name__ == "__main__":
    main()
