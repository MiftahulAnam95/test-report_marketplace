@extends('layouts.app')
@section('title', 'Detail Pesanan')
@section('section', 'transactions-dashboard')

@section('content')
<div class="detail-pesanan">
    {{-- Tombol back: kembali ke halaman sebelumnya (utamanya Detail Transaksi Customer);
         fallback ke Daftar Transaksi bila tidak ada riwayat. --}}
    <a class="page-back" href="{{ url()->previous(route('transactions.index')) }}">← Kembali ke Detail Customer</a>

    <div class="page-head">
        <div>
            <h1 class="page-title">Detail Pesanan</h1>
            <p class="page-sub">{{ $order->shop?->name }}</p>
        </div>
    </div>

    <div class="d-flex align-items-center gap-3 flex-wrap mb-4">
        <div class="fw-800">No Pesanan: {{ $order->marketplace_order_no }}</div>
        @include('imports.partials.order-status-badge', ['status' => $order->status])
    </div>

    {{-- Kartu informasi — 3 kolom sejajar, nilai tampil sebagai field readonly. --}}
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="panel h-100"><div class="panel-body">
                <div class="mb-3">
                    <label class="form-label mb-1" for="od-username">Nama Username</label>
                    <input class="form-control" id="od-username" type="text" readonly value="{{ $order->buyer_username ?? '-' }}">
                </div>
                <div class="mb-3">
                    <label class="form-label mb-1" for="od-province">Asal Provinsi</label>
                    <input class="form-control" id="od-province" type="text" readonly value="{{ $order->province ?? '-' }}">
                </div>
                <div class="mb-0">
                    <label class="form-label mb-1" for="od-city">Asal Kota / Kabupaten</label>
                    <input class="form-control" id="od-city" type="text" readonly value="{{ $order->city ?? '-' }}">
                </div>
            </div></div>
        </div>
        <div class="col-md-4">
            <div class="panel h-100"><div class="panel-body">
                <div class="mb-3">
                    <label class="form-label mb-1" for="od-resi">No Resi</label>
                    <input class="form-control" id="od-resi" type="text" readonly value="{{ $order->tracking_no ?? '-' }}">
                </div>
                <div class="mb-3">
                    <label class="form-label mb-1" for="od-shipping">Metode Pengiriman</label>
                    <input class="form-control" id="od-shipping" type="text" readonly value="{{ $order->shipping_option ?? '-' }}">
                </div>
                <div class="mb-0">
                    <label class="form-label mb-1" for="od-created">Waktu Pesanan Dibuat</label>
                    <input class="form-control" id="od-created" type="text" readonly value="{{ $order->order_created_at?->format('d M Y, H:i') ?? '-' }}">
                </div>
            </div></div>
        </div>
        <div class="col-md-4">
            <div class="panel h-100"><div class="panel-body">
                <div class="mb-3">
                    <label class="form-label mb-1" for="od-payment">Metode Pembayaran</label>
                    <input class="form-control" id="od-payment" type="text" readonly value="{{ $order->payment_method ?? '-' }}">
                </div>
                <div class="mb-0">
                    <label class="form-label mb-1" for="od-total">Total Nominal</label>
                    <input class="form-control" id="od-total" type="text" readonly value="{{ format_rupiah($order->subtotal) }}">
                </div>
            </div></div>
        </div>
    </div>

    {{-- Daftar Barang Pesanan + Export Data + pencarian produk. --}}
    <div class="panel">
        <div class="panel-head">
            <span class="panel-ico"><x-icon name="box" /></span>
            <div><h2 class="panel-title">Daftar Barang Pesanan</h2></div>
        </div>
        <div class="panel-body pt-2">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center mb-3">
                <a class="btn btn-mkt-outline btn-sm" href="{{ route('transactions.export.order', $order) }}"><x-icon name="download" /> Export Data</a>
                <input class="form-control" type="search" id="itemSearch" placeholder="Cari Produk" aria-label="Cari Produk" style="max-width:300px">
            </div>
            <div class="table-wrap">
                <table class="table-mkt" id="tbl-order-items">
                    <thead>
                        <tr>
                            <th>No</th><th>Nama Produk</th><th>No Ref SKU</th><th>Nama Variasi</th>
                            <th class="num">Harga Setelah Diskon</th><th class="text-center">Qty</th><th class="num">Sub Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($order->items as $it)
                            <tr>
                                <td>{{ $loop->iteration }}</td>
                                <td>{{ $it->product_name }}</td>
                                <td class="mono small">{{ $it->sku ?? '-' }}</td>
                                <td>{{ $it->variation ?: '-' }}</td>
                                <td class="num">{{ format_rupiah((float) $it->price_after_discount) }}</td>
                                <td class="text-center">{{ format_angka((float) $it->quantity) }}</td>
                                <td class="num">{{ format_rupiah((float) $it->subtotal) }}</td>
                            </tr>
                        @empty
                            <tr class="empty-row"><td colspan="7">Belum ada barang pada pesanan ini.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
(function () {
  'use strict';
  var q = document.getElementById('itemSearch');
  var table = document.getElementById('tbl-order-items');
  if (!q || !table) return;
  q.addEventListener('input', function () {
    var v = q.value.toLowerCase().trim();
    Array.prototype.forEach.call(table.querySelectorAll('tbody tr:not(.empty-row)'), function (tr) {
      tr.style.display = tr.textContent.toLowerCase().indexOf(v) === -1 ? 'none' : '';
    });
  });
})();
</script>
@endpush
@endsection
