@extends('layouts.app')
@section('title', 'Rekap per Customer')
@section('section', 'recap-customer')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="users" /></span>
    <div>
        <h1 class="page-title">Rekap per Customer</h1>
        <p class="page-sub">Rekap berdasarkan Username Pembeli · {{ $filter->label() }} · {{ $filter->rangeLabel() }}</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-mkt-primary btn-sm" href="{{ route('recap.customer.export', request()->except('page')) }}"><x-icon name="download" /> Export Excel</a>
    </div>
</div>

<form class="filter-bar" method="get" action="{{ route('recap.customer') }}">
    <div class="f-item">
        <label for="f-shop">Toko</label>
        <select class="form-select form-select-sm" id="f-shop" name="shop">
            <option value="">Semua Toko</option>
            @foreach ($shops as $s)
                <option value="{{ $s['code'] }}" @selected($shopCode === $s['code'])>{{ $s['name'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-marketplace">Marketplace</label>
        <select class="form-select form-select-sm" id="f-marketplace" name="marketplace">
            <option value="">Semua Marketplace</option>
            @foreach ($marketplaces as $mp)
                <option value="{{ $mp['code'] }}" @selected(($marketplace ?? '') === $mp['code'])>{{ $mp['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-year">Tahun</label>
        <select class="form-select form-select-sm" id="f-year" name="year">
            @foreach (array_unique(array_merge($years, [$filter->year ?? now()->year])) as $y)
                <option value="{{ $y }}" @selected((int) $filter->year === (int) $y)>{{ $y }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-month">Bulan</label>
        <select class="form-select form-select-sm" id="f-month" name="month">
            <option value="">Semua Bulan</option>
            @for ($m = 1; $m <= 12; $m++)
                <option value="{{ $m }}" @selected((int) $filter->month === $m)>{{ period_label_id(2026, $m) }}</option>
            @endfor
        </select>
    </div>
    <div class="f-item" style="min-width:220px">
        <label for="f-q">Cari Username</label>
        <input class="form-control form-control-sm" type="search" id="f-q" name="q" value="{{ $q }}" placeholder="Username pembeli">
    </div>
    <div class="f-item">
        <label for="f-sort">Urutkan</label>
        <select class="form-select form-select-sm" id="f-sort" name="sort">
            @foreach (['subtotal' => 'Total Subtotal', 'orders' => 'Jumlah Pesanan', 'items' => 'Total Produk', 'completed' => 'Transaksi Berhasil', 'cancelled' => 'Cancel', 'returns' => 'Return', 'refund' => 'Refund', 'last_order' => 'Pembelian Terakhir', 'username' => 'Username'] as $k => $label)
                <option value="{{ $k }}" @selected($sort === $k)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item" style="min-width:100px">
        <label for="f-dir">Arah</label>
        <select class="form-select form-select-sm" id="f-dir" name="dir">
            <option value="desc" @selected($dir === 'desc')>Turun</option>
            <option value="asc" @selected($dir === 'asc')>Naik</option>
        </select>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.customer') }}">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="users" /></span>
        <div><h2 class="panel-title">Daftar Customer</h2><p class="panel-sub">{{ format_angka($data['total']) }} customer pada filter ini</p></div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap">
            <table class="table-mkt">
                <thead>
                    <tr>
                        <th>Username</th><th class="num">Pesanan</th><th class="num">Produk Dibeli</th><th class="num">Total Subtotal</th>
                        <th class="num">Berhasil</th><th class="num">Cancel</th><th class="num">Return</th><th class="num">Refund</th>
                        <th>Pembelian Terakhir</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($data['rows'] as $row)
                        <tr class="{{ $selectedCustomer === $row['buyer_username'] ? 'table-active' : '' }}">
                            <td class="fw-semibold">{{ $row['buyer_username'] }}</td>
                            <td class="num">{{ format_angka($row['orders']) }}</td>
                            <td class="num">{{ format_angka($row['items']) }}</td>
                            <td class="num">{{ format_rupiah($row['subtotal']) }}</td>
                            <td class="num">{{ format_angka($row['completed']) }}</td>
                            <td class="num">{{ format_angka($row['cancelled']) }}</td>
                            <td class="num">{{ format_angka($row['returns']) }}</td>
                            <td class="num">{{ format_rupiah($row['refund']) }}</td>
                            <td>{{ $row['last_order'] ? substr((string) $row['last_order'], 0, 16) : '-' }}</td>
                            <td>
                                <a class="btn btn-mkt-soft btn-sm" href="{{ route('recap.customer', array_merge(request()->except(['customer', 'page']), ['customer' => $row['buyer_username']])) }}#detail-customer">Detail</a>
                            </td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="10">Belum ada data customer untuk filter ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @php
            $paginator = new \Illuminate\Pagination\LengthAwarePaginator($data['rows'], $data['total'], $data['per_page'], $data['page'], ['path' => request()->url(), 'query' => request()->query()]);
        @endphp
        @include('partials.pagination', ['paginator' => $paginator])
    </div>
</div>

@if ($selectedCustomer !== '')
    <div class="panel mt-4" id="detail-customer">
        <div class="panel-head">
            <span class="panel-ico"><x-icon name="file" /></span>
            <div><h2 class="panel-title">Detail Transaksi: {{ $selectedCustomer }}</h2><p class="panel-sub">{{ $detail->count() }} pesanan terakhir (maks. 50) pada {{ $filter->label() }}</p></div>
            <div class="panel-actions"><a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.customer', request()->except(['customer', 'page'])) }}#detail-customer">Tutup Detail</a></div>
        </div>
        <div class="panel-body pt-2">
            <div class="table-wrap">
                <table class="table-mkt">
                    <thead><tr><th>No. Pesanan</th><th>Waktu</th><th>Toko</th><th>Status</th><th class="num">Qty</th><th class="num">Subtotal</th><th class="num">Refund</th><th></th></tr></thead>
                    <tbody>
                        @forelse ($detail as $o)
                            <tr>
                                <td class="mono">{{ $o->marketplace_order_no }}</td>
                                <td>{{ $o->order_created_at?->format('d M Y H:i') }}</td>
                                <td>{{ $o->shop?->name }}</td>
                                <td>@include('imports.partials.order-status-badge', ['status' => $o->status])</td>
                                <td class="num">{{ format_angka($o->product_count) }}</td>
                                <td class="num">{{ format_rupiah($o->subtotal) }}</td>
                                <td class="num">{{ format_rupiah($o->returns->sum('refund_total')) }}</td>
                                <td><a class="btn btn-mkt-soft btn-sm" href="{{ route('transactions.show', $o) }}">Buka</a></td>
                            </tr>
                        @empty
                            <tr class="empty-row"><td colspan="8">Tidak ada pesanan pada rentang ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif
@endsection
