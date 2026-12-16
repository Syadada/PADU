#!/bin/bash
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$PROJECT_DIR"

say() { printf '\n[PADU] %s\n' "$1"; }
fail() { printf '\n[PADU] %s\n' "$1" >&2; read -r -p 'Tekan Enter untuk menutup launcher...'; exit 1; }

if ! command -v brew >/dev/null 2>&1; then
    fail "Homebrew belum terpasang. Pasang Homebrew dari https://brew.sh, lalu jalankan PADU.command lagi."
fi

if ! command -v php >/dev/null 2>&1; then
    say 'Memasang PHP 8.3 dengan Homebrew...'
    brew install php@8.3 || fail 'Instalasi PHP gagal.'
    export PATH="$(brew --prefix php@8.3)/bin:$(brew --prefix php@8.3)/sbin:$PATH"
fi

if ! command -v python3 >/dev/null 2>&1; then
    say 'Memasang Python dengan Homebrew...'
    brew install python@3.12 || fail 'Instalasi Python gagal.'
fi

if ! command -v composer >/dev/null 2>&1; then
    say 'Memasang Composer dengan Homebrew...'
    brew install composer || fail 'Instalasi Composer gagal.'
fi

php -r 'exit(version_compare(PHP_VERSION, "8.2.0", ">=") ? 0 : 1);' || fail 'PADU memerlukan PHP 8.2 atau lebih baru.'
php -r 'foreach (["ctype","curl","dom","fileinfo","mbstring","openssl","pdo_sqlite","sqlite3","xml","xmlreader","xmlwriter","zip"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Ekstensi PHP belum tersedia: $e\\n"); exit(1); } }' || fail 'Ekstensi PHP wajib belum lengkap. Periksa instalasi PHP Homebrew.'

if [[ ! -x ".venv/bin/python" ]]; then
    say 'Menyiapkan Python virtual environment...'
    python3 -m venv .venv || fail 'Gagal membuat Python virtual environment.'
fi
PYTHON_BIN="$PROJECT_DIR/.venv/bin/python"
say 'Memeriksa dan memasang dependensi Python...'
"$PYTHON_BIN" -m pip install --upgrade pip || fail 'Gagal memperbarui pip.'
"$PYTHON_BIN" -m pip install -r requirements.txt || fail 'Instalasi dependensi Python gagal.'
"$PYTHON_BIN" -c 'import duckdb' || fail 'Modul DuckDB Python belum dapat digunakan.'
export PYTHON_BINARY="$PYTHON_BIN"

FRESH_ENV=0
if [[ ! -f .env ]]; then
    cp .env.example .env
    FRESH_ENV=1
fi

if [[ ! -f vendor/autoload.php ]]; then
    say 'Memasang dependensi Laravel...'
    composer install --no-interaction --prefer-dist || fail 'Instalasi Composer gagal.'
fi

if [[ "$FRESH_ENV" -eq 1 ]] || ! grep -q '^APP_KEY=base64:' .env; then
    say 'Membuat kunci aplikasi lokal...'
    php artisan key:generate --force || fail 'Gagal membuat APP_KEY.'
fi

mkdir -p database
touch database/database.sqlite

say 'Menyiapkan database akun dan sesi (SQLite)...'
php artisan migrate --force || fail 'Migrasi database akun gagal.'
php artisan db:seed --class=UserSeeder --force || fail 'Pembuatan akun awal gagal.'

PORT="${PADU_PORT:-8000}"
if lsof -nP -iTCP:"$PORT" -sTCP:LISTEN >/dev/null 2>&1; then
    fail "Port $PORT sedang digunakan. Jalankan dengan PADU_PORT=8001 ./PADU.command untuk memilih port lain."
fi

say "PADU berjalan di http://127.0.0.1:$PORT — tutup launcher atau tekan Ctrl+C untuk berhenti."
php artisan serve --host=127.0.0.1 --port="$PORT" &
SERVER_PID=$!
trap 'kill "$SERVER_PID" 2>/dev/null || true' EXIT INT TERM

for _ in {1..30}; do
    if curl --silent --fail "http://127.0.0.1:$PORT/login" >/dev/null; then break; fi
    sleep 1
done
open "http://127.0.0.1:$PORT/"
wait "$SERVER_PID"
