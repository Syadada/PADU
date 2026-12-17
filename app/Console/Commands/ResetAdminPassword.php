<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AccountProtectionService;
use App\Services\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class ResetAdminPassword extends Command
{
    protected $signature = 'padu:reset-admin-password {email? : Email akun superadmin} {--disable-2fa : Nonaktifkan 2FA juga jika perangkat autentikator dan recovery key tidak tersedia}';

    protected $description = 'Pulihkan sandi superadmin secara lokal tanpa menghapus dataset';

    public function handle(): int
    {
        if (!Schema::hasTable('users')) {
            $this->error('Tabel akun belum tersedia. Jalankan migrasi aplikasi terlebih dahulu.');
            return self::FAILURE;
        }

        $admins = User::query()->where('role', 'superadmin')->orderBy('email')->get();
        if ($admins->isEmpty()) {
            $this->error('Tidak ada akun superadmin. Jika ini instalasi baru, buka /setup dari komputer lokal.');
            return self::FAILURE;
        }

        $email = trim((string) $this->argument('email'));
        if ($email === '' && $admins->count() === 1) {
            $admin = $admins->first();
        } elseif ($email !== '') {
            $admin = $admins->firstWhere('email', strtolower($email));
        } else {
            $admin = $admins->firstWhere('email', $this->choice('Pilih akun superadmin', $admins->pluck('email')->all()));
        }

        if (!$admin) {
            $this->error('Email tersebut bukan akun superadmin yang terdaftar.');
            return self::FAILURE;
        }

        if (!$this->confirm("Reset sandi akun {$admin->email}? Dataset tidak akan diubah.", false)) {
            $this->info('Reset dibatalkan.');
            return self::SUCCESS;
        }

        if ($this->option('disable-2fa') && $admin->two_factor_enabled
            && !$this->confirm('Ini akan menonaktifkan 2FA akun. Lanjutkan?', false)) {
            $this->info('Reset dibatalkan.');
            return self::SUCCESS;
        }

        do {
            $password = $this->secret('Masukkan sandi baru (min. 15 karakter, kapital, huruf kecil, angka, simbol)');
            $confirmation = $this->secret('Ulangi sandi baru');
            $validator = Validator::make([
                'password' => $password,
                'password_confirmation' => $confirmation,
            ], [
                'password' => [
                    'required', 'string', 'min:15', 'confirmed',
                    'regex:/^[A-Z]/', 'regex:/[a-z]/', 'regex:/[0-9]/',
                    'regex:/[@$!%*#?&\\-_+=^~`<>.,:;\\/\\\\|]/',
                ],
            ]);

            if ($validator->fails()) {
                $this->error($validator->errors()->first('password'));
            }
        } while ($validator->fails());

        $admin->password = Hash::make($password);
        $admin->password_changed_at = now();
        $admin->first_login = false;
        $admin->failed_login_attempts = 0;
        $admin->locked_until = null;
        if ($this->option('disable-2fa')) {
            $admin->two_factor_enabled = false;
            $admin->two_factor_secret = null;
            $admin->two_factor_recovery_hash = null;
        }
        $admin->save();

        AccountProtectionService::backupAccounts();
        AuditLogger::log(
            $this->option('disable-2fa') ? 'ADMIN_PASSWORD_AND_2FA_RECOVERED' : 'ADMIN_PASSWORD_RECOVERED',
            "Pemulihan akun superadmin '{$admin->email}' dijalankan dari konsol lokal. Dataset tetap utuh.",
            $this->option('disable-2fa') ? 'WARNING' : 'SUCCESS',
            [],
            $admin->id,
            $admin->name,
            $admin->role
        );

        $this->info('Sandi superadmin berhasil diubah. Dataset tetap tersimpan.');
        if ($admin->two_factor_enabled) {
            $this->line('2FA tetap aktif; gunakan kode authenticator atau recovery key saat login.');
        }

        return self::SUCCESS;
    }
}
