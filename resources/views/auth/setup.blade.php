<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Penyiapan Administrator · PADU</title>
    <link rel="stylesheet" href="{{ asset('css/auth.css') }}">
</head>
<body class="auth-body">
    <main class="auth-container">
        <header class="brand-header">
            <div class="brand-logo-badge"><span class="brand-logo-text">P</span></div>
            <div class="brand-title">PADU <span class="version-pill">Setup</span></div>
            <p class="brand-subtitle">Buat akun Super Administrator untuk instalasi ini.</p>
        </header>

        <section class="auth-card">
            <div class="alert-box alert-warning" style="margin-bottom:18px">
                Buat sandi unik yang hanya Anda ketahui. Penyiapan awal hanya tersedia di komputer lokal dan berhenti setelah akun pertama dibuat.
            </div>

            @if($errors->any())
                <div class="alert-box alert-warning" style="margin-bottom:18px">
                    <ul style="margin:0;padding-left:18px">
                        @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                    </ul>
                </div>
            @endif

            <form method="POST" action="{{ route('auth.setup.create') }}" class="space-y-4">
                @csrf
                <div class="form-group">
                    <label class="form-label" for="name">Nama administrator</label>
                    <input class="form-input" style="padding-left:14px" id="name" name="name" value="{{ old('name') }}" required minlength="3" maxlength="100" autocomplete="name">
                </div>
                <div class="form-group">
                    <label class="form-label" for="email">Email login</label>
                    <input class="form-input" style="padding-left:14px" id="email" type="email" name="email" value="{{ old('email') }}" required maxlength="255" autocomplete="username">
                </div>
                <div class="form-group">
                    <label class="form-label" for="password">Sandi baru</label>
                    <input class="form-input" style="padding-left:14px" id="password" type="password" name="password" required minlength="15" autocomplete="new-password">
                    <p class="form-help">Minimal 15 karakter, ada huruf besar dan kecil, angka, serta simbol.</p>
                </div>
                <div class="form-group">
                    <label class="form-label" for="password_confirmation">Ulangi sandi</label>
                    <input class="form-input" style="padding-left:14px" id="password_confirmation" type="password" name="password_confirmation" required minlength="15" autocomplete="new-password">
                </div>
                <button class="btn-primary" type="submit">Buat Akun dan Lanjutkan</button>
            </form>
        </section>
        <footer class="auth-footer">PADU · Pengolah &amp; Analisis Data Terpadu</footer>
    </main>
</body>
</html>
