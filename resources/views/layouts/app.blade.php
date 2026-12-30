<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title', 'Dashboard') · {{ config('marketplace.brand_name', 'Marketplace Sales Management System') }}</title>
<link rel="icon" type="image/png" href="{{ asset('assets/img/favicon.png') }}">
<link rel="preload" href="{{ asset('assets/vendor/fonts/roboto/roboto-latin-400-normal.woff2') }}" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ asset('assets/css/roboto.css') }}?v={{ asset_version('assets/css/roboto.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/bootstrap/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/sweetalert2/sweetalert2.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/selectize/css/selectize.bootstrap5.css') }}">
<link rel="stylesheet" href="{{ asset('assets/vendor/datatables/dataTables.bootstrap5.min.css') }}?v={{ asset_version('assets/vendor/datatables/dataTables.bootstrap5.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ asset_version('assets/css/app.css') }}">
@stack('head')
</head>
<body class="app-body">
@php
    $section = trim((string) $__env->yieldContent('section', 'dashboard'));
    $user = auth()->user();
    if (! isset($topbarHasJobs)) {
        try { $topbarHasJobs = \App\Models\ImportFile::query()->whereIn('status', ['queued', 'processing'])->exists(); } catch (\Throwable) { $topbarHasJobs = false; }
    }
    // Grup Rekap dipisah per toko (label dari config marketplace.shops).
    $recapFileChildren = [];
    $recapCustomerChildren = [];
    foreach ((array) config('marketplace.shops', []) as $shopMeta) {
        $shopName = (string) ($shopMeta['name'] ?? ($shopMeta['code'] ?? ''));
        $shopCode = (string) ($shopMeta['code'] ?? '');
        if ($shopCode === '') {
            continue;
        }
        $recapFileChildren[] = ['code' => $shopCode, 'label' => 'Rekap Data '.$shopName, 'url' => route('recap.file', ['shop' => $shopCode])];
        $recapCustomerChildren[] = ['code' => $shopCode, 'label' => 'Rekap CS '.$shopName, 'url' => route('recap.customer', ['shop' => $shopCode])];
    }
    $navItems = [
        ['key' => 'dashboard', 'label' => 'Dashboard', 'url' => route('dashboard'), 'icon' => 'home'],
        // Dihapus dari sidebar: "Hasil Parsing" & "Dashboard Transaksi"
        // (halaman tetap ada di URL; konten dashboard transaksi yang belum ada
        // di Dashboard utama — grafik Tren Retur/Cancel/Failed — sudah dipindah).
        ['key' => 'recap-file', 'label' => 'Rekap Data Per File', 'url' => route('recap.file'), 'icon' => 'layers', 'child_icon' => 'file', 'children' => $recapFileChildren],
        ['key' => 'recap-customer', 'label' => 'Rekap Data Per CS', 'url' => route('recap.customer'), 'icon' => 'users', 'child_icon' => 'users', 'children' => $recapCustomerChildren],
        // Sementara disembunyikan (bukan dihapus) — aktifkan lagi bila perlu:
        // ['key' => 'mapping', 'label' => 'Mapping Produk', 'url' => route('mapping.index'), 'icon' => 'tag'],
        ['key' => 'tax', 'label' => 'Laporan Pajak', 'url' => route('tax.index'), 'icon' => 'receipt'],
        ['key' => 'activity', 'label' => 'Log Aktivitas', 'url' => route('activity.index'), 'icon' => 'clock'],
        // Sementara disembunyikan (bukan dihapus) — aktifkan lagi bila perlu:
        // ['key' => 'settings', 'label' => 'Pengaturan', 'url' => route('settings.index'), 'icon' => 'gear'],
    ];
    // Status aktif: induk aktif saat tanpa filter toko (atau toko di luar daftar);
    // anak aktif saat filter toko cocok.
    $activeShop = request('shop') ?: null;
    foreach ($navItems as $i => $item) {
        if (empty($item['children'])) {
            continue;
        }
        $codes = array_column($item['children'], 'code');
        $navItems[$i]['parent_active'] = $section === $item['key'] && ($activeShop === null || ! in_array($activeShop, $codes, true));
        // Grup terbuka saat berada di section-nya (agar anak aktif terlihat); selain itu tertutup.
        $navItems[$i]['expanded'] = $section === $item['key'];
        foreach ($item['children'] as $j => $child) {
            $navItems[$i]['children'][$j]['active'] = $section === $item['key'] && $activeShop === $child['code'];
        }
    }
@endphp
<div class="app-shell">
    <aside class="app-sidebar" id="appSidebar">
        <div class="app-sidebar-top">
            <a class="app-brand" href="{{ route('dashboard') }}" aria-label="{{ config('marketplace.brand_name') }} — Dashboard">
                <img class="brand-logo-full" src="{{ asset('assets/img/logo.png') }}" alt="Sistem Manajemen Transaksi Marketplace" width="720" height="184">
                <img class="brand-logo-mini" src="{{ asset('assets/img/logo-icon.png') }}" alt="" width="537" height="645" aria-hidden="true">
            </a>
            <button type="button" class="sidebar-collapse-btn" data-sidebar-collapse aria-expanded="true" aria-controls="appSidebar" aria-label="Tutup sidebar" title="Tutup sidebar">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m14 6-6 6 6 6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </button>
        </div>
        <nav class="app-nav" aria-label="Navigasi utama">
            @foreach ($navItems as $item)
                @if (! empty($item['children']))
                    <div class="app-nav-group">
                        <button type="button" class="app-nav-link app-nav-group-btn{{ ! empty($item['parent_active']) ? ' is-active' : '' }}"
                                data-nav-toggle aria-expanded="{{ ! empty($item['expanded']) ? 'true' : 'false' }}" aria-controls="nav-sub-{{ $item['key'] }}" title="{{ $item['label'] }}">
                            <span class="nav-ico" aria-hidden="true"><x-icon :name="$item['icon']" /></span>
                            <span class="nav-txt">{{ $item['label'] }}</span>
                            <svg class="nav-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        </button>
                        <div class="app-nav-sub{{ ! empty($item['expanded']) ? ' is-open' : '' }}" id="nav-sub-{{ $item['key'] }}">
                            @foreach ($item['children'] as $child)
                                <a class="app-nav-sub-link {{ ! empty($child['active']) ? 'is-active' : '' }}" href="{{ $child['url'] }}"><span class="nav-ico" aria-hidden="true"><x-icon :name="$item['child_icon']" /></span><span>{{ $child['label'] }}</span></a>
                            @endforeach
                        </div>
                    </div>
                @else
                    <a class="app-nav-link {{ $section === $item['key'] ? 'is-active' : '' }}" href="{{ $item['url'] }}" title="{{ $item['label'] }}">
                        <span class="nav-ico" aria-hidden="true"><x-icon :name="$item['icon']" /></span>
                        <span class="nav-txt">{{ $item['label'] }}</span>
                    </a>
                @endif
            @endforeach
        </nav>
    </aside>
    <div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

    <div class="app-main">
        <header class="app-topbar">
            <button class="topbar-menu-btn" type="button" id="sidebarToggle" aria-label="Buka menu">☰</button>
            <form class="topbar-search" action="{{ route('transactions.index') }}" method="get" role="search">
                <svg class="search-ico" viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.2-3.2"/></svg>
                <input type="search" name="q" value="{{ request()->routeIs('transactions.index') ? request('q') : '' }}" placeholder="Cari pesanan, no. resi, username, atau nama produk..." aria-label="Pencarian global">
            </form>
            <div class="topbar-spacer"></div>
            <a class="topbar-icon-btn" href="{{ route('imports.index') }}?status=processing" title="Proses import berjalan" aria-label="Notifikasi">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9a6 6 0 1 1 12 0c0 5 2 6 2 6H4s2-1 2-6Z"/><path d="M10 20a2 2 0 0 0 4 0"/></svg>
                @if (! empty($topbarHasJobs))
                    <span class="topbar-dot"></span>
                @endif
            </a>
            <div class="dropdown">
                <button class="topbar-user" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                    <span class="topbar-avatar">{{ strtoupper(mb_substr($user?->name ?? 'U', 0, 2)) }}</span>
                    <span>
                        <span class="topbar-user-name d-block">{{ $user?->name ?? 'Pengguna' }}</span>
                        <span class="topbar-user-role d-block">{{ $user?->roleLabel() }}</span>
                    </span>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="{{ route('settings.index') }}">Pengaturan</a></li>
                    <li><a class="dropdown-item" href="{{ route('activity.index') }}">Log Aktivitas</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><span class="dropdown-item-text small-mkt text-muted-mkt">Login dinonaktifkan sementara — menunggu SSO.</span></li>
                </ul>
            </div>
        </header>

        <main class="app-content">
            @php
                $__errBag = session('errors');
                if (! $__errBag && isset($errors) && $errors instanceof \Illuminate\Support\MessageBag) { $__errBag = $errors; }
            @endphp
            @if (session('status'))
                <div class="alert-mkt ok mb-3" role="status">{{ session('status') }}</div>
            @endif
            @if ($__errBag && $__errBag->any())
                <div class="alert-mkt bad mb-3" role="alert">
                    <strong>Ada yang perlu diperbaiki:</strong>
                    <ul class="mb-0 mt-1">
                        @foreach ($__errBag->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @yield('content')
        </main>
    </div>
</div>

<script src="{{ asset('assets/vendor/jquery/jquery.min.js') }}"></script>
<script src="{{ asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
<script src="{{ asset('assets/vendor/sweetalert2/sweetalert2.all.min.js') }}"></script>
<script src="{{ asset('assets/vendor/selectize/js/selectize.min.js') }}"></script>
<script src="{{ asset('assets/vendor/chartjs/chart.umd.min.js') }}"></script>
<script src="{{ asset('assets/vendor/datatables/dataTables.min.js') }}"></script>
<script src="{{ asset('assets/vendor/datatables/dataTables.bootstrap5.min.js') }}"></script>
<script src="{{ asset('assets/js/datatables.js') }}?v={{ asset_version('assets/js/datatables.js') }}"></script>
<script src="{{ asset('assets/js/app.js') }}?v={{ asset_version('assets/js/app.js') }}"></script>
@stack('scripts')
</body>
</html>
