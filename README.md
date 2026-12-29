# 🚀 PADU v2.0 Enterprise — Pengolah & Analisis Data Terpadu
### *High-Speed Local Analytics Engine & National Data Sovereignty Platform*

[![Laravel Version](https://img.shields.io/badge/Laravel-12.x-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com)
[![PHP Version](https://img.shields.io/badge/PHP-8.2%20Portable-777BB4?style=for-the-badge&logo=php&logoColor=white)](https://php.net)
[![DuckDB Version](https://img.shields.io/badge/DuckDB-OLAP%20v1.1+-FFF000?style=for-the-badge&logo=duckdb&logoColor=black)](https://duckdb.org)
[![Python Version](https://img.shields.io/badge/Python-3.11%20Subprocess-3776AB?style=for-the-badge&logo=python&logoColor=white)](https://python.org)
[![Tailwind CSS](https://img.shields.io/badge/Tailwind-CSS%20Local-38B2AC?style=for-the-badge&logo=tailwind-css&logoColor=white)](https://tailwindcss.com)
[![Security Standard](https://img.shields.io/badge/BSSN-Peraturan%20No.%204%2F2021-0052CC?style=for-the-badge&logo=shield&logoColor=white)](#kepatuhan-keamanan-siber-bssn--uu-pdp)
[![Local App](https://img.shields.io/badge/Deployment-Local%20Web%20App-10B981?style=for-the-badge&logo=security&logoColor=white)](#panduan-menjalankan-sistem)

---

## 📌 Ringkasan Eksekutif

**PADU (Pengolah dan Analisis Data Terpadu)** adalah aplikasi web lokal untuk mengimpor, memeriksa kualitas, menjelajahi, menganalisis, dan mengekspor dataset DTSEN serta metadata terkait. Kebutuhan produk tercatat di [SRS.md](SRS.md), dan detail runtime ada di [REQUIREMENTS.md](REQUIREMENTS.md).

PADU berjalan sebagai aplikasi web lokal. **DuckDB menyimpan dan memproses dataset DTSEN**; SQLite hanya digunakan Laravel untuk akun, sesi, dan audit aplikasi. Setup pertama memasang runtime dan dependensi yang diperlukan sehingga memerlukan internet. Setelah dependensi tersedia, aplikasi berjalan lokal.

---

## 🔐 Penyiapan Akun Administrator

Pada instalasi baru, buka aplikasi di komputer lokal dan buat akun Super Administrator pada halaman penyiapan awal. Akun pertama menggunakan sandi unik yang Anda tentukan; PADU tidak memakai kredensial bawaan bersama. Setelah akun dibuat, Anda langsung masuk ke halaman pengolahan. 2FA tersedia sebagai opsi di menu keamanan akun.

#### Jika lupa sandi Super Administrator

Di komputer yang menjalankan PADU, buka PowerShell/Terminal pada folder aplikasi lalu jalankan:

```powershell
.\php\php.exe artisan padu:reset-admin-password
```

Kalau PHP tersedia di PATH, `php artisan padu:reset-admin-password` juga bisa digunakan. Perintah meminta konfirmasi dan sandi baru secara tersembunyi, membuka kunci login, menyimpan audit, dan mempertahankan dataset. Jika ada beberapa akun Super Administrator, tambahkan email akun setelah nama perintah. 2FA tetap aktif; gunakan authenticator atau recovery key. Jika perangkat 2FA dan recovery key sama-sama tidak tersedia, tambahkan `--disable-2fa`, lalu daftarkan ulang 2FA setelah login. Jangan hapus database untuk mereset sandi.

> [!IMPORTANT]
> **Kebijakan Keamanan Akun**:
> 1. **Panjang Password**: Password baru minimal **15 karakter** (wajib mengandung huruf besar, huruf kecil, angka, dan simbol/karakter khusus).
> 2. **Pencegahan Brute-Force**: Sistem otomatis mengunci akun (**Account Lockout**) selama **15 menit** jika terjadi 5 kali salah password berturut-turut.
> 3. **Inactivity Session Timeout**: Sesi pengguna otomatis kedaluwarsa jika tidak ada aktivitas selama **15 menit**.

---

## 🛡️ Standar Kepatuhan Keamanan Siber (BSSN & UU PDP)

Aplikasi PADU v2.0 dibangun secara ketat mematuhi tiga regulasi utama Republik Indonesia:

1. **Peraturan BSSN No. 4/2021** tentang Pedoman Manajemen Keamanan Informasi SPBE:
   - Standar kompleksitas kata sandi minimal 15 karakter dan rotasi berkala.
   - Pembatasan upaya login (*Rate Limiting*) dan pencatatan log forensik yang tidak dapat diubah (*Append-Only Audit Trail*).
2. **Peraturan BSSN No. 11/2024** tentang Penanganan Insiden dan Mitigasi Malware Kriptografis:
   - Proteksi anti-*clipboard sniffer* pada Kunci Pemulihan Bencana (*Disaster Recovery Key*).
   - Pengamanan brankas fisik (*Safe Physical Storage*) untuk *Master Recovery Key*.
3. **UU No. 27/2022 tentang Pelindungan Data Pribadi (UU PDP)**:
   - Sensor otomatis data sensitif (*PII Masking*) untuk NIK (16 digit), No. KK (16 digit), dan Nama Subjek.
   - Prinsip kedaulatan data tanpa ketergantungan pihak ketiga (*Zero Third-Party Vendor Lock-in*).

---

## ⚡ Fitur Utama PADU v2.0 Enterprise

### 1. Data Engine (DuckDB + Python)
- Mengimpor dan menganalisis dataset DTSEN melalui DuckDB.
- SQLite digunakan untuk akun dan data aplikasi Laravel, bukan penyimpanan dataset.

### 2. 12 Modul Analisis DTSEN 2026 Bersih & Terpadu
Antarmuka pengguna berbasis Enterprise Light Theme dengan 12 tab analisis terdedikasi:
1. **📋 Master Data Grid**: Tabel data interaktif dengan pagination berjarak, pencarian multi-kolom, dan *column visibility toggle*.
2. **🧮 QC & Integritas Data**: Validasi kelengkapan variabel, konsistensi data NIK/KK, dan kalkulasi rasio anomali.
3. **📈 KPI & Pemeringkatan**: Visualisasi statistik metrik kuantitatif dan perangkingan desil kemiskinan.
4. **💵 Analisis Finansial & Gaji**: Distribusi pendapatan, pengeluaran, desil upah, dan filter cepat kelompok gaji.
5. **⚠️ Audit Anomali & Temuan Error**: Deteksi otomatis data ganda (*duplicates*), nilai kosong (*missing values*), dan inkonsistensi demografi.
6. **📁 Manajemen Berkas & Ingesti**: Pemindai folder luring `src-dtsen/`, impor bertahap (*chunked ingestion*), dan laporan progres waktu-nyata.
7. **📤 Ekspor Data Terseleksi**: Generator berkas CSV/Excel terkompresi ZIP dengan pemilihan kolom kustom dan opsi masking PII.
8. **👥 Direktori Staf & Pengguna**: Tata kelola akun operator oleh Super Administrator secara luring.
9. **🛡️ Audit Trail Forensik**: Log permanen pencatat setiap aktivitas login, lockout, export, import, dan backup.
10. **🗜️ Cadangan Sistem AES-256 (SOP 3-2-1)**: Enkripsi arsip ZIP cadangan dengan password acak 20 karakter sekali pakai & hash SHA-256.
11. **📱 Keamanan 2FA TOTP Offline**: Pengaturan autentikasi dua faktor berbasis aplikasi Google Authenticator / FreeOTP / Aegis.
12. **👤 Profil & Pengaturan Akun**: Ringkasan kredensial aktif, sesi terakhir, dan perubahan kata sandi mandiri.

### 3. Arsitektur Autentikasi Dua Faktor (2FA) Luring (RFC 6238 TOTP)
- Super Administrator dapat mengaktifkan 2FA murni luring dari menu keamanan akun; 2FA bersifat opsional.
- Dilengkapi **Master Recovery Key fisik 24-karakter** (`PADU-XXXX-XXXX-XXXX-XXXX`) untuk lembar amplop bersegel di brankas Pimpinan. Jika digunakan, perangkat lama otomatis dihanguskan (*auto-revoke*).

### 4. Cadangan Sistem Terenkripsi AES-256 Sekali Pakai
- Sekali klik untuk membungkus database SQLite dan file sistem ke dalam arsip ZIP terenkripsi AES-256.
- Menghasilkan kata sandi acak berkekuatan tinggi 20 karakter yang **hanya tampil satu kali** saat pembuatan.
- Menghasilkan nilai hash **SHA-256** untuk menjamin integritas arsip dari modifikasi (*anti-tampering*).

### 5. PII Masking & Clean Enterprise UI
- Sensor otomatis NIK (`3201************`), Nomor KK, dan Nama Lengkap dengan sakelar privasi *Masked / Unmasked*.
- Desain antarmuka bersih tanpa garis bawah (*zero text-underlines*), navigasi responsif, kontras tinggi, dan ramah operator.

---

## 🏗️ Topologi Arsitektur Sistem

```
+----------------------------------------------------------------------------------------------------+
|                                    PADU v2.0 ENTERPRISE ENGINE                                     |
+----------------------------------------------------------------------------------------------------+
|                                                                                                    |
|  [ Web Browser Client ]                                                                            |
|        │                                                                                           |
|        ▼                                                                                           |
|  [ Web UI Frontend ] <─── Pure CSS (No-Underline) + Alpine.js Reactive + Tailwind Offline         |
|        │                                                                                           |
|        ▼                                                                                           |
|  [ Laravel 12 Backend Core ] (PHP 8.2+)                                                            |
|        │                                                                                           |
|        ├───────────────► [ SQLite Account Database ] (database/database.sqlite)                    |
|        │                 ├── Users, Roles, Sessions & Migrations                                   |
|        │                 └── TOTP Secrets & Audit Trail                                             |
|        │                                                                                           |
|        ├───────────────► [ Python 3.11 Subprocess Worker ]                                         |
|        │                 └── DuckDB (database/dataset.duckdb) — DTSEN data and analytics           |
|        │                                                                                           |
|        └───────────────► [ Local File Storage Subsystem ]                                          |
|                          ├── src-dtsen/ (Folder Ingesti CSV DTSEN 2026)                            |
|                          ├── src-export/ (Arsip Ekspor & ZIP AES-256)                              |
|                          └── storage/backups/ (Cadangan Terenkripsi SOP 3-2-1)                     |
|                                                                                                    |
+----------------------------------------------------------------------------------------------------+
```

---

## 🚀 Panduan Menjalankan Sistem

### Unggah dan impor dataset besar

Ada dua cara memasukkan dataset ke PADU.

| Cara | Alur |
| --- | --- |
| Unggah lewat browser | Pilih berkas di halaman Pengolahan atau Manajemen Berkas. PADU mengirimnya bertahap, lalu menyimpan berkas ke `src-dtsen/`. |
| Impor dari folder | Letakkan berkas di `src-dtsen/`, lalu pilih berkas dan tekan **Mulai Impor** atau **Muat Dataset Terpilih Langsung**. |

Untuk CSV yang diunggah, lanjutkan dengan memilih **Muat Dataset Terpilih Langsung** agar data masuk ke DuckDB. ZIP dapat memicu ekstraksi, pelatihan metadata, dan impor otomatis sesuai isi arsip.

Unggahan menampilkan progres dan mencoba ulang bagian yang gagal hingga dua kali. Ukuran bagian disesuaikan dengan batas PHP, hingga 8 MiB. Setelah halaman ditutup atau dimuat ulang, unggahan perlu dimulai kembali. Sediakan ruang disk untuk berkas sementara, berkas di `src-dtsen/`, dan database DuckDB. Unggahan sementara yang tidak selesai dibersihkan saat unggahan baru dimulai setelah berumur 24 jam.

Untuk berkas yang sudah berada di komputer server, impor dari folder menghindari waktu transfer browser. Impor tetap memerlukan waktu untuk membaca data dan memeriksa kualitas. Pengujian lokal di Edge berhasil menyimpan CSV 2.720.485.024 byte dengan SHA-256 yang cocok dengan berkas asli.

### Ekspor hasil pencarian dan QC

Atur pencarian, filter, dan kolom di halaman Pengolahan sebelum membuka Ekspor Data. Periksa pratinjau untuk melihat jumlah baris dan daftar variabel. Pilih CSV atau Excel dalam paket ZIP, lalu tentukan apakah hasil QC disertakan sebagai kolom data atau sebagai `QC.txt` dalam ZIP. Periksa pilihan kolom sebelum mengunduh.

### Tes unggahan

Setelah memasang dependensi Composer, jalankan `php vendor/bin/phpunit tests/Feature/DatasetChunkUploadTest.php`. Untuk uji browser dengan dataset besar, gunakan instalasi dan database uji terpisah.

### Training Kamus Data Resmi

Pada halaman Metadata BAST, unggah codebook XLSX, XLS, ODS (OpenOffice/LibreOffice Calc), HTML hasil ekspor spreadsheet, CSV, atau JSON. Format HTML yang memakai ekstensi XLS juga dikenali. Kolom kode dan nama variabel digunakan untuk pemetaan. Definisi, tipe data, dan pilihan kode isian ikut dibaca jika tersedia. XLS biner memerlukan modul Python xlrd yang disiapkan oleh launcher.

Setiap training menyimpan versi tersendiri. Pilih beberapa kamus aktif melalui kotak centang katalog. Untuk kode yang sama, entri dari katalog aktif yang disimpan paling akhir diprioritaskan. Nama katalog yang kosong menggunakan nama berkas. Kode tanpa nama yang dapat dikenali tetap perlu dipetakan pengguna.

Setelah mengubah kamus, gunakan **Periksa QC Metadata Aktif** untuk memeriksa ulang dataset yang sudah diimpor. Impor baru juga menjalankan pemeriksaan metadata. Pemeriksaan menambahkan temuan pada status QC dan mempertahankan temuan lain yang sudah ada.

### Pengolahan agregat PODES, Sakernas, dan Susenas

Ketiga halaman agregat memiliki penyimpanan DuckDB masing-masing. Dari halaman yang sama, pengguna dapat mengunggah dan menginjeksikan beberapa dataset, memilih beberapa arsip untuk dibandingkan, memilih satu target agregat dan nilai target, serta melatih kamus metadata khusus modul. Pilihan target dan nilai tampil berdampingan; perubahan target memuat nilainya tanpa reload seluruh halaman. Setiap nilai target terpilih tampil sebagai baris sendiri, dengan jumlah per tahun di kolom kanan. Perhitungan mendukung hitung baris atau penjumlahan nilai numerik. Rincian provinsi, kabupaten/kota, kecamatan, dan desa bersifat opsional. Jika kamus punya label, nilai ditampilkan sebagai `Nama (kode)`; jika tidak, kode tetap ditampilkan. Hasil menghitung baris dataset apa adanya, tanpa deduplikasi. Label hasil menyertakan target dan tahun, misalnya **Jumlah desa · Puskesmas · 2021**. Angka diratakan di tabel dan semua hasil dapat diunduh sebagai CSV. Tabel juga menyediakan pilihan 15, 25, 50, atau 100 baris per halaman. Tahun dataset dan metadata dibaca dari judul/nama berkas (misalnya `PODES_2021.xlsx`). Jika tahun tidak ditemukan, judul berkas dipakai sebagai label kolom. Metadata lama disimpan sebagai versi terpisah dan tombol training tetap aktif; pengguna dapat melatih maksimal lima berkas sekaligus. Setiap versi metadata dapat diganti nama/tahunnya, dilatih ulang dengan berkas pengganti, atau dihapus. Batas dataset adalah 15 per modul. Nilai batas dataset ada pada `DtsenController::MAX_AGGREGATE_DATASETS`, sedangkan batas berkas per sekali training ada pada `MAX_AGGREGATE_METADATA`. Berkas dan database agregat disimpan lokal di `storage/app/aggregate-data/` dan dikecualikan dari Git.

### macOS: Launcher lokal
Clone repository lalu jalankan launcher:

```bash
git clone --branch syadada/padu https://github.com/Syadada/PADU.git
cd PADU
chmod +x PADU.command
./PADU.command
```

Launcher memeriksa update Git pada branch aktif dan menerapkan fast-forward otomatis bila tidak ada perubahan kode lokal. Metadata training dan berkas akun/perangkat lokal dicadangkan lalu dipulihkan; tanpa koneksi, versi lokal tetap dijalankan. Launcher juga memeriksa Homebrew, PHP 8.3, Python, Composer, virtual environment, dan dependensi proyek. Ia lalu menjalankan migrasi SQLite akun dan membuka PADU di browser. Setup pertama memerlukan internet; dataset DTSEN setelah diimpor disimpan di DuckDB lokal. Terminal launcher harus tetap terbuka. Tekan **Ctrl+C** untuk menghentikan server. Jika port 8000 sedang dipakai, jalankan `PADU_PORT=8001 ./PADU.command`.

### Windows
Gunakan `PADU.exe` yang tersedia di repository Windows atau jalankan aplikasi dengan PHP dan Python yang telah disiapkan. Launcher menjalankan versi lokal tanpa memeriksa atau menarik pembaruan Git. Untuk memperbarui aplikasi, tutup launcher lalu jalankan `git pull --ff-only` pada branch yang digunakan.

### Windows: setup manual
Pastikan PHP 8.2+, Composer, dan Python 3 tersedia. Dari PowerShell pada folder repository:

```powershell
Copy-Item .env.example .env
composer install
python -m venv .venv
.\.venv\Scripts\Activate.ps1
pip install -r requirements.txt
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=UserSeeder --force
$env:PYTHON_BINARY = "$PWD\.venv\Scripts\python.exe"
php artisan serve --host=127.0.0.1 --port=8000
```

Buka `http://127.0.0.1:8000`. `PADU.exe` hanya dapat berjalan di Windows. Docker tidak diperlukan.

### Linux: Setup pengembangan
Pasang PHP 8.2+, Composer, dan Python 3, kemudian:

```bash
cp .env.example .env
composer install
python3 -m venv .venv
. .venv/bin/activate
pip install -r requirements.txt
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=UserSeeder --force
PYTHON_BINARY="$PWD/.venv/bin/python" php artisan serve --host=127.0.0.1 --port=8000
```

---

## 📁 Struktur Direktori Proyek

```
aplikasi-cepat-analytics/
├── app/
│   ├── Http/
│   │   ├── Controllers/
│   │   │   ├── AdminController.php         # Modul Super Admin (Users, Audit, Backup, 2FA)
│   │   │   ├── AuthController.php          # Otentikasi Bertahap BSSN & Force Reset
│   │   │   ├── DtsenController.php         # 12 Modul Olah Data DTSEN 2026
│   │   │   └── ProfileController.php       # Manajemen Profil & Pengaturan Akun
│   │   └── Middleware/                     # Proteksi Role, Session Timeout, & Force Reset
│   ├── Models/
│   │   ├── AuditLog.php                    # Model Log Forensik Immutable
│   │   └── User.php                        # Model User dengan Kepatuhan BSSN & 2FA
│   └── Services/
│       ├── AuditLogger.php                 # Service Pencatat Log Append-Only
│       ├── BackupService.php               # Enkripsi Cadangan AES-256 & SHA-256
│       ├── DtsenImportService.php          # Parser & Ingestor Berkas DTSEN
│       └── TwoFactorService.php            # Algoritma RFC 6238 TOTP Murni Offline
├── database/
│   ├── migrations/                         # Migrasi Skema Tabel Security & Audit
│   └── seeders/                            # Seeder Akun Default Super Admin & Operator
├── public/
│   ├── css/
│   │   ├── app.css                         # Enterprise Light CSS Design & Universal Reset
│   │   ├── auth.css                        # Styling Khusus Halaman Login Bertahap BSSN
│   │   └── tailwind.min.css                # Tailwind CSS Lokal 100% Offline
│   └── js/                                 # Skrip Interaktif Alpine.js & Utilitas
├── resources/
│   ├── docs/                               # Dokumentasi Teknis, DFD, & ERD
│   └── views/
│       ├── admin/                          # View Backup, Audit Trail, Users, 2FA Setup
│       ├── auth/                           # View Login, Force Reset, 2FA Verification
│       ├── dtsen/                          # View Master Data, QC, KPI, Salary, Audit, Files
│       └── layouts/                        # View Layout Utama & Modal Terintegrasi
├── scratch/
│   ├── fast_duckdb.py                      # Subprocess DuckDB OLAP Engine
│   ├── fast_export.py                      # Subprocess Ekspor Berkecepatan Tinggi
│   ├── fast_import.py                      # Subprocess Ingesti CSV Terfragmentasi
│   └── fast_delete.py                      # Subprocess Pembersihan Data Massal
├── src-dtsen/                              # Folder Penempatan Berkas CSV Masukan
├── src-export/                             # Folder Hasil Ekspor Data Terseleksi
├── README.md                               # Panduan setup dan penggunaan
├── REQUIREMENTS.md                         # Runtime dan dependensi
└── SRS.md                                  # Kebutuhan sistem PADU
```

---

## 📊 Dokumen

- [SRS: kebutuhan fungsional, batas sistem, dan kriteria penerimaan](SRS.md)
- [Kebutuhan runtime dan dependensi](REQUIREMENTS.md)
- Lihat folder `database/migrations/` untuk skema data akun dan aplikasi.

---

## 💻 Kebutuhan Sistem Minimum

| Komponen | Spesifikasi Minimum | Rekomendasi Enterprise |
| :--- | :--- | :--- |
| **Sistem Operasi** | macOS 13+ (Apple Silicon/Intel), Windows 10/11, Linux Ubuntu 22.04+ | macOS terbaru / Windows 11 / Ubuntu 24.04 LTS |
| **Prosesor (CPU)** | Intel Core i3 / AMD Ryzen 3 (Quad Core) | Intel Core i7 / AMD Ryzen 7 (8 Core / 16 Thread) |
| **Memori (RAM)** | 8 GB RAM | 16 GB - 32 GB RAM (DDR4 / DDR5) |
| **Penyimpanan (Disk)** | 5 GB + ukuran dataset dan ruang sementara | SSD dengan ruang yang cukup untuk dataset, database, dan backup |
| **Peramban Web** | Microsoft Edge v110+, Google Chrome v110+, Mozilla Firefox v110+ | Google Chrome / Microsoft Edge versi terbaru |
| **Konektivitas** | Internet untuk setup awal dan pemasangan dependensi | Dapat dijalankan lokal setelah dependensi tersedia |

---

## 📜 Kedaulatan Data & Lisensi

Sistem **PADU v2.0 Enterprise** diserahkan dengan prinsip **Kedaulatan Mandiri Lepas Kunci (*Turnkey Handover*)**:
- **Bebas Lisensi & Biaya Berlangganan (*Zero Subscription Fee*)**: Tidak ada lisensi tahunan, biaya pengguna tambahan, atau *cloud metering*.
- **Tanpa Pintu Belakang (*Zero Backdoor / Telemetry*)**: Tidak ada pengiriman data analitik, jejak pemakaian, atau kunci enkripsi ke pihak pengembang maupun cloud asing.
- **Kedaulatan Penuh Klien**: Hak cipta data, database master, log forensik, dan kode sumber sepenuhnya berada di bawah otoritas Klien.

---
*Pengolah & Analisis Data Terpadu (PADU) v2.0 Enterprise &bull; DTSEN 2026 &bull; Standar Kepatuhan BSSN & UU PDP*
