<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Dashboard') · {{ config('upload_center.brand_name', 'Sistem Manajemen Transaksi Marketplace') }}</title>
<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/bootstrap/bootstrap.min.css') }}?v={{ asset_version('assets/vendor/bootstrap/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ asset_version('assets/css/app.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/layout.css') }}?v={{ asset_version('assets/css/layout.css') }}">
</head>
<body class="app-body">
@php
    $section = trim((string) $__env->yieldContent('section', 'dashboard'));
    $market = (string) $__env->yieldContent('marketplace', '');
@endphp
<div class="app-shell">
    <aside class="app-sidebar" id="sidebar">
        <a class="app-brand" href="{{ url('/') }}">
            <img src="{{ asset('assets/img/logo-mark.png') }}" alt="Logo" width="58" height="58">
            <span class="app-brand-text">Sistem Manajemen<strong>Transaksi <em>Marketplace</em></strong></span>
        </a>
        <nav class="app-nav" aria-label="Navigasi utama">
            <a class="app-nav-link {{ $section === 'dashboard' ? 'is-active' : '' }}" href="{{ url('/') }}">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 10.5 12 3l9 7.5"/><path d="M5.5 9.5V21h13V9.5"/><path d="M10 21v-6h4v6"/></svg></span>
                <span>Dashboard</span>
            </a>

            <details class="app-nav-group" {{ $section === 'recap-file' ? 'open' : '' }}>
                <summary class="app-nav-link">
                    <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/></svg></span>
                    <span>Rekap Data Per File</span>
                    <span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></span>
                </summary>
                <div class="app-nav-sub">
                    @foreach((array) config('upload_center.marketplaces', []) as $key => $meta)
                        <a class="app-nav-sublink {{ $section === 'recap-file' && $market === $key ? 'is-active' : '' }}" href="{{ url('/rekap-file/'.$key) }}">
                            <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m12 3 9 5-9 5-9-5 9-5z"/><path d="m3 13 9 5 9-5"/></svg></span>
                            <span>Rekap Data File {{ $meta['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            </details>

            <details class="app-nav-group" {{ $section === 'recap-customer' ? 'open' : '' }}>
                <summary class="app-nav-link">
                    <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.2"/><path d="M2.5 20c.6-3.4 3.2-5.3 6.5-5.3S14.9 16.6 15.5 20"/><circle cx="17" cy="9" r="2.6"/><path d="M15.6 14.7c2.9-.2 5.2 1.5 5.9 4.6"/></svg></span>
                    <span>Rekap Data Per Customer</span>
                    <span class="nav-chevron" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m6 9 6 6 6-6"/></svg></span>
                </summary>
                <div class="app-nav-sub">
                    @foreach((array) config('upload_center.marketplaces', []) as $key => $meta)
                        <a class="app-nav-sublink {{ $section === 'recap-customer' && $market === $key ? 'is-active' : '' }}" href="{{ url('/rekap-customer/'.$key) }}">
                            <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 13a8 8 0 0 1 16 0"/><rect x="2.5" y="13" width="4" height="6" rx="1.6"/><rect x="17.5" y="13" width="4" height="6" rx="1.6"/><path d="M19.5 19c0 1.6-1.7 2.5-4.5 2.5"/></svg></span>
                            <span>Rekap Data CS {{ $meta['label'] }}</span>
                        </a>
                    @endforeach
                </div>
            </details>

            <a class="app-nav-link {{ $section === 'activity' ? 'is-active' : '' }}" href="{{ url('/log-aktivitas') }}">
                <span class="nav-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="4" y="3" width="16" height="18" rx="2.5"/><path d="M8 8h8M8 12h8M8 16h5"/><circle cx="17.5" cy="17.5" r="2.6" fill="#fff"/></svg></span>
                <span>Log Aktivitas</span>
            </a>
        </nav>
        <div class="app-sidebar-foot small text-secondary">
            Laravel {{ app()->version() }} · MySQL {{ config('database.connections.'.config('database.default').'.database') }}
        </div>
    </aside>

    <div class="app-main">
        @yield('content')
    </div>
</div>
@stack('scripts')
@yield('scripts')
</body>
</html>
