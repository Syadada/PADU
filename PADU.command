#!/bin/bash
set -euo pipefail

PROJECT_DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$PROJECT_DIR"

say() { printf '\n[PADU] %s\n' "$1"; }
fail() { printf '\n[PADU] %s\n' "$1" >&2; read -r -p 'Tekan Enter untuk menutup launcher...'; exit 1; }

check_git_updates() {
    [[ "${PADU_SKIP_AUTO_UPDATE:-0}" == "1" ]] && return 0
    [[ -e "$PROJECT_DIR/.git" ]] || return 0
    command -v git >/dev/null 2>&1 || { say 'Git tidak tersedia; pemeriksaan update dilewati.'; return 0; }

    local upstream status counts behind ahead before after backup rel line code path safe_status
    upstream="$(git rev-parse --abbrev-ref --symbolic-full-name '@{u}' 2>/dev/null || true)"
    [[ -n "$upstream" ]] || { say 'Branch ini belum memiliki upstream Git; pemeriksaan update dilewati.'; return 0; }

    say "Memeriksa update dari $upstream..."
    if ! GIT_TERMINAL_PROMPT=0 git -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=15 fetch --quiet; then
        say 'Tidak dapat memeriksa update sekarang. PADU akan dijalankan dengan versi lokal.'
        return 0
    fi

    counts="$(git rev-list --left-right --count "HEAD...$upstream" 2>/dev/null || true)"
    read -r _ behind <<< "$counts"
    [[ "${behind:-0}" =~ ^[0-9]+$ ]] || behind=0
    (( behind > 0 )) || { say 'PADU sudah memakai versi terbaru.'; return 0; }

    status="$(git status --porcelain --untracked-files=normal)"
    backup="$(mktemp -d "${TMPDIR:-/tmp}/padu-update.XXXXXX")" || { say 'Tidak dapat menyiapkan cadangan file lokal; update dilewati.'; return 0; }
    local protected_paths=(
        'database/accounts_vault.json'
        'database/device_lock.json'
        'database/dataset_hashes.json'
        'storage/app/bast_metadata/active_rules.json'
        'storage/app/bast_metadata/learned_variables_log.json'
        'storage/app/bast_metadata/semantic_synonyms.json'
        'storage/app/bast_metadata/variable_registry.json'
    )
    local always_paths=('database/accounts_vault.json' 'database/device_lock.json')
    local preserve_paths=() reset_paths=() missing_paths=()

    while IFS= read -r line; do
        [[ -z "$line" ]] && continue
        code="${line:0:2}"
        path="${line:3}"
        path="${path#\"}"; path="${path%\"}"
        safe_status=0
        [[ "$code" == ' M' || "$code" == ' D' ]] || { rm -rf "$backup"; say 'Update tersedia, tetapi ada perubahan kode lokal. Update otomatis dilewati.'; return 0; }
        for rel in "${protected_paths[@]}"; do [[ "$path" == "$rel" ]] && safe_status=1; done
        [[ "$safe_status" == 1 ]] || { rm -rf "$backup"; say 'Update tersedia, tetapi ada perubahan lokal di luar metadata data. Update otomatis dilewati.'; return 0; }
        reset_paths+=("$path")
    done <<< "$status"

    for rel in "${always_paths[@]}"; do
        if [[ -f "$PROJECT_DIR/$rel" ]]; then
            mkdir -p "$backup/$(dirname "$rel")"
            cp -p "$PROJECT_DIR/$rel" "$backup/$rel" || { rm -rf "$backup"; say 'Cadangan file akun lokal gagal; update dilewati.'; return 0; }
            preserve_paths+=("$rel")
        fi
    done

    for rel in "${reset_paths[@]}"; do
        safe_status="$(git status --porcelain -- "$rel")"
        [[ -z "$safe_status" ]] && continue
        if [[ -f "$PROJECT_DIR/$rel" ]]; then
            mkdir -p "$backup/$(dirname "$rel")"
            cp -p "$PROJECT_DIR/$rel" "$backup/$rel" || { rm -rf "$backup"; say 'Cadangan metadata lokal gagal; update dilewati.'; return 0; }
            preserve_paths+=("$rel")
        else
            missing_paths+=("$rel")
        fi
    done

    if ((${#reset_paths[@]} > 0)); then
        git checkout -- "${reset_paths[@]}" || { rm -rf "$backup"; say 'Metadata lokal tidak dapat diamankan; update dilewati.'; return 0; }
    fi

    before="$(git rev-parse HEAD)"
    if GIT_TERMINAL_PROMPT=0 git -c credential.interactive=never pull --ff-only --quiet; then
        for rel in "${preserve_paths[@]}"; do
            mkdir -p "$PROJECT_DIR/$(dirname "$rel")"
            cp -p "$backup/$rel" "$PROJECT_DIR/$rel"
        done
        after="$(git rev-parse HEAD)"
        rm -rf "$backup"
        if [[ "$before" != "$after" ]]; then
            say 'Update berhasil diunduh. Launcher dimulai ulang dengan versi terbaru...'
            exec env PADU_SKIP_AUTO_UPDATE=1 "$PROJECT_DIR/PADU.command"
        fi
    else
        for rel in "${preserve_paths[@]}"; do
            mkdir -p "$PROJECT_DIR/$(dirname "$rel")"
            cp -p "$backup/$rel" "$PROJECT_DIR/$rel"
        done
        rm -rf "$backup"
        say 'Update otomatis gagal; PADU akan tetap dijalankan dengan versi lokal.'
    fi
    for rel in "${missing_paths[@]}"; do
        [[ -f "$PROJECT_DIR/$rel" ]] && rm -f "$PROJECT_DIR/$rel"
    done
}

check_git_updates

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
