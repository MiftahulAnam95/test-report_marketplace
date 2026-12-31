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
        <label class="visually-hidden" for="f-marketplace">Marketplace</label>
        <select class="form-select form-select-sm" id="f-marketplace" name="marketplace" form="custFilter" data-auto-submit style="width:auto" aria-label="Filter marketplace">
            <option value="">Semua Marketplace</option>
            @foreach ($marketplaces as $mp)
                <option value="{{ $mp['code'] }}" @selected($marketplace === $mp['code'])>{{ $mp['label'] }}</option>
            @endforeach
        </select>
    </div>
</div>

{{-- Filter desain: Periode berupa date-range preset (Hari ini … Tahun Lalu +
     From/To + Reset, default "Minggu ini"), Provinsi, Metode Pengiriman,
     Metode Pembayaran — auto-submit. Satu <form> untuk semua kontrol: select
     Marketplace (page-head) & input Cari (panel-head) terhubung lewat atribut
     `form`. Dropdown Toko dihapus dari page-head (pemilihan toko lewat sidebar
     Rekap CS {Toko}). --}}
<form class="filter-bar filter-plain" id="custFilter" method="get" action="{{ route('recap.customer') }}">
    <div class="f-item f-item-date" id="dateRange" data-week-from="{{ $weekFrom }}" data-week-to="{{ $weekTo }}">
        <label for="dateRangeBtn">Periode Transaksi</label>
        <button type="button" class="date-range-btn" id="dateRangeBtn" aria-haspopup="dialog" aria-expanded="false">
            <span id="dateRangeLabel">{{ $rangeLabel }}</span><span class="dr-caret" aria-hidden="true">▾</span>
        </button>
        <div class="date-range-panel" id="dateRangePanel" role="dialog" aria-label="Pilih rentang tanggal" hidden>
            <button type="button" class="dr-preset" data-preset="today">Hari ini</button>
            <button type="button" class="dr-preset" data-preset="week">Minggu ini</button>
            <button type="button" class="dr-preset" data-preset="month">Bulan ini</button>
            <button type="button" class="dr-preset" data-preset="lastMonth">Bulan Kemarin</button>
            <button type="button" class="dr-preset" data-preset="year">Tahun ini</button>
            <button type="button" class="dr-preset" data-preset="lastYear">Tahun Lalu</button>
            <button type="button" class="dr-preset" data-preset="custom">Pilih Tanggal</button>
            <div class="dr-sep"></div>
            <div class="dr-dates">
                <label class="dr-date"><span>From</span>
                    <input type="date" id="f-from" name="from" value="{{ $from ?? '' }}" data-auto-submit>
                </label>
                <label class="dr-date"><span>To</span>
                    <input type="date" id="f-to" name="to" value="{{ $to ?? '' }}" data-auto-submit>
                </label>
            </div>
            <button type="button" class="dr-reset">Reset</button>
        </div>
    </div>
    <div class="f-item">
        <label for="f-province">Provinsi</label>
        <select class="form-select form-select-sm" id="f-province" name="province" data-auto-submit data-selectize data-placeholder="Pilih provinsi...">
            <option value="">Semua Provinsi</option>
            @foreach ($provinces as $p)
                <option value="{{ $p }}" @selected($province === $p)>{{ $p }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-shipping">Metode Pengiriman</label>
        <select class="form-select form-select-sm" id="f-shipping" name="shipping" data-auto-submit data-selectize data-placeholder="Pilih metode pengiriman...">
            <option value="">Semua Pengiriman</option>
            @foreach ($shippings as $sp)
                <option value="{{ $sp }}" @selected($shipping === $sp)>{{ $sp }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-payment">Metode Pembayaran</label>
        <select class="form-select form-select-sm" id="f-payment" name="payment" data-auto-submit data-selectize data-placeholder="Pilih metode pembayaran...">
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
<div class="stat-grid cols-5">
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
                @if ($sm['top_customer'] !== null){{ format_angka($sm['top_customer']['orders']) }} transaksi @else-@endif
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
        <div class="panel-actions panel-actions-customer-search">
            <div class="input-group input-group-sm" style="min-width: 250px">
                <span class="input-group-text bg-white"><x-icon name="search" /></span>
                <input class="form-control" type="search" id="f-q" name="q" form="custFilter" value="{{ $q }}" placeholder="Cari Username" aria-label="Cari Username">
            </div>
        </div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap table-scroll-mobile wide">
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
                                <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.customer.detail', array_filter(['shop' => $shopCode, 'marketplace' => $marketplace, 'from' => $from, 'to' => $to, 'year' => $year, 'month' => $month, 'province' => $province, 'shipping' => $shipping, 'payment' => $payment, 'q' => $q, 'customer' => $row['buyer_username']])) }}" title="Detail customer" aria-label="Detail customer {{ $row['buyer_username'] }}"><x-icon name="eye" /></a>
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

@endsection
