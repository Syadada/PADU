# Software Requirements Specification (SRS) — PADU

**Versi dokumen:** 1.1
**Tanggal:** 28 Desember 2026
**Produk:** PADU (Pengolah & Analisis Data Terpadu)
**Status:** Spesifikasi ringkas berdasarkan implementasi repository saat ini

## 1. Tujuan dan ruang lingkup

PADU adalah aplikasi web lokal untuk mengimpor, memeriksa kualitas, menjelajahi, menganalisis, dan mengekspor dataset DTSEN serta metadata terkait. Aplikasi menyediakan autentikasi operator dan administrator, pengelolaan kamus metadata, audit aktivitas, dan backup.

Dokumen ini mendeskripsikan kebutuhan produk yang tercermin dalam kode saat ini; ini bukan jaminan kinerja atau sertifikasi kepatuhan.

## 2. Pengguna dan peran

- **Super Administrator:** mengelola akun, metadata, aturan kualitas, backup, audit, dan pengaturan keamanan.
- **Operator:** mengimpor dan menganalisis dataset, melihat hasil quality check, dan mengekspor data sesuai hak akses.

## 3. Konteks dan batas sistem

- Aplikasi berjalan sebagai web server lokal dan diakses menggunakan browser.
- Laravel/PHP menangani UI, autentikasi, sesi, validasi permintaan, serta audit aplikasi.
- **SQLite (`database/database.sqlite`) hanya untuk data aplikasi** seperti akun, sesi, migrasi, dan audit.
- **DuckDB (`database/dataset.duckdb`) adalah penyimpanan analitik dataset DTSEN** dan sumber data untuk query, agregasi, serta ekspor analitik.
- Python menjalankan impor, pembelajaran/profil metadata, query analitik, ekspor, dan penghapusan dataset DuckDB.
- File upload sementara berada di storage lokal dan dapat dibersihkan setelah pemrosesan.
- Docker bukan prasyarat aplikasi.

## 4. Kebutuhan fungsional

| ID | Kebutuhan |
|---|---|
| FR-01 | Sistem menyediakan setup administrator awal lokal tanpa password bawaan bersama, login, peran Super Administrator/Operator, pembatasan sesi, dan verifikasi dua faktor. |
| FR-02 | Pengguna berwenang dapat mengimpor dataset; proses hanya melaporkan sukses setelah DuckDB selesai ditulis dan dapat dibaca. |
| FR-03 | Dataset DTSEN tidak ditulis ke SQLite sebagai fallback. Jika DuckDB gagal, sistem melaporkan error dan tidak menyatakan impor berhasil. |
| FR-04 | Sistem menampilkan tabel data dengan paginasi, pencarian, filter, pemilihan kolom, dan masking data identitas. |
| FR-05 | Sistem menyediakan quality check, ringkasan KPI, analisis, audit anomali, dan ekspor data. |
| FR-06 | Sistem memetakan kode variabel melalui kamus metadata aktif dan registry pembelajaran. Label manual dipertahankan saat pemindaian ulang. |
| FR-07 | Untuk variabel tak dikenal, sistem dapat menampilkan contoh nilai yang telah disamarkan, menerima label manual, dan mempelajari tipe/pola otomatis. |
| FR-08 | Administrator dapat mengelola versi metadata, menjalankan pemindaian, serta melihat aturan tersimpan. |
| FR-09 | Sistem mencatat audit aktivitas dan membuat backup sesuai fitur yang tersedia. |
| FR-10 | Reset dataset menghapus data analitik DuckDB dan metadata dataset, tanpa menghapus database akun SQLite. |
| FR-11 | Logout dan penutupan launcher menyimpan dataset aktif; hanya tindakan reset dataset yang eksplisit atau perpindahan instalasi yang membersihkannya. |
| FR-12 | Pengguna dapat mengunggah dataset melalui browser dalam beberapa bagian. Sistem menampilkan progres, memvalidasi urutan dan ukuran bagian, serta menerima pengiriman ulang bagian yang identik. |
| FR-13 | Unggahan CSV disimpan di `src-dtsen/` untuk dipilih dan diimpor ke DuckDB. Berkas yang sudah tersedia di folder dapat langsung dipilih untuk impor. ZIP mengikuti alur ekstraksi dan pemrosesan arsip. |
| FR-14 | Katalog metadata menyimpan versi, nama, kategori, tahun, dan status aktif. Pengguna berwenang dapat memilih beberapa versi aktif serta mengubah nama dan kategori. |
| FR-15 | Ekspor menerapkan pencarian dan filter aktif. Pengguna dapat memilih kolom yang terlihat pada tabel serta menempatkan hasil QC pada kolom data atau berkas QC.txt di ZIP. |
| FR-16 | Modul PODES, Sakernas, dan Susenas menyediakan penyimpanan DuckDB terpisah, unggah dan injeksi beberapa dataset, pilihan variabel serta nilai untuk agregasi, dan training metadata khusus modul. Batas jumlah dataset per modul ditetapkan sebagai konstanta integer. |
| FR-17 | Pengguna dapat memilih beberapa dataset untuk dibandingkan. Hasil menunjukkan jumlah per dataset memakai tahun dari judul/nama berkas, atau judul dataset jika tahunnya tidak tersedia. Versi metadata lama tetap disimpan; pengguna dapat melatih hingga lima berkas metadata dalam satu permintaan. |
| FR-18 | Pada halaman agregat, pemilihan variabel dan nilai ditampilkan berdampingan. Perubahan variabel memuat nilai terkait secara asinkron tanpa memuat ulang seluruh halaman. |
| FR-19 | Pengguna dapat memilih hitung jumlah baris atau penjumlahan nilai numerik. Setiap nilai target yang dicentang ditampilkan sebagai baris tersendiri, dan rincian wilayah dapat ditampilkan secara opsional. |
| FR-20 | Hasil menghitung setiap baris dataset yang cocok tanpa deduplikasi. Tabel menyediakan pilihan 15, 25, 50, atau 100 baris per halaman. |
| FR-21 | Pengguna memilih satu target agregat dan nilai target. Nilai berkode menampilkan label metadata dan kode (`Nama (kode)`); jika label tidak tersedia, kode ditampilkan. Label kolom hasil menyebut target serta tahun dataset agar arti jumlah pada tabel jelas. |
| FR-22 | Nilai angka ditampilkan rata tengah dan seluruh hasil agregat dapat diunduh sebagai CSV. |
| FR-23 | Pengguna dapat memperbarui nama/tahun versi metadata, mengganti aturan dengan melatih ulang dari berkas metadata baru, atau menghapus versi metadata. |

## 5. Kebutuhan non-fungsional

- **NFR-01 Keamanan:** endpoint mengikuti autentikasi dan hak peran; data sensitif dimasking sesuai konfigurasi.
- **NFR-02 Integritas:** kegagalan Python/DuckDB terlihat sebagai kegagalan, bukan hasil kosong yang tampak sukses.
- **NFR-03 Privasi:** data diproses lokal. Setup awal dapat memerlukan internet untuk memasang runtime dan dependensi.
- **NFR-04 Portabilitas:** source dapat disiapkan manual di Windows, macOS, dan Linux; launcher otomatis tersedia untuk macOS serta paket Windows.
- **NFR-05 Pemeliharaan:** dependensi PHP didefinisikan di Composer, Python di `requirements.txt`, dan aset front-end di npm/Vite.
- **NFR-06 Pemulihan:** file dataset/metadata yang rusak menghasilkan error yang dapat ditindaklanjuti.
- **NFR-07 Unggahan:** ukuran bagian mengikuti batas PHP hingga 8 MiB. Pengiriman bagian dapat dicoba ulang saat terjadi gangguan sementara. Unggahan yang terputus karena halaman ditutup perlu dimulai kembali.

## 6. Antarmuka dan format masukan

- Browser modern pada perangkat lokal.
- Format impor mengikuti yang didukung `scratch/fast_import.py`, termasuk CSV/TXT, Excel, DBF, ODS, Parquet, JSON/JSONL, TSV, dan DAT. Dukungan aktual bergantung pada dependensi Python.
- Dataset aktif berada di `database/dataset.duckdb`; kamus, registry, sinonim, dan metadata dataset berada di `storage/app/bast_metadata/`.
- Dataset agregat PODES, Sakernas, dan Susenas berada secara terpisah di `storage/app/aggregate-data/{module}/`. Kapasitas awal maksimal 15 dataset dan lima versi metadata per modul.

## 7. Arsitektur data

| Penyimpanan | Isi | Bukan untuk |
|---|---|---|
| SQLite | Pengguna, migrasi, dan data aplikasi | Baris dataset DTSEN |
| DuckDB | Tabel analitik dataset DTSEN | Akun/login Laravel |
| DuckDB agregat modul | Dataset terpisah PODES, Sakernas, dan Susenas | Tabel analitik DTSEN utama |
| JSON metadata | Kamus/registry, sinonim, metadata dataset | Sumber utama baris analitik |

## 8. Kriteria penerimaan utama

1. Impor valid menghasilkan baris yang dapat dibaca kembali dari DuckDB.
2. Jika importer gagal, UI/API menunjukkan kegagalan dan tidak menyimpan baris dataset ke SQLite.
3. Akun tetap dapat login setelah impor atau penghapusan dataset.
4. Label manual variabel bertahan setelah pemindaian otomatis berikutnya.
5. Reset dataset mengosongkan penyimpanan analitik tanpa menghapus tabel akun.
6. Panduan setup membedakan Windows, macOS, dan Linux, serta tidak mensyaratkan Docker.
7. Unggahan bertahap menghasilkan berkas dengan SHA-256 yang sama dengan sumber. Pengiriman ulang bagian identik tidak menggandakan isi.
8. Ekspor dengan mode kolom terlihat dan filter aktif hanya memuat kolom serta baris yang dipilih. Hasil QC mengikuti pilihan pengguna.

### Bukti uji unggahan

Pada pengujian lokal terisolasi, Edge berhasil menyimpan CSV berukuran 2.720.485.024 byte. SHA-256 berkas hasil cocok dengan sumber. Dua tes PHPUnit unggahan dengan 17 pemeriksaan lolos. Pengujian impor melalui folder untuk 13.000.001 baris juga berhasil menampilkan data di tabel. Hasil ini berlaku untuk lingkungan uji tersebut.

## 9. Batasan dan dependensi

- PHP 8.2+, Composer, Python 3, DuckDB Python, serta ekstensi PHP yang diperlukan Laravel.
- Launcher macOS memerlukan Homebrew dan internet saat pemasangan awal.
- Launcher `.exe` hanya dapat dijalankan di Windows.
- Dataset besar memerlukan ruang disk dan memori yang memadai.

## 10. Dokumen terkait

- [Panduan menjalankan dan mengembangkan PADU](README.md)
- [Kebutuhan runtime dan dependensi](REQUIREMENTS.md)
