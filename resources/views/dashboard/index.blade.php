@extends('layouts.app')
@section('title', 'Dashboard')
@section('section', 'dashboard')

@section('content')
<div class="page-head page-head-center">
    <div class="page-head-main">
        <span class="page-head-icon"><x-icon name="home" /></span>
        <div class="page-head-text">
            <h1 class="page-title">Dashboard</h1>
            <p class="page-sub">Ringkasan penjualan marketplace {{ $filter->label() }} · {{ $filter->rangeLabel() }}</p>
        </div>
    </div>
    <div class="page-head-actions">
        @if (auth()->user()->canManage())
            <a class="btn btn-mkt-primary btn-sm" href="{{ route('imports.create') }}"><x-icon name="plus" /> Upload File</a>
        @endif
    </div>
</div>

@include('partials.filter-bar', ['filter' => $filter, 'fill' => true])

@if ($empty)
    <div class="panel">
        <div class="empty-state">
            <img class="empty-art" alt="" src="data:image/svg+xml;utf8,{{ rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 152 118"><rect x="30" y="14" width="78" height="92" rx="10" fill="#EAF3FF" stroke="#9CC6FF" stroke-width="2"/><rect x="44" y="34" width="50" height="6" rx="3" fill="#BBD7FF"/><rect x="44" y="48" width="38" height="6" rx="3" fill="#BBD7FF"/><rect x="44" y="62" width="44" height="6" rx="3" fill="#BBD7FF"/><circle cx="104" cy="80" r="22" fill="#0D83FD"/><path d="M104 70v20M95 81l9-11 9 11" stroke="#fff" stroke-width="3.2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>') }}">
            <h2 class="empty-title">Belum ada data transaksi</h2>
            <p class="empty-text">Unggah file laporan Order.all (XLSX/XLS/CSV) dari Shopee untuk mulai melihat ringkasan penjualan. Semua angka di halaman ini dihitung dari database.</p>
            <div class="empty-actions">
                <a class="btn btn-mkt-primary" href="{{ route('imports.create') }}"><x-icon name="upload" /> Upload File Sekarang</a>
                <a class="btn btn-mkt-outline" href="{{ route('imports.index') }}">Lihat Hasil Parsing</a>
            </div>
        </div>
    </div>
@else
    @include('dashboard.partials.stats', ['summary' => $summary, 'previous' => $previous, 'previousLabel' => $previousLabel ?? null])

    <div class="chart-grid">
        <div class="panel span-2">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="chart" /></span>
                <div>
                    <h2 class="panel-title">Tren Penjualan &amp; Jumlah Transaksi {{ $filter->yearFor() }}</h2>
                    <p class="panel-sub">Omzet pesanan Completed per bulan (Rp), jumlah pesanan, dan pembanding tahun {{ ($comparison['previous_year'] ?? $filter->yearFor() - 1) }}</p>
                </div>
            </div>
            <div class="panel-body"><div class="chart-box"><canvas id="chartTrend" aria-label="Grafik tren penjualan"></canvas></div></div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="layers" /></span>
                <div><h2 class="panel-title">Status Transaksi</h2><p class="panel-sub">Komposisi status pesanan {{ $filter->label() }}</p></div>
            </div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartStatus" aria-label="Grafik status transaksi"></canvas></div></div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="box" /></span>
                <div><h2 class="panel-title">Produk Terlaris</h2><p class="panel-sub">Berdasarkan subtotal pesanan Completed</p></div>
            </div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartProducts" aria-label="Grafik produk terlaris"></canvas></div></div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="users" /></span>
                <div><h2 class="panel-title">Customer Teratas</h2><p class="panel-sub">Berdasarkan total subtotal pesanan</p></div>
            </div>
            <div class="panel-body">
                @if ($topCustomers === [])
                    <p class="text-muted-mkt mb-0">Belum ada data customer pada periode ini.</p>
                @else
                    <div class="table-wrap table-scroll-mobile">
                        <table class="table-mkt">
                            <thead><tr><th>No.</th><th>Username</th><th class="num">Pesanan</th><th class="num">Subtotal</th></tr></thead>
                            <tbody>
                                @foreach ($topCustomers as $c)
                                    <tr>
                                        <td>{{ $loop->iteration }}</td>
                                        <td><a href="{{ route('recap.customer', array_merge(request()->except(['q', 'customer', 'page']), ['q' => $c['buyer_username'], 'customer' => $c['buyer_username']])) }}">{{ $c['buyer_username'] }}</a></td>
                                        <td class="num">{{ format_angka($c['orders']) }}</td>
                                        <td class="num">{{ format_rupiah($c['subtotal']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="undo" /></span>
                <div><h2 class="panel-title">Tren Retur, Cancel &amp; Failed Delivery</h2><p class="panel-sub">Per bulan {{ $filter->yearFor() }}</p></div>
            </div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartExceptions" aria-label="Grafik tren retur, cancel, dan failed delivery"></canvas></div></div>
        </div>

        <div class="panel span-2">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="wallet" /></span>
                <div><h2 class="panel-title">Penjualan per Toko</h2><p class="panel-sub">Periode {{ $filter->label() }}</p></div>
            </div>
            <div class="panel-body">
                @if ($byShop === [])
                    <p class="text-muted-mkt mb-0">Belum ada transaksi pada periode ini.</p>
                @else
                    <div class="table-wrap table-scroll-mobile">
                        <table class="table-mkt">
                            <thead><tr><th>No.</th><th>Toko</th><th class="num">Pesanan</th><th class="num">Completed</th><th class="num">Omzet</th></tr></thead>
                            <tbody>
                                @foreach ($byShop as $s)
                                    <tr>
                                        <td>{{ $loop->iteration }}</td>
                                        <td class="fw-semibold">{{ $s['shop_name'] }}</td>
                                        <td class="num">{{ format_angka($s['orders']) }}</td>
                                        <td class="num">{{ format_angka($s['completed']) }}</td>
                                        <td class="num">{{ format_rupiah($s['omzet']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="panel mt-4">
        <div class="panel-head">
            <span class="panel-ico"><x-icon name="file" /></span>
            <div><h2 class="panel-title">File Terbaru</h2><p class="panel-sub">5 upload terakhir</p></div>
            <div class="panel-actions"><a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.index') }}">Semua Hasil Parsing</a></div>
        </div>
        <div class="panel-body pt-2">
            <div class="table-wrap table-scroll-mobile">
                <table class="table-mkt table-dashboard-files">
                    <thead><tr><th>No.</th><th>Waktu</th><th>Toko</th><th>Jenis</th><th>Nama File</th><th>Periode</th><th>Status</th><th class="num">Baris</th></tr></thead>
                    <tbody>
                        @foreach ($recentFiles as $f)
                            <tr>
                                <td>{{ $loop->iteration }}</td>
                                <td>{{ $f->created_at?->format('d M Y H:i') }}</td>
                                <td>{{ $f->shop?->name }}</td>
                                <td>{{ $f->fileTypeLabel() }}</td>
                                <td><a href="{{ route('imports.show', $f) }}">{{ $f->original_name }}</a></td>
                                <td>{{ $f->period?->label }}</td>
                                <td>@include('imports.partials.status-badge', ['status' => $f->status])</td>
                                <td class="num">{{ format_angka($f->total_rows) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<div id="dashboardData" hidden
     data-trend="{{ json_encode(array_values($trend)) }}"
     data-compare="{{ json_encode($comparison ?? null) }}"
     data-status="{{ json_encode($statusBreakdown) }}"
     data-products="{{ json_encode(array_slice($topProducts, 0, 8)) }}"
     data-customers="{{ json_encode(array_slice($topCustomers, 0, 8)) }}"
     data-exceptions="{{ json_encode(array_values($exceptions)) }}"></div>
<script src="{{ asset('assets/js/dashboard.js') }}?v={{ asset_version('assets/js/dashboard.js') }}"></script>
@endpush
