<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\BackupService;
use App\Services\BastMetadataQualityService;
use App\Services\TwoFactorService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AdminController extends Controller
{
    /**
     * Dashboard Audit Trail Forensik Digital (BSSN No. 4/2021)
     */
    public function auditLogsIndex(Request $request)
    {
        $query = AuditLog::query()->orderBy('created_at', 'desc');

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = '%' . trim($request->search) . '%';
            $query->where(function ($q) use ($search) {
                $q->where('user_name', 'like', $search)
                  ->where('description', 'like', $search)
                  ->orWhere('ip_address', 'like', $search);
            });
        }

        if ($request->filled('date_start')) {
            $query->whereDate('created_at', '>=', $request->date_start);
        }
        if ($request->filled('date_end')) {
            $query->whereDate('created_at', '<=', $request->date_end);
        }

        $logs = $query->paginate(25)->withQueryString();

        // Statistik Cepat Forensik
        $totalLogsToday = AuditLog::whereDate('created_at', Carbon::today())->count();
        $totalFailedAttempts = AuditLog::whereIn('action', ['AUTH_FAILED', 'AUTH_LOCKOUT', '2FA_FAILED'])->count();
        $totalLockouts = AuditLog::where('action', 'AUTH_LOCKOUT')->count();
        $totalBackups = AuditLog::where('action', 'BACKUP_CREATED')->count();

        $actionTypes = AuditLog::select('action')->distinct()->orderBy('action')->pluck('action');

        return view('admin.audit-logs', compact(
            'logs',
            'totalLogsToday',
            'totalFailedAttempts',
            'totalLockouts',
            'totalBackups',
            'actionTypes'
        ));
    }

    /**
     * Ekspor Berkas Audit Trail ke CSV / TXT untuk Kepatuhan Audit Siber
     */
    public function exportAuditLogs(Request $request)
    {
        $format = $request->get('format', 'csv');
        $query = AuditLog::query()->orderBy('created_at', 'desc');

        if ($request->filled('action')) {
            $query->where('action', $request->action);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('date_start')) {
            $query->whereDate('created_at', '>=', $request->date_start);
        }
        if ($request->filled('date_end')) {
            $query->whereDate('created_at', '<=', $request->date_end);
        }

        $logs = $query->limit(5000)->get();

        AuditLogger::log(
            'AUDIT_LOG_EXPORT',
            "Super Admin mengekspor " . count($logs) . " entri audit trail format {$format}.",
            'SUCCESS'
        );

        $timestamp = date('Ymd_His');
        $fileName = "PADU_Audit_Trail_{$timestamp}.{$format}";

        if ($format === 'txt') {
            $content = "=== REKAMAN AUDIT TRAIL FORENSIK DIGITAL SISTEM INFORMASI PADU v2.0 ===\n"
                     . "Waktu Ekspor : " . date('Y-m-d H:i:s T') . "\n"
                     . "Otoritas     : " . Auth::user()->name . " (" . Auth::user()->email . ")\n"
                     . "Standar      : BSSN No. 4/2021 & UU PDP No. 27/2022\n"
                     . "Total Entri  : " . count($logs) . "\n"
                     . "========================================================================\n\n";

            foreach ($logs as $l) {
                $content .= sprintf(
                    "[%s] [%s] [%s] Aktor: %s (%s) | IP: %s | %s\n",
                    $l->created_at->format('Y-m-d H:i:s'),
                    $l->status,
                    $l->action,
                    $l->user_name ?? 'Anonim',
                    $l->user_role ?? '-',
                    $l->ip_address ?? '-',
                    $l->description
                );
            }

            return response($content, 200, [
                'Content-Type' => 'text/plain; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
            ]);
        }

        // CSV Format
        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$fileName}\"",
        ];

        $callback = function () use ($logs) {
            $file = fopen('php://output', 'w');
            // UTF-8 BOM
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, ['ID', 'Waktu Kejadian', 'Status', 'Aksi Forensik', 'Nama Pengguna', 'Hak Akses / Role', 'IP Address', 'User Agent', 'Keterangan']);

            foreach ($logs as $l) {
                fputcsv($file, [
                    $l->id,
                    $l->created_at->format('Y-m-d H:i:s'),
                    $l->status,
                    $l->action,
                    $l->user_name ?? '-',
                    $l->user_role ?? '-',
                    $l->ip_address ?? '-',
                    $l->user_agent ?? '-',
                    $l->description,
                ]);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Halaman Backup & Proteksi ZIP AES-256
     */
    public function backupIndex()
    {
        $backups = BackupService::listBackups();
        $disasterKey = 'PADU-DR-' . strtoupper(substr(hash('sha256', config('app.key') . 'DISASTER_RECOVERY'), 0, 16));
        return view('admin.backup', compact('backups', 'disasterKey'));
    }

    /**
     * Buat Cadangan Baru Terenkripsi AES-256 dengan Password Sekali Pakai 20 Karakter
     */
    public function createBackup()
    {
        try {
            $result = BackupService::createEncryptedBackup();

            AuditLogger::log(
                'BACKUP_CREATED',
                "Super Admin membuat arsip cadangan terenkripsi AES-256 ({$result['filename']}, {$result['size_formatted']}). Nilai hash SHA-256: {$result['sha256']}",
                'SUCCESS',
                [
                    'filename' => $result['filename'],
                    'sha256' => $result['sha256'],
                    'size' => $result['size_formatted'],
                ]
            );

            return redirect()->route('admin.backup')->with([
                'success' => 'Arsip cadangan data berhasil dibuat dan dilindungi standar enkripsi AES-256 BSSN!',
                'new_backup_password' => $result['password'],
                'new_backup_filename' => $result['filename'],
                'new_backup_sha256' => $result['sha256'],
                'new_backup_size' => $result['size_formatted'],
            ]);
        } catch (\Exception $e) {
            AuditLogger::log(
                'BACKUP_FAILED',
                "Pembuatan arsip cadangan GAGAL: " . $e->getMessage(),
                'FAILED'
            );

            return back()->withErrors(['backup' => 'Gagal membuat arsip backup: ' . $e->getMessage()]);
        }
    }

    /**
     * Unduh Berkas ZIP Cadangan
     */
    public function downloadBackup($filename)
    {
        // Sanitasi nama file mencegah path traversal
        $filename = basename($filename);
        $filepath = storage_path('app/backups/' . $filename);

        if (!file_exists($filepath)) {
            abort(404, 'Berkas cadangan tidak ditemukan.');
        }

        AuditLogger::log(
            'BACKUP_DOWNLOADED',
            "Super Admin mengunduh berkas cadangan terenkripsi '{$filename}'.",
            'SUCCESS'
        );

        return response()->download($filepath, $filename, [
            'Content-Type' => 'application/zip',
        ]);
    }

    /**
     * Manajemen Direktori Pengguna & Operator Staf
     */
    public function usersIndex()
    {
        $users = User::orderBy('role', 'desc')->orderBy('name')->get();
        return view('admin.users', compact('users'));
    }

    /**
     * Tambah Pengguna / Operator Staf Baru oleh Super Administrator
     */
    public function storeUser(Request $request)
    {
        $request->validate([
            'name' => 'required|string|min:3|max:100',
            'email' => 'required|email|unique:users,email',
            'role' => 'required|in:operator,superadmin',
            'password' => [
                'required',
                'string',
                'min:15',
                'confirmed',
                'regex:/^[A-Z]/',
                'regex:/[0-9]/',
                'regex:/[@$!%*#?&\-_+=^~`<>.,:;\/\\|]/',
            ],
        ]);

        $user = User::create([
            'name' => trim($request->name),
            'email' => trim(strtolower($request->email)),
            'role' => $request->role,
            'password' => Hash::make($request->password),
            'first_login' => true,
            'failed_login_attempts' => 0,
            'two_factor_enabled' => false,
        ]);

        \App\Services\AccountProtectionService::backupAccounts();

        AuditLogger::log(
            'USER_CREATED_BY_ADMIN',
            "Super Admin menambahkan akun '{$user->name}' ({$user->email}) dengan hak akses {$user->role}.",
            'SUCCESS',
            ['created_user_id' => $user->id]
        );

        return redirect()->route('admin.users')->with('success', "Pengguna '{$user->name}' berhasil ditambahkan.");
    }

    /**
     * Perbarui Data Pengguna oleh Super Administrator
     */
    public function updateUser(Request $request, $id)
    {
        $user = User::findOrFail($id);

        $request->validate([
            'name' => 'required|string|min:3|max:100',
            'email' => 'required|email|unique:users,email,' . $user->id,
            'role' => 'required|in:operator,superadmin',
        ]);

        $user->name = trim($request->name);
        $user->email = trim(strtolower($request->email));
        if ($user->id !== Auth::id()) {
            $user->role = $request->role;
        }
        $user->save();

        \App\Services\AccountProtectionService::backupAccounts();

        AuditLogger::log(
            'USER_UPDATED_BY_ADMIN',
            "Super Admin memperbarui data pengguna '{$user->name}' ({$user->email}).",
            'SUCCESS',
            ['updated_user_id' => $user->id]
        );

        return redirect()->route('admin.users')->with('success', "Data pengguna '{$user->name}' berhasil diperbarui.");
    }

    /**
     * Hapus Akun Operator Staf oleh Super Administrator
     */
    public function deleteUser($id)
    {
        $user = User::findOrFail($id);

        if ($user->id === Auth::id() || $user->isSuperAdmin()) {
            return back()->with('error', 'Akun Super Administrator atau akun yang sedang digunakan tidak dapat dihapus.');
        }

        $deletedInfo = "{$user->name} ({$user->email})";
        $user->delete();

        \App\Services\AccountProtectionService::backupAccounts();

        AuditLogger::log(
            'USER_DELETED_BY_ADMIN',
            "Super Admin menghapus akun operator '{$deletedInfo}'.",
            'WARNING',
            ['deleted_user_id' => $id]
        );

        return redirect()->route('admin.users')->with('success', "Akun operator '{$deletedInfo}' berhasil dihapus.");
    }

    /**
     * Admin-Assisted Offline Password Reset untuk Staf Operator
     */
    public function resetOperatorPassword(Request $request, $id)
    {
        $user = User::findOrFail($id);

        if ($user->isSuperAdmin() && $user->id !== Auth::id()) {
            abort(403, 'Tidak dapat mereset akun sesama Super Admin.');
        }

        // Buat password acak min. 15 karakter
        $tempPassword = 'PADU-' . Str::random(5) . '!' . rand(100, 999) . strtoupper(Str::random(4));

        $user->password = Hash::make($tempPassword);
        $user->first_login = true; // Paksa ganti password saat login berikutnya
        $user->failed_login_attempts = 0;
        $user->locked_until = null;
        $user->save();

        AuditLogger::log(
            'USER_RESET_BY_ADMIN',
            "Super Admin mereset kata sandi akun '{$user->name}' ({$user->email}). Akun diatur ke mode wajib ubah kata sandi pertama kali.",
            'SUCCESS',
            ['target_user_id' => $user->id]
        );

        return back()->with([
            'success' => "Kata sandi untuk pengguna '{$user->name}' berhasil di-reset!",
            'temp_user_name' => $user->name,
            'temp_user_email' => $user->email,
            'temp_password' => $tempPassword,
        ]);
    }

    /**
     * Buka Kunci Akun yang Terblokir Otomatis (Lockout Release)
     */
    public function unlockUser($id)
    {
        $user = User::findOrFail($id);
        $user->locked_until = null;
        $user->failed_login_attempts = 0;
        $user->save();

        AuditLogger::log(
            'USER_UNLOCKED_BY_ADMIN',
            "Super Admin membuka kunci akun '{$user->name}' ({$user->email}).",
            'SUCCESS',
            ['unlocked_user_id' => $user->id]
        );

        return back()->with('success', "Status blokir pada akun '{$user->name}' berhasil dibuka. Staf kini dapat masuk kembali.");
    }

    /**
     * Tampilkan Konfigurasi 2FA TOTP Super Admin
     */
    public function setupTwoFactorIndex()
    {
        $user = Auth::user();
        
        $secret = session('setup_2fa_secret') ?? TwoFactorService::generateSecret();
        session(['setup_2fa_secret' => $secret]);

        $recoveryKey = session('setup_2fa_recovery_key') ?? TwoFactorService::generateEmergencyRecoveryKey();
        session(['setup_2fa_recovery_key' => $recoveryKey]);

        $otpUri = TwoFactorService::getProvisioningUri('PADU', $user->email, $secret);

        return view('admin.two-factor-setup', compact('user', 'secret', 'recoveryKey', 'otpUri'));
    }

    /**
     * Simpan & Aktifkan 2FA setelah Pengujian Token Berhasil
     */
    public function enableTwoFactor(Request $request)
    {
        $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $user = Auth::user();
        $throttleKey = '2fa-setup:' . $user->id . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return back()->withErrors([
                'code' => 'Terlalu banyak percobaan kode. Coba lagi dalam ' . RateLimiter::availableIn($throttleKey) . ' detik.',
            ]);
        }
        $secret = session('setup_2fa_secret');
        $recoveryKey = session('setup_2fa_recovery_key');

        if (!$secret || !$recoveryKey) {
            return back()->withErrors(['code' => 'Sesi setup 2FA telah kedaluwarsa. Silakan refresh halaman.']);
        }

        $isValid = TwoFactorService::verifyCode($secret, $request->code);

        if (!$isValid) {
            RateLimiter::hit($throttleKey, 300);
            return back()->withErrors([
                'code' => 'Kode token 6 digit salah. Pastikan jam di ponsel dan komputer Anda sinkron.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        $user->two_factor_secret = $secret;
        $user->two_factor_recovery_hash = Hash::make($recoveryKey);
        $user->two_factor_enabled = true;
        $user->save();

        session()->forget(['setup_2fa_secret', 'setup_2fa_recovery_key']);

        AuditLogger::log(
            'TWO_FACTOR_ENABLED',
            "Super Admin '{$user->name}' berhasil mengaktifkan autentikasi dua faktor (2FA TOTP RFC 6238) dan mencetak lembar kunci fisik.",
            'SUCCESS'
        );

        return redirect()->route('admin.two-factor')->with('success', 'Autentikasi Dua Faktor (2FA HP Cerdas Offline) BERHASIL DIAKTIFKAN!');
    }

    /**
     * Nonaktifkan 2FA dengan Konfirmasi Kata Sandi
     */
    public function disableTwoFactor(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
        ]);

        $user = Auth::user();

        if (!Hash::check($request->current_password, $user->password)) {
            return back()->withErrors(['current_password' => 'Kata sandi akun yang Anda masukkan salah.']);
        }

        $user->two_factor_enabled = false;
        $user->two_factor_secret = null;
        $user->two_factor_recovery_hash = null;
        $user->save();

        AuditLogger::log(
            'TWO_FACTOR_DISABLED',
            "Super Admin '{$user->name}' menonaktifkan fitur 2FA.",
            'WARNING'
        );

        return redirect()->route('admin.two-factor')->with('warning', 'Autentikasi Dua Faktor (2FA) telah dinonaktifkan.');
    }

    /**
     * Halaman Manajemen Aturan Kualitas & Training BAST Metadata DTSEN
     * Khusus Hak Akses: Super Administrator
     */
    public function metadataIndex(Request $request)
    {
        $metadataCatalog = \App\Services\OfficialMetadataCatalog::all();
        $versionInfo = BastMetadataQualityService::getVersionInfo();
        $activeRules = BastMetadataQualityService::getActiveRules();

        $keluargaVars = $activeRules['datasets']['keluarga']['variables'] ?? [];
        $anggotaVars = $activeRules['datasets']['anggota_keluarga']['variables'] ?? [];
        $extraVars = $activeRules['datasets']['variabel_tambahan']['variables'] ?? [];

        // Auto-learned registry labels may only contain the raw column code.
        // Resolve those against official catalogs so the metadata page shows
        // a readable name while retaining the raw code as a stable reference.
        $enrichMetadataVariables = static function (array $variables): array {
            foreach ($variables as &$variable) {
                if (!is_array($variable)) continue;
                $key = (string)($variable['key'] ?? $variable['code'] ?? '');
                if ($key === '') continue;
                $variable['key'] = $key;
                $variable['datatype'] = trim((string)($variable['datatype'] ?? '')) ?: 'Belum ditentukan';
                $variable['definition'] = (string)($variable['definition'] ?? '');

                $resolvedLabel = \App\Services\MetadataTranslatorService::getVariableLabel($key);
                $existingLabel = trim((string)($variable['label'] ?? ''));
                $existingLabelIsGeneric = in_array(strtolower($existingLabel), [
                    'variabel belum dipetakan', 'kolom belum dipetakan', 'belum dipetakan'
                ], true);
                $existingLabelIsUseful = $existingLabel !== ''
                    && !$existingLabelIsGeneric
                    && !preg_match('/^[a-z]{1,6}[0-9]{2,}[a-z0-9_]*$/i', $existingLabel)
                    && strcasecmp($existingLabel, $key) !== 0;
                $preferMappedMetadata = ($variable['source'] ?? '') === 'dataset_auto_learned';
                $label = $preferMappedMetadata
                    ? ($resolvedLabel ?? ($existingLabelIsUseful ? $existingLabel : ''))
                    : ($existingLabelIsUseful ? $existingLabel : ($resolvedLabel ?? $existingLabel));
                $label = preg_replace('/^' . preg_quote(strtoupper($key), '/') . '\\s*[-–:]\\s*/i', '', $label);
                $label = preg_replace('/\\s*\\(' . preg_quote(strtoupper($key), '/') . '\\)\\s*$/i', '', $label);
                if ($label === '' || preg_match('/^[a-z]{1,6}[0-9]{2,}[a-z0-9_]*$/i', $label)) {
                    $label = 'Variabel belum dipetakan';
                }
                $variable['label'] = $label . ' (' . strtoupper($key) . ')';
                $variable['code_list'] = [];
                foreach ($variable['rules']['allowed_codes'] ?? [] as $option) {
                    if (isset($option['code'], $option['label'])) {
                        $variable['code_list'][(string)$option['code']] = (string)$option['label'];
                    }
                }
            }
            unset($variable);
            return $variables;
        };
        $keluargaVars = $enrichMetadataVariables($keluargaVars);
        $anggotaVars = $enrichMetadataVariables($anggotaVars);
        $extraVars = $enrichMetadataVariables($extraVars);

        $filterDataset = $request->input('dataset', 'all');
        $search = strtolower(trim((string)$request->input('search', '')));

        $displayedVars = [];
        if ($filterDataset === 'keluarga') {
            $displayedVars = $keluargaVars;
        } elseif ($filterDataset === 'anggota') {
            $displayedVars = $anggotaVars;
        } elseif ($filterDataset === 'extra') {
            $displayedVars = $extraVars;
        } else {
            $displayedVars = array_merge(
                array_map(fn($v) => array_merge($v, ['group' => 'Keluarga']), $keluargaVars),
                array_map(fn($v) => array_merge($v, ['group' => 'Anggota Keluarga']), $anggotaVars),
                array_map(fn($v) => array_merge($v, ['group' => 'Baru Terlatih']), $extraVars)
            );
        }

        if (!empty($search)) {
            $displayedVars = array_values(array_filter($displayedVars, function($v) use ($search) {
                return str_contains(strtolower($v['key'] ?? ''), $search)
                    || str_contains(strtolower($v['label'] ?? ''), $search)
                    || str_contains(strtolower($v['datatype'] ?? ''), $search)
                    || str_contains(strtolower($v['definition'] ?? ''), $search);
            }));
        }

        return view('admin.metadata', compact(
            'versionInfo',
            'activeRules',
            'keluargaVars',
            'anggotaVars',
            'extraVars',
            'displayedVars',
            'filterDataset',
            'search'
        ) + ['metadataCatalog' => $metadataCatalog]);
    }

    /**
     * Proses Ingesti & Training Versi BAST Metadata Terbaru
     */
    public function trainMetadata(Request $request)
    {
        $request->validate([
            'metadata_file' => 'required|file|max:51200',
            'version_note' => 'nullable|string|max:100',
            'catalog_name' => 'nullable|string|max:120',
            'catalog_category' => 'nullable|string|max:80',
            'catalog_year' => 'nullable|string|max:12',
        ], [
            'metadata_file.uploaded' => 'Unggahan metadata gagal. Periksa batas upload PHP dan ruang penyimpanan sementara.',
            'metadata_file.max' => 'Berkas metadata maksimal 50 MB.',
            'metadata_file.required' => 'Pilih berkas metadata yang akan dilatih.',
            'metadata_file.file' => 'Berkas metadata tidak dapat dibaca sebagai unggahan.',
        ]);

        try {
            $user = Auth::user();
            $file = $request->file('metadata_file');
            $originalName = $file->getClientOriginalName();
            $catalogName = trim((string) $request->input('catalog_name')) ?: $originalName;
            $category = trim((string) $request->input('catalog_category')) ?: $originalName;
            $customVersion = trim((string) $request->input('version_note')) ?: $catalogName;

            $result = BastMetadataQualityService::trainFromUploadedExcel($file, $customVersion);

            if (!$result['success']) {
                return back()->with('error', $result['message']);
            }

            \App\Services\OfficialMetadataCatalog::archive($catalogName, $category, trim((string)$request->input('catalog_year')) ?: date('Y'), $originalName, $result['rules'], $result['archived_file']);
            \App\Services\MetadataTranslatorService::clearCache();

            AuditLogger::log(
                'METADATA_RULES_TRAINED',
                "Super Admin '{$user->name}' berhasil melatih metadata {$catalogName}. Total: {$result['total_variables']} variabel.",
                'SUCCESS'
            );

            $message = "Metadata {$catalogName} berhasil dilatih dan diaktifkan ({$result['total_variables']} variabel).";
            if (!empty($result['rules']['training_warnings'])) {
                $message .= ' Perlu diperiksa. ' . implode(' ', $result['rules']['training_warnings']);
            }
            return redirect()->route('admin.metadata')->with('success', $message);
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal memproses berkas metadata: ' . $e->getMessage());
        }
    }

    public function saveMetadataCatalog(Request $request)
    {
        $data=$request->validate(['active_ids'=>'nullable|array','active_ids.*'=>'string']);
        \App\Services\OfficialMetadataCatalog::activate($data['active_ids'] ?? []);
        \App\Services\MetadataTranslatorService::clearCache();
        return back()->with('success','Katalog metadata diperbarui; kamus terpilih aktif untuk penerjemahan label.');
    }

    public function updateMetadataCatalog(Request $request, string $id)
    {
        $data=$request->validate(['name'=>'required|string|max:120','category'=>'required|string|max:80','year'=>'required|string|max:12']);
        \App\Services\OfficialMetadataCatalog::update($id,$data['name'],$data['category'],$data['year']);
        return back()->with('success','Metadata kamus diperbarui.');
    }

    /**
     * Pindai & Pelajari Otomatis Variabel Baru dari Dataset Aktif (DuckDB)
     */
    public function checkMetadataDataset(Request $request)
    {
        try {
            $result = BastMetadataQualityService::checkActiveDataset();
            if (!$result['success']) return back()->with('error', $result['message']);
            return back()->with('success', "Pemeriksaan selesai. {$result['checked_columns']} kolom diperiksa, {$result['rows_with_metadata_issues']} baris memiliki temuan metadata.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Pemeriksaan metadata gagal. ' . $e->getMessage());
        }
    }

    public function scanActiveDataset(Request $request)
    {
        try {
            $user = Auth::user();
            $result = BastMetadataQualityService::scanAndLearnFromActiveDataset();

            if (!$result['success']) {
                return back()->with('error', $result['message']);
            }

            AuditLogger::log(
                'METADATA_AUTOSCAN_COMPLETED',
                "Super Admin '{$user->name}' menjalankan auto-scan dataset aktif. Variabel baru: {$result['total_variables']}.",
                'SUCCESS'
            );

            return redirect()->route('admin.metadata')->with('success', "Pemindaian selesai. Ditemukan {$result['total_variables']} variabel baru untuk ditinjau.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Gagal memindai dataset aktif: ' . $e->getMessage());
        }
    }

    /**
     * Simulasi Uji Data Quality Check secara Realtime (AJAX Playground)
     */
    public function simulateQualityCheck(Request $request)
    {
        $payload = $request->except(['_token']);
        $evaluation = BastMetadataQualityService::evaluateRow($payload);

        $parsedIssues = [];
        $criticalCount = 0;
        $warningCount = 0;

        foreach ($evaluation['issues'] as $rawIssue) {
            $isCrit = str_contains($rawIssue, '[CRITICAL]');
            if ($isCrit) {
                $criticalCount++;
            } else {
                $warningCount++;
            }

            $field = 'Field Data';
            if (preg_match("/(NIK|Nama|Desil|Usia|variabel '[^']+')/i", $rawIssue, $m)) {
                $field = str_replace("'", "", $m[1]);
            }

            $parsedIssues[] = [
                'level' => $isCrit ? 'CRITICAL' : 'WARNING',
                'message' => trim(preg_replace('/^\[(CRITICAL|WARNING)\]\s*/', '', $rawIssue)),
                'field' => $field
            ];
        }

        $evaluation['valid'] = $evaluation['is_valid'];
        $evaluation['status_label'] = $evaluation['status'];
        $evaluation['checked_count'] = $evaluation['total_tested'];
        $evaluation['critical_count'] = $criticalCount;
        $evaluation['warning_count'] = $warningCount;
        $evaluation['issues'] = $parsedIssues;

        return response()->json([
            'success' => true,
            'evaluation' => $evaluation
        ]);
    }
}
