<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\TwoFactorService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\DB;

class AuthController extends Controller
{
    /**
     * Tampilkan Halaman Login Bertahap (Email-First)
     */
    public function showLogin()
    {
        if (Auth::check()) {
            return redirect()->route('dtsen.index');
        }
        if (!User::query()->exists()) {
            return redirect()->route('auth.setup');
        }

        return view('auth.login');
    }

    /**
     * First-run administrator setup is restricted to the local machine and is
     * permanently disabled after the first account is created.
     */
    public function showInitialSetup(Request $request)
    {
        abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);
        if (User::query()->exists()) {
            return redirect()->route('login');
        }

        return view('auth.setup');
    }

    public function createInitialAdmin(Request $request)
    {
        abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);
        if (User::query()->exists()) {
            return redirect()->route('login');
        }

        $validated = $request->validate([
            'name' => 'required|string|min:3|max:100',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => [
                'required', 'string', 'min:15', 'confirmed',
                'regex:/^[A-Z]/', 'regex:/[a-z]/', 'regex:/[0-9]/',
                'regex:/[@$!%*#?&\-_+=^~`<>.,:;\/\\|]/',
            ],
        ]);

        $user = DB::transaction(function () use ($validated) {
            if (User::query()->lockForUpdate()->exists()) {
                return null;
            }
            return User::create([
                'name' => trim($validated['name']),
                'email' => strtolower(trim($validated['email'])),
                'password' => Hash::make($validated['password']),
                'role' => 'superadmin',
                'first_login' => false,
                'failed_login_attempts' => 0,
                'two_factor_enabled' => false,
            ]);
        });

        if (!$user) {
            return redirect()->route('login')->with('warning', 'Akun admin awal sudah dibuat. Silakan masuk.');
        }

        Auth::login($user);
        $request->session()->regenerate();
        session(['padu_last_activity_time' => time()]);
        AuditLogger::log('INITIAL_ADMIN_CREATED', "Administrator awal '{$user->email}' berhasil dibuat.", 'SUCCESS');

        return redirect()->route('dtsen.index')->with('success', 'Akun administrator berhasil dibuat. Anda dapat mengaktifkan 2FA kapan saja dari menu profil akun.');
    }

    /**
     * Langkah 1: Cek Status Surel & Deteksi Role / Status Kunci Akun (AJAX / Form)
     */
    public function checkEmail(Request $request)
    {
        if (!User::query()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Akun administrator belum dibuat. Selesaikan penyiapan awal PADU.',
                'setup_url' => route('auth.setup'),
            ], 409);
        }

        $request->validate([
            'email' => 'required|email',
        ]);

        $email = trim(strtolower($request->email));
        $user = User::where('email', $email)->first();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Alamat surel tidak terdaftar dalam direktori pengguna PADU Enterprise.',
            ], 404);
        }

        if ($user->isLocked()) {
            $remaining = $user->remainingLockoutSeconds();
            $minutes = max(1, (int)ceil($remaining / 60));
            return response()->json([
                'success' => false,
                'locked' => true,
                'remaining' => $remaining,
                'message' => "⚠️ Akun terkunci sementara selama {$minutes} menit akibat 5 kali kegagalan autentikasi berturut-turut (Standar BSSN No. 4/2021).",
            ], 423);
        }

        return response()->json([
            'success' => true,
            'email' => $user->email,
            'name' => $user->name,
            'role' => $user->role,
            'role_label' => $user->isSuperAdmin() ? 'Super Administrator (Pimpinan)' : 'Operator Data Staf',
            'two_factor_enabled' => (bool)$user->two_factor_enabled,
        ]);
    }

    /**
     * Langkah 2: Proses Autentikasi Kata Sandi & Penegakan Kebijakan Lockout
     */
    public function processLogin(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = trim(strtolower($request->email));
        $user = User::where('email', $email)->first();

        if (!$user) {
            if (!User::query()->exists()) {
                return redirect()->route('auth.setup');
            }
            return back()->withInput()->withErrors([
                'email' => 'Alamat surel tidak terdaftar dalam direktori sistem.',
            ]);
        }

        // 1. Cek apakah akun sedang terkunci
        if ($user->isLocked()) {
            $remaining = $user->remainingLockoutSeconds();
            $minutes = max(1, (int)ceil($remaining / 60));
            return back()->withInput()->withErrors([
                'password' => "⚠️ Akun Anda terkunci sementara selama {$minutes} menit karena 5 kali percobaan gagal berturut-turut. Tunggu sampai masa kunci berakhir atau hubungi Super Administrator.",
            ]);
        }

        // 2. Verifikasi Kata Sandi
        if (!Hash::check($request->password, $user->password)) {
            $user->increment('failed_login_attempts');

            if ($user->failed_login_attempts >= 5) {
                $user->locked_until = Carbon::now()->addMinutes(15);
                $user->save();

                AuditLogger::log(
                    'AUTH_LOCKOUT',
                    "Akun '{$user->name}' ({$user->email}) TERKUNCI OTOMATIS selama 15 menit setelah 5 kali percobaan kata sandi gagal.",
                    'WARNING',
                    ['attempts' => 5],
                    $user->id,
                    $user->name,
                    $user->role
                );

                return back()->withInput()->withErrors([
                    'password' => '⚠️ Anda telah salah memasukkan kata sandi sebanyak 5 kali. Akun terkunci selama 15 menit. Tunggu sampai masa kunci berakhir atau hubungi Super Administrator.',
                ]);
            }

            $user->save();
            $sisa = 5 - $user->failed_login_attempts;

            AuditLogger::log(
                'AUTH_FAILED',
                "Percobaan login gagal untuk '{$user->name}' ({$user->email}). Upaya gagal: {$user->failed_login_attempts}/5.",
                'FAILED',
                ['attempts' => $user->failed_login_attempts, 'remaining' => $sisa],
                $user->id,
                $user->name,
                $user->role
            );

            return back()->withInput()->withErrors([
                'password' => "Kata sandi yang Anda masukkan salah. Percobaan gagal: {$user->failed_login_attempts}/5." . ($user->failed_login_attempts >= 3 ? " Sisa percobaan: {$sisa} kali; setelah itu akun terkunci 15 menit." : " Sisa kesempatan: {$sisa} kali."),
            ]);
        }

        // Kata sandi benar -> Reset percobaan gagal
        $user->failed_login_attempts = 0;
        $user->locked_until = null;
        $user->save();

        // 3. Cek apakah Super Admin dengan 2FA Aktif
        if ($user->isSuperAdmin() && $user->two_factor_enabled && $user->two_factor_secret) {
            session(['2fa_pending_user_id' => $user->id]);
            return redirect()->route('auth.two-factor')->with('info', 'Masukkan kode verifikasi 6 digit dari aplikasi autentikator di ponsel cerdas Anda.');
        }

        // 4. Login Sesi Pengguna
        Auth::login($user);
        $request->session()->regenerate();
        session(['padu_last_activity_time' => time()]);

        AuditLogger::log(
            'AUTH_LOGIN',
            "Pengguna '{$user->name}' [{$user->role}] berhasil masuk ke sistem.",
            'SUCCESS'
        );

        // Jika akun ditandai first_login, arahkan ke form ganti sandi
        if ($user->first_login) {
            return redirect()->route('auth.force-reset')->with('warning', '⚠️ Sesuai kebijakan BSSN, Anda diwajibkan mengganti kata sandi awal dengan kata sandi baru (minimal 15 karakter) sebelum dapat melanjutkan.');
        }

        return redirect()->route('dtsen.index')->with('success', "Selamat datang kembali, {$user->name}!");
    }

    /**
     * Tampilkan Halaman Input 2FA TOTP (Khusus Super Admin)
     */
    public function showTwoFactor()
    {
        $userId = session('2fa_pending_user_id');
        if (!$userId) {
            return redirect()->route('login');
        }

        $user = User::find($userId);
        if (!$user) {
            return redirect()->route('login');
        }

        return view('auth.two-factor', compact('user'));
    }

    /**
     * Verifikasi Kode 6-Digit TOTP
     */
    public function verifyTwoFactor(Request $request)
    {
        $request->validate([
            'code' => 'required|string|size:6',
        ]);

        $userId = session('2fa_pending_user_id');
        if (!$userId) {
            return redirect()->route('login');
        }

        $user = User::findOrFail($userId);
        $throttleKey = '2fa-code:' . $user->id . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            return back()->withErrors([
                'code' => 'Terlalu banyak percobaan kode. Coba lagi dalam ' . RateLimiter::availableIn($throttleKey) . ' detik.',
            ]);
        }

        $isValid = TwoFactorService::verifyCode($user->two_factor_secret, $request->code);

        if (!$isValid) {
            RateLimiter::hit($throttleKey, 300);
            AuditLogger::log(
                '2FA_FAILED',
                "Kode 2FA TOTP salah untuk akun '{$user->name}'.",
                'FAILED',
                [],
                $user->id,
                $user->name,
                $user->role
            );

            return back()->withErrors([
                'code' => 'Kode autentikasi 6 digit tidak valid atau sudah kedaluwarsa. Pastikan jam pada perangkat Anda tepat.',
            ]);
        }

        RateLimiter::clear($throttleKey);
        session()->forget('2fa_pending_user_id');
        Auth::login($user);
        $request->session()->regenerate();
        session(['padu_last_activity_time' => time()]);

        AuditLogger::log(
            '2FA_SUCCESS',
            "Pengguna '{$user->name}' berhasil melewati verifikasi 2FA HP Offline.",
            'SUCCESS'
        );

        if ($user->first_login) {
            return redirect()->route('auth.force-reset')->with('warning', '⚠️ Harap perbarui kata sandi awal Anda dengan kata sandi baru (minimal 15 karakter).');
        }

        return redirect()->route('dtsen.index')->with('success', "Verifikasi 2FA berhasil! Selamat datang, {$user->name}.");
    }

    /**
     * Verifikasi Master Recovery Key Fisik (Brankas Pimpinan)
     */
    public function verifyEmergencyRecovery(Request $request)
    {
        $request->validate([
            'recovery_key' => 'required|string',
        ]);

        $userId = session('2fa_pending_user_id');
        if (!$userId) {
            return redirect()->route('login');
        }

        $user = User::findOrFail($userId);
        $recoveryThrottleKey = '2fa-recovery:' . $user->id . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($recoveryThrottleKey, 5)) {
            return back()->withErrors([
                'recovery_key' => 'Terlalu banyak percobaan kunci pemulihan. Coba lagi dalam ' . RateLimiter::availableIn($recoveryThrottleKey) . ' detik.',
            ]);
        }
        $enteredKey = strtoupper(trim($request->recovery_key));

        if (!$user->two_factor_recovery_hash || !Hash::check($enteredKey, $user->two_factor_recovery_hash)) {
            RateLimiter::hit($recoveryThrottleKey, 900);
            AuditLogger::log(
                '2FA_RECOVERY_FAILED',
                "Upaya penggunaan Master Recovery Key fisik GAGAL untuk akun '{$user->name}'.",
                'FAILED',
                [],
                $user->id,
                $user->name,
                $user->role
            );

            return back()->withErrors([
                'recovery_key' => 'Kunci Pemulihan Darurat (Master Recovery Key) fisik tidak cocok.',
            ]);
        }

        RateLimiter::clear($recoveryThrottleKey);
        // HANGUSKAN 2FA LAMA (AUTO-REVOKE)
        $user->two_factor_enabled = false;
        $user->two_factor_secret = null;
        $user->two_factor_recovery_hash = null;
        $user->save();

        session()->forget('2fa_pending_user_id');
        Auth::login($user);
        $request->session()->regenerate();
        session(['padu_last_activity_time' => time()]);

        AuditLogger::log(
            '2FA_REVOKED_BY_RECOVERY',
            "PERINGATAN FORENSIK: Master Recovery Key Fisik digunakan untuk akun '{$user->name}'. Perangkat 2FA lama resmi dihanguskan (Auto-Revoke).",
            'WARNING'
        );

        return redirect()->route('admin.two-factor')->with('warning', '⚠️ Kunci Pemulihan Darurat berhasil diterima! Perangkat 2FA lama telah dinonaktifkan. Segera daftarkan kembali aplikasi autentikator di ponsel cerdas Anda.');
    }

    /**
     * Tampilkan Halaman Wajib Ubah Sandi (Force Reset Min. 15 Karakter)
     */
    public function showForceResetPassword()
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();
        return view('auth.force-reset', compact('user'));
    }

    /**
     * Proses Perubahan Sandi Wajib Pertama Kali
     */
    public function processForceResetPassword(Request $request)
    {
        $user = Auth::user();

        $request->validate([
            'name' => 'required|string|min:3|max:100',
            'password' => [
                'required',
                'string',
                'min:15',
                'confirmed',
                'regex:/^[A-Z]/',                     // Huruf besar di awal (Capital di awal)
                'regex:/[0-9]/',                     // Mengandung angka
                'regex:/[@$!%*#?&\-_+=^~`<>.,:;\/\\|]/', // Mengandung karakter spesial
            ],
        ], [
            'name.required' => 'Nama pengguna/administrator wajib diisi.',
            'name.min' => 'Nama minimal terdiri dari 3 karakter.',
            'password.min' => 'Kata sandi baru harus memiliki panjang minimal 15 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok dengan kata sandi baru.',
            'password.regex' => 'Kata sandi harus diawali huruf kapital (Capital di awal), mengandung angka, dan karakter khusus/simbol.',
        ]);

        if (Hash::check($request->password, $user->password)) {
            return back()->withErrors([
                'password' => 'Kata sandi baru harus berbeda dari kata sandi saat ini.',
            ]);
        }

        $oldName = $user->name;
        $user->name = trim($request->name);
        $user->password = Hash::make($request->password);
        $user->first_login = false;
        $user->password_changed_at = Carbon::now();
        $user->save();

        // Cadangkan perubahan nama dan sandi baru ke brankas
        \App\Services\AccountProtectionService::backupAccounts();

        AuditLogger::log(
            'PASSWORD_RESET_SUCCESS',
            "Pengguna '{$user->name}' (sebelumnya '{$oldName}') berhasil memperbarui nama akun dan kata sandi baru.",
            'SUCCESS'
        );

        \App\Services\TransactionLogger::record(
            'RESET_PASSWORD_SUCCESS',
            "Pengguna '{$user->name}' ({$user->email}) berhasil memperbarui nama dan kata sandi baru yang aman.",
            ['email' => $user->email, 'name' => $user->name]
        );

        if (function_exists('gc_collect_cycles')) {
            gc_collect_cycles();
        }

        return redirect()->route('dtsen.index')->with('success', "Selamat datang, {$user->name}! Nama dan kata sandi Anda telah berhasil disetel. Sistem PADU kini siap digunakan.");
    }

    /**
     * Logout Pengguna, Pembersihan Dataset Aktif, & Penghapusan Sesi Aman
     */
    public function logout(Request $request)
    {
        if (Auth::check()) {
            $user = Auth::user();
            AuditLogger::log(
                'AUTH_LOGOUT',
                "Pengguna '{$user->name}' keluar dari sistem.",
                'SUCCESS'
            );
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Anda telah berhasil keluar dari sistem. Dataset tetap tersimpan dan dapat digunakan kembali setelah masuk.');
    }
}
