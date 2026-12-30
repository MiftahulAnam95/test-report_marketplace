@extends('layouts.app')
@section('title', 'Dashboard Transaksi')
@section('section', 'transactions-dashboard')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="chart" /></span>
    <div>
        <h1 class="page-title">Dashboard Transaksi</h1>
        <p class="page-sub">Analisis transaksi {{ $filter->label() }} · {{ $filter->rangeLabel() }}</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('transactions.index', request()->query()) }}">Daftar Transaksi</a>
        <a class="btn btn-mkt-primary btn-sm" href="{{ route('transactions.export', request()->query()) }}"><x-icon name="download" /> Export Excel</a>
    </div>
</div>

@include('partials.filter-bar', ['filter' => $filter, 'extraFilter' => true])

@if ($empty)
    <div class="panel"><div class="empty-state">
        <h2 class="empty-title">Belum ada data transaksi</h2>
        <p class="empty-text">Upload file Order.all untuk mulai melihat grafik penjualan, produk terlaris, status pesanan, dan tren retur.</p>
        <div class="empty-actions">
            <a class="btn btn-mkt-primary" href="{{ route('imports.create') }}"><x-icon name="upload" /> Upload File</a>
        </div>
    </div></div>
@else
    @include('dashboard.partials.stats', ['summary' => $summary, 'previous' => $previous ?? $summary, 'previousLabel' => $previousLabel ?? null])

    <div class="chart-grid">
        <div class="panel span-2">
            <div class="panel-head"><span class="panel-ico"><x-icon name="chart" /></span><div><h2 class="panel-title">Penjualan Bulanan {{ $filter->yearFor() }}</h2><p class="panel-sub">Omzet pesanan Completed dan jumlah pesanan per bulan</p></div></div>
            <div class="panel-body"><div class="chart-box"><canvas id="chartTrend"></canvas></div></div>
        </div>
        <div class="panel">
            <div class="panel-head"><span class="panel-ico"><x-icon name="layers" /></span><div><h2 class="panel-title">Status Pesanan</h2><p class="panel-sub">{{ $filter->label() }}</p></div></div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartStatus"></canvas></div></div>
        </div>
        <div class="panel">
            <div class="panel-head"><span class="panel-ico"><x-icon name="box" /></span><div><h2 class="panel-title">Produk Terlaris</h2><p class="panel-sub">10 produk dengan subtotal terbesar</p></div></div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartProducts"></canvas></div></div>
        </div>
        <div class="panel">
            <div class="panel-head"><span class="panel-ico"><x-icon name="users" /></span><div><h2 class="panel-title">Customer Teratas</h2><p class="panel-sub">10 pembeli dengan subtotal terbesar</p></div></div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartCustomers"></canvas></div></div>
        </div>
        <div class="panel">
            <div class="panel-head"><span class="panel-ico"><x-icon name="undo" /></span><div><h2 class="panel-title">Tren Retur, Cancel &amp; Failed Delivery</h2><p class="panel-sub">Per bulan {{ $filter->yearFor() }}</p></div></div>
            <div class="panel-body"><div class="chart-box sm"><canvas id="chartExceptions"></canvas></div></div>
        </div>
        <div class="panel span-2">
            <div class="panel-head"><span class="panel-ico"><x-icon name="wallet" /></span><div><h2 class="panel-title">Penjualan per Toko</h2><p class="panel-sub">{{ $filter->label() }}</p></div></div>
            <div class="panel-body">
                <div class="table-wrap table-scroll-mobile">
                    <table class="table-mkt">
                        <thead><tr><th>No.</th><th>Toko</th><th class="num">Pesanan</th><th class="num">Completed</th><th class="num">Cancelled</th><th class="num">Failed Delivery</th><th class="num">Omzet (Completed)</th></tr></thead>
                        <tbody>
                            @foreach ($byShop as $s)
                                <tr>
                                    <td>{{ $loop->iteration }}</td>
                                    <td class="fw-semibold">{{ $s['shop_name'] }}</td>
                                    <td class="num">{{ format_angka($s['orders']) }}</td>
                                    <td class="num">{{ format_angka($s['completed']) }}</td>
                                    <td class="num">{{ format_angka($s['cancelled']) }}</td>
                                    <td class="num">{{ format_angka($s['failed_delivery']) }}</td>
                                    <td class="num">{{ format_rupiah($s['omzet']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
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
     data-products="{{ json_encode($topProducts) }}"
     data-customers="{{ json_encode($topCustomers) }}"
     data-exceptions="{{ json_encode(array_values($exceptions)) }}"></div>
<script src="{{ asset('assets/js/dashboard.js') }}?v={{ asset_version('assets/js/dashboard.js') }}"></script>
@endpush
