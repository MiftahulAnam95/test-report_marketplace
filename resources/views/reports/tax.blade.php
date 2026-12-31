@extends('layouts.app')
@section('title', 'Laporan Pajak')
@section('section', 'tax')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="receipt" /></span>
    <div>
        <h1 class="page-title">Laporan Pajak <span class="badge-mkt info" style="vertical-align:middle">Fondasi</span></h1>
        <p class="page-sub">Komponen nilai keuangan penjualan {{ $filter->label() }} · {{ $filter->rangeLabel() }}. Tarif pajak belum ditetapkan otomatis — atur setelah aturan akuntansi perusahaan disetujui.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('settings.index') }}#pajak">Konfigurasi Pajak</a>
    </div>
</div>

<form class="filter-bar" method="get" action="{{ route('tax.index') }}">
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
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('tax.index') }}">Reset</a>
    </div>
</form>

<div class="panel mb-4">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="wallet" /></span>
        <div><h2 class="panel-title">Komponen Nilai Penjualan</h2><p class="panel-sub">{{ format_angka($totals->orders ?? 0) }} transaksi memiliki data keuangan pada filter ini</p></div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap table-scroll-mobile">
            <table class="table-mkt table-tax-components">
                <thead><tr><th>#</th><th>Komponen</th><th>Nilai</th><th>Status Sumber Data</th></tr></thead>
                <tbody>
                    <tr><td>1</td><td>Nilai penjualan (Σ subtotal item)</td><td class="num">{{ format_rupiah($totals->sales_amount ?? 0) }}</td><td><span class="badge-mkt ok">Tersedia — Order.all</span></td></tr>
                    <tr><td>2</td><td>Diskon</td><td class="num">—</td><td><span class="badge-mkt neutral">Belum tersedia — harga di file sudah setelah diskon</span></td></tr>
                    <tr><td>3</td><td>Pembatalan</td><td class="num">{{ format_rupiah($totals->cancelled_amount ?? 0) }}</td><td><span class="badge-mkt ok">Tersedia — status cancelled</span></td></tr>
                    <tr><td>4</td><td>Pengembalian dana (refund)</td><td class="num">{{ format_rupiah($totals->refund_amount ?? 0) }}</td><td><span class="badge-mkt ok">Tersedia — file Return</span></td></tr>
                    <tr><td>5</td><td>Biaya marketplace</td><td class="num">{{ ($fees->filled ?? 0) > 0 ? format_rupiah($fees->mp_fee) : '—' }}</td><td><span class="badge-mkt neutral">Menunggu data settlement Shopee</span></td></tr>
                    <tr><td>6</td><td>Biaya administrasi</td><td class="num">{{ ($fees->filled ?? 0) > 0 ? format_rupiah($fees->admin_fee) : '—' }}</td><td><span class="badge-mkt neutral">Menunggu data settlement Shopee</span></td></tr>
                    <tr><td>7</td><td>Kompensasi</td><td class="num">{{ format_rupiah($totals->compensation_amount ?? 0) }}</td><td><span class="badge-mkt ok">Tersedia — file Failed Delivery</span></td></tr>
                    <tr><td>8</td><td><strong>Nilai bersih transaksi</strong> (penjualan − pembatalan − refund)</td><td class="num"><strong>{{ format_rupiah($totals->net_amount ?? 0) }}</strong></td><td><span class="badge-mkt ok">Tersedia — dihitung sistem</span></td></tr>
                    <tr><td>9</td><td>Dasar pengenaan pajak</td><td class="num">{{ format_rupiah($totals->tax_base ?? 0) }}</td><td><span class="badge-mkt warn">Default = nilai bersih; dapat diubah lewat konfigurasi</span></td></tr>
                    <tr><td>10</td><td>Pajak terutang</td><td class="num">{{ ($totals->taxed_orders ?? 0) > 0 ? format_rupiah($totals->tax_payable) : '—' }}</td><td>
                        @if (($totals->taxed_orders ?? 0) > 0)
                            <span class="badge-mkt ok">Dihitung dari konfigurasi tarif aktif ({{ format_angka($totals->taxed_orders) }} transaksi)</span>
                        @else
                            <span class="badge-mkt warn">Belum dihitung — belum ada konfigurasi pajak aktif</span>
                        @endif
                    </td></tr>
                </tbody>
            </table>
        </div>
        <div class="alert-mkt info small-mkt mt-3 mb-0">
            <strong>Catatan metodologi:</strong> 15 kolom Order.all adalah fondasi transaksi, bukan sumber lengkap perhitungan pajak. Data settlement/laporan keuangan Shopee ({{ format_angka($settlementCount) }} baris settlement tersimpan) akan dipakai untuk biaya marketplace &amp; administrasi setelah format resminya dikonfirmasi. Tarif pajak &amp; dasar pengenaan ditetapkan lewat menu Pengaturan → Konfigurasi Pajak setelah disetujui bagian akuntansi.
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="gear" /></span>
        <div><h2 class="panel-title">Konfigurasi Pajak Aktif</h2></div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap table-scroll-mobile">
            <table class="table-mkt">
                <thead><tr><th>Nama</th><th>Jenis</th><th class="num">Tarif</th><th>Dasar Pengenaan</th><th>Berlaku</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($configs as $c)
                        <tr>
                            <td class="fw-semibold">{{ $c->name }}</td>
                            <td>{{ $c->tax_type }}</td>
                            <td class="num">{{ $c->rate !== null ? format_desimal($c->rate, 2).'%' : '—' }}</td>
                            <td>{{ $c->base_component ?? '-' }}</td>
                            <td>{{ $c->effective_from ?? '-' }} s.d. {{ $c->effective_to ?? '-' }}</td>
                            <td><span class="badge-mkt {{ $c->is_active ? 'ok' : 'neutral' }}">{{ $c->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="6">Belum ada konfigurasi pajak. Tambahkan di menu Pengaturan setelah aturan pajak perusahaan ditetapkan.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
