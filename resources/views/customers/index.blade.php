@extends('layouts.app')
@section('title', 'Rekap per Customer')
@section('section', 'recap-customer')

@section('content')
{{-- Judul sesuai desain: Rekapan Transaksi Per Customer {Toko}. --}}
<div class="page-head">
    <span class="page-head-icon"><x-icon name="users" /></span>
    <div>
        <h1 class="page-title">Rekapan Transaksi Per Customer{{ $shopName !== '' ? ' '.$shopName : '' }}</h1>
        <p class="page-sub">Merangkum performa customer berdasarkan username</p>
    </div>
    <div class="page-head-actions">
        <label class="visually-hidden" for="f-shop">Toko</label>
        <select class="form-select form-select-sm" id="f-shop" name="shop" form="custFilter" data-auto-submit style="width:auto" aria-label="Filter toko">
            <option value="">Semua Toko</option>
            @foreach ($shops as $s)
                <option value="{{ $s['code'] }}" @selected($shopCode === $s['code'])>{{ $s['name'] }}</option>
            @endforeach
        </select>
        <label class="visually-hidden" for="f-marketplace">Marketplace</label>
        <select class="form-select form-select-sm" id="f-marketplace" name="marketplace" form="custFilter" data-auto-submit style="width:auto" aria-label="Filter marketplace">
            <option value="">Semua Marketplace</option>
            @foreach ($marketplaces as $mp)
                <option value="{{ $mp['code'] }}" @selected($marketplace === $mp['code'])>{{ $mp['label'] }}</option>
            @endforeach
        </select>
    </div>
</div>

{{-- Filter desain: Periode, Provinsi, Metode Pengiriman, Metode Pembayaran — auto-submit.
     Satu <form> untuk semua kontrol: select Toko/Marketplace (page-head) & input Cari
     (panel-head) terhubung lewat atribut `form`. --}}
<form class="filter-bar filter-plain" id="custFilter" method="get" action="{{ route('recap.customer') }}">
    <div class="f-item">
        <label for="f-period">Periode Transaksi</label>
        <select class="form-select form-select-sm" id="f-period" name="period" data-auto-submit>
            <option value="">Semua Bulan</option>
            @foreach ($periodOptions as $po)
                <option value="{{ $po['value'] }}" @selected($period === $po['value'])>{{ $po['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-province">Provinsi</label>
        <select class="form-select form-select-sm" id="f-province" name="province" data-auto-submit>
            <option value="">Semua Provinsi</option>
            @foreach ($provinces as $p)
                <option value="{{ $p }}" @selected($province === $p)>{{ $p }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-shipping">Metode Pengiriman</label>
        <select class="form-select form-select-sm" id="f-shipping" name="shipping" data-auto-submit>
            <option value="">Semua Pengiriman</option>
            @foreach ($shippings as $sp)
                <option value="{{ $sp }}" @selected($shipping === $sp)>{{ $sp }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-payment">Metode Pembayaran</label>
        <select class="form-select form-select-sm" id="f-payment" name="payment" data-auto-submit>
            <option value="">Semua Pembayaran</option>
            @foreach ($payments as $pay)
                <option value="{{ $pay }}" @selected($payment === $pay)>{{ $pay }}</option>
            @endforeach
        </select>
    </div>
    <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">Terapkan</button>
</form>

{{-- Kartu ringkasan desain (5 kartu). --}}
@php($sm = $summary)
<div class="stat-grid" style="grid-template-columns:repeat(5,minmax(0,1fr))">
    <div class="stat-card total">
        <span class="stat-ico"><x-icon name="users" /></span>
        <div class="min-w-0">
            <div class="stat-label">Total Customer Aktif</div>
            <div class="stat-value">{{ format_angka($sm['customers']) }}</div>
        </div>
    </div>
    <div class="stat-card ok">
        <span class="stat-ico"><x-icon name="receipt" /></span>
        <div class="min-w-0">
            <div class="stat-label">Total Transaksi</div>
            <div class="stat-value">{{ format_angka($sm['orders']) }}</div>
        </div>
    </div>
    <div class="stat-card return">
        <span class="stat-ico"><x-icon name="wallet" /></span>
        <div class="min-w-0">
            <div class="stat-label">Total Nominal Transaksi</div>
            <div class="stat-value">{{ format_rupiah($sm['nominal']) }}</div>
        </div>
    </div>
    <div class="stat-card cancel">
        <span class="stat-ico"><x-icon name="trophy" /></span>
        <div class="min-w-0">
            <div class="stat-label">Transaksi Customer Tertinggi</div>
            <div class="stat-value">
                @if ($sm['top_customer'] !== null){{ format_angka($sm['top_customer']['orders']) }}<small> transaksi</small>@else-@endif
            </div>
            @if ($sm['top_customer'] !== null)
                <div class="stat-note">{{ $sm['top_customer']['username'] }}</div>
            @endif
        </div>
    </div>
    <div class="stat-card neutral">
        <span class="stat-ico"><x-icon name="map-pin" /></span>
        <div class="min-w-0">
            <div class="stat-label">Provinsi Terbanyak</div>
            <div class="stat-value">{{ $sm['top_province'] !== null ? $sm['top_province']['province'] : '-' }}</div>
        </div>
    </div>
</div>

{{-- Export Data. --}}
<div class="mb-3">
    <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.customer.export', request()->except('page')) }}"><x-icon name="download" /> Export Data</a>
</div>


<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="users" /></span>
        <div>
            <h2 class="panel-title">Daftar Customer</h2>
        </div>
        <div class="panel-actions">
            <div class="input-group input-group-sm" style="min-width: 250px">
                <span class="input-group-text bg-white"><x-icon name="search" /></span>
                <input class="form-control" type="search" id="f-q" name="q" form="custFilter" value="{{ $q }}" placeholder="Cari Username" aria-label="Cari Username">
            </div>
        </div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap">
            {{-- Footer DataTables: info + length di bawah, tanpa search bawaan
                 (pencarian lewat input Cari Username di panel-head). --}}
            <table class="table-mkt table-customer"
                   data-dt-page-length="8"
                   data-dt-footer="1"
                   data-dt-info-text="Menampilkan _START_–_END_ dari _TOTAL_ customer"
                   data-dt-length-menu="Tampilkan _MENU_">
                <thead>
                    <tr>
                        <th>No.</th>
                        <th>Username</th>
                        <th>Provinsi</th>
                        <th class="num">Total<br>Transaksi</th>
                        <th class="num">Success</th>
                        <th class="num">Cancel</th>
                        <th class="num">Return</th>
                        <th class="num">Failed</th>
                        <th>Metode Pengiriman</th>
                        <th>Metode Pembayaran</th>
                        <th class="num">Total Nominal</th>
                        <th>Transaksi Terakhir</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($data['rows'] as $row)
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>{{ $row['buyer_username'] }}</td>
                            <td>{{ $row['province'] ?? '-' }}</td>
                            <td class="num fw-bold">{{ format_angka($row['orders']) }}</td>
                            <td class="num">{{ format_angka($row['completed']) }}</td>
                            <td class="num">{{ format_angka($row['cancelled']) }}</td>
                            <td class="num">{{ format_angka($row['returns']) }}</td>
                            <td class="num">{{ format_angka($row['failed']) }}</td>
                            <td>{{ $row['shipping'] ?? '-' }}</td>
                            <td>{{ $row['payment'] ?? '-' }}</td>
                            <td class="num">{{ format_rupiah($row['subtotal']) }}</td>
                            <td>{{ $row['last_order'] !== null ? \Carbon\Carbon::parse($row['last_order'])->format('d M Y') : '-' }}</td>
                            <td>
                                <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.customer', array_filter(['shop' => $shopCode, 'marketplace' => $marketplace, 'year' => $year, 'month' => $month, 'period' => $period, 'province' => $province, 'shipping' => $shipping, 'payment' => $payment, 'q' => $q, 'customer' => $row['buyer_username']])) }}#detail-customer"><x-icon name="eye" /> Detail</a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="13" class="text-center py-4">
                                <span class="text-muted"><x-icon name="users" /> Belum ada data customer pada filter ini.</span>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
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
