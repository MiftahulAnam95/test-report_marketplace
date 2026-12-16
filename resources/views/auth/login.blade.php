<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Masuk · {{ config('marketplace.brand_name') }}</title>
<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
<link rel="stylesheet" href="{{ asset('assets/css/roboto.css') }}?v={{ asset_version('assets/css/roboto.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/bootstrap/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ asset_version('assets/css/app.css') }}">
</head>
<body class="app-body">
<div class="login-wrap">
    <div class="login-card">
        <img class="brand-img" src="{{ asset('assets/img/logo.png') }}" alt="Sistem Manajemen Transaksi Marketplace" width="720" height="184">
        <h1 class="h5 fw-800 mb-1">Masuk ke {{ config('marketplace.brand_name') }}</h1>
        <p class="page-sub mb-4">Gunakan akun internal perusahaan Anda.</p>
        @if ($errors->any())
            <div class="alert-mkt bad mb-3" role="alert">{{ $errors->first() }}</div>
        @endif
        @if (session('status'))
            <div class="alert-mkt ok mb-3">{{ session('status') }}</div>
        @endif
        <form method="post" action="{{ route('login.submit') }}" novalidate>
            @csrf
            <div class="mb-3">
                <label class="form-label" for="email">Email</label>
                <input class="form-control @error('email') is-invalid @enderror" type="email" id="email" name="email" value="{{ old('email') }}" required autofocus autocomplete="username" placeholder="nama@perusahaan.com">
            </div>
            <div class="mb-2">
                <label class="form-label" for="password">Kata sandi</label>
                <input class="form-control @error('password') is-invalid @enderror" type="password" id="password" name="password" required autocomplete="current-password">
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" id="remember" name="remember" value="1">
                <label class="form-check-label small" for="remember">Ingat saya di perangkat ini</label>
            </div>
            <button class="btn btn-mkt-primary w-100" type="submit">Masuk</button>
        </form>
        <p class="form-text mt-3 mb-0">Akun awal dibuat saat seeder: Super Admin, Admin Operasional, Staff. Lihat README untuk kredensial awal dan cara menggantinya.</p>
    </div>
</div>
</body>
</html>
