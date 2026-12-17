# Kebutuhan Sistem — PADU

Dokumen ini menjelaskan runtime yang diperlukan untuk menjalankan repository PADU saat ini. **Docker tidak diwajibkan.**

## Sistem operasi

- **Windows 10/11 64-bit:** dapat memakai launcher/paket Windows atau setup manual.
- **macOS 13 atau lebih baru:** gunakan `PADU.command`; memerlukan Homebrew saat setup awal.
- **Linux Ubuntu 22.04 atau lebih baru:** setup manual melalui PHP, Composer, dan Python.

## Runtime

| Komponen | Kebutuhan |
|---|---|
| PHP | 8.2 atau lebih baru |
| Ekstensi PHP | `ctype`, `curl`, `dom`, `fileinfo`, `mbstring`, `openssl`, `pdo_sqlite`, `sqlite3`, `xml`, `xmlreader`, `xmlwriter`, `zip`; ekstensi lain dapat diperlukan fitur tertentu |
| Composer | Versi yang mendukung Composer lockfile proyek |
| Python | Python 3; gunakan versi yang didukung oleh paket di `requirements.txt` |
| Python packages | `duckdb` wajib untuk ingest dan analytics; `pandas`, `pyarrow`, `openpyxl` untuk format/fitur terkait |
| Browser | Chrome, Edge, Firefox, atau Safari versi terkini |
| RAM | 8 GB minimum untuk dataset kecil; 16 GB+ disarankan untuk dataset lebih besar |
| Disk | Ruang untuk source, temporary files, dan database DuckDB; hitung berdasarkan ukuran dataset, bukan ukuran repository saja |

## Pembagian database

- `database/database.sqlite`: akun, migrasi, dan data aplikasi Laravel.
- `database/dataset.duckdb`: penyimpanan dan query dataset DTSEN.

Data dataset tidak boleh disimpan melalui fallback SQLite. Jika DuckDB tidak tersedia, impor harus gagal dengan pesan error.

## Setup awal dan operasi lokal

Setup awal memerlukan internet untuk mengunduh/menyiapkan runtime dan dependency kecuali dependency telah tersedia sebelumnya. Setelah pemasangan, server web dan pemrosesan data berjalan lokal. Tidak diperlukan Docker.

Untuk instruksi per sistem operasi, lihat bagian “Panduan Menjalankan Sistem” di [README](README.md). Spesifikasi fungsional produk berada di [SRS.md](SRS.md).
