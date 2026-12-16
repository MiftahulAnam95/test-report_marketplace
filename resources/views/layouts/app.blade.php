<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Dashboard') · {{ config('upload_center.brand_name', 'Sistem Manajemen Transaksi Marketplace') }}</title>
<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
<link rel="preload" href="{{ asset('assets/vendor/fonts/roboto/roboto-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ asset('assets/css/roboto.css') }}?v={{ asset_version('assets/css/roboto.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/bootstrap/bootstrap.min.css') }}?v={{ asset_version('assets/vendor/bootstrap/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ asset_version('assets/css/app.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/layout.css') }}?v={{ asset_version('assets/css/layout.css') }}">
</head>
<body class="app-body">
@php
    $section = trim((string) $__env->yieldContent('section', 'dashboard'));
    $market = (string) $__env->yieldContent('marketplace', '');
    $plain = $market === '' || $market === 'all';
@endphp
<div class="app-shell">
    <aside class="app-sidebar" id="sidebar">
        <a class="app-brand" href="{{ url('/') }}" aria-label="Sistem Manajemen Transaksi Marketplace — Dashboard">
            <img src="{{ asset('assets/img/logo.png') }}" alt="Sistem Manajemen Transaksi Marketplace" width="720" height="184">
        </a>
        <nav class="app-nav" aria-label="Navigasi utama">
            <a class="app-nav-link {{ $section === 'dashboard' ? 'is-active' : '' }}" href="{{ url('/') }}">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 10.5 12 3l9 7.5"/><path d="M5.5 9.5V21h13V9.5"/><path d="M10 21v-6h4v6"/></svg></span>
                <span>Dashboard</span>
            </a>
            <a class="app-nav-link" href="{{ url('/') }}#uploadPanel">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 16V4"/><path d="m7 9 5-5 5 5"/><path d="M4 16v3a1.5 1.5 0 0 0 1.5 1.5h13A1.5 1.5 0 0 0 20 19v-3"/></svg></span>
                <span>Upload File</span>
            </a>
            <a class="app-nav-link" href="{{ url('/') }}#resultPanel">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><ellipse cx="12" cy="5.5" rx="7.5" ry="3"/><path d="M4.5 5.5v6c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3v-6"/><path d="M4.5 11.5v6c0 1.7 3.4 3 7.5 3s7.5-1.3 7.5-3v-6"/></svg></span>
                <span>Hasil Parsing</span>
            </a>
            <a class="app-nav-link {{ $section === 'recap-file' ? 'is-active' : '' }}" href="{{ url('/rekap-file') }}">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.2"/><path d="M2.5 20c.6-3.4 3.2-5.3 6.5-5.3S14.9 16.6 15.5 20"/><circle cx="17" cy="9" r="2.6"/><path d="M15.6 14.7c2.9-.2 5.2 1.5 5.9 4.6"/></svg></span>
                <span>Rekap per File</span>
            </a>
            <a class="app-nav-link {{ $section === 'recap-customer' ? 'is-active' : '' }}" href="{{ url('/rekap-customer') }}">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.2"/><path d="M2.5 20c.6-3.4 3.2-5.3 6.5-5.3S14.9 16.6 15.5 20"/><circle cx="17" cy="9" r="2.6"/><path d="M15.6 14.7c2.9-.2 5.2 1.5 5.9 4.6"/></svg></span>
                <span>Rekap per Customer</span>
            </a>
            <a class="app-nav-link {{ $section === 'activity' ? 'is-active' : '' }}" href="{{ url('/log-aktivitas') }}">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="8.5"/><path d="M12 7.5V12l3 2"/></svg></span>
                <span>Log Aktivitas</span>
            </a>
        </nav>

        <div class="app-sidebar-spacer"></div>
        @yield('sidebar_promo')

        <div class="app-sidebar-foot small text-secondary">
            Laravel {{ app()->version() }} · MySQL {{ config('database.connections.'.config('database.default').'.database') }}
        </div>
    </aside>

    <div class="app-main">
        @yield('topbar')
        @yield('content')
    </div>
</div>
@stack('scripts')
@yield('scripts')
</body>
</html>
