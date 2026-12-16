@extends('layouts.app')
@section('title', 'Detail Transaksi')
@section('section', 'transactions-dashboard')

@section('content')
<div class="breadcrumb-mkt"><a href="{{ route('transactions.index') }}">Daftar Transaksi</a> / {{ $order->marketplace_order_no }}</div>
<div class="page-head">
    <span class="page-head-icon"><x-icon name="file" /></span>
    <div>
        <h1 class="page-title">Pesanan {{ $order->marketplace_order_no }}</h1>
        <p class="page-sub">{{ $order->shop?->name }} · {{ $order->buyer_username ?? 'Tanpa pembeli' }} · {{ $order->order_created_at?->format('d M Y H:i') }}</p>
    </div>
    <div class="page-head-actions">@include('imports.partials.order-status-badge', ['status' => $order->status])</div>
</div>
<div class="row g-4">
    <div class="col-lg-5">
        <div class="panel"><div class="panel-head"><span class="panel-ico"><x-icon name="file" /></span><div><h2 class="panel-title">Informasi Pesanan</h2></div></div>
            <div class="panel-body"><dl class="kv mb-0">
                <dt>No. Resi</dt><dd>{{ $order->tracking_no ?? '-' }}</dd>
                <dt>Opsi Pengiriman</dt><dd>{{ $order->shipping_option ?? '-' }}</dd>
                <dt>Metode Pembayaran</dt><dd>{{ $order->payment_method ?? '-' }}</dd>
                <dt>Kota / Provinsi</dt><dd>{{ $order->city ?? '-' }} / {{ $order->province ?? '-' }}</dd>
                <dt>Waktu Selesai</dt><dd>{{ $order->order_completed_at?->format('d M Y H:i') ?? '-' }}</dd>
                <dt>Alasan Pembatalan</dt><dd>{{ $order->cancel_reason ?? '-' }}</dd>
                <dt>Status Gagal Kirim</dt><dd>{{ $order->failed_delivery_status ?? '-' }}</dd>
                <dt>Kompensasi</dt><dd>{{ format_rupiah($order->compensation_amount) }}</dd>
                <dt>Subtotal Pesanan</dt><dd>{{ format_rupiah($order->subtotal) }}</dd>
            </dl></div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="panel mb-4"><div class="panel-head"><span class="panel-ico"><x-icon name="box" /></span><div><h2 class="panel-title">Item Produk</h2></div></div>
            <div class="panel-body pt-2"><div class="table-wrap"><table class="table-mkt">
                <thead><tr><th>Produk</th><th>SKU</th><th>Variasi</th><th class="num">Qty</th><th class="num">Harga</th><th class="num">Subtotal</th></tr></thead>
                <tbody>
                    @foreach ($order->items as $it)
                        <tr><td>{{ $it->product_name }}</td><td class="mono small">{{ $it->sku ?? '-' }}</td><td>{{ $it->variation ?? '-' }}</td>
                            <td class="num">{{ format_angka($it->quantity) }}</td><td class="num">{{ format_rupiah($it->price_after_discount) }}</td><td class="num">{{ format_rupiah($it->subtotal) }}</td></tr>
                    @endforeach
                </tbody>
            </table></div></div>
        </div>
        <div class="panel mb-4"><div class="panel-head"><span class="panel-ico"><x-icon name="clock" /></span><div><h2 class="panel-title">Riwayat Status</h2></div></div>
            <div class="panel-body pt-2"><div class="table-wrap"><table class="table-mkt">
                <thead><tr><th>Waktu</th><th>Kejadian</th><th>Sumber</th><th>Status Lama → Baru</th><th>Catatan</th></tr></thead>
                <tbody>
                    @forelse ($order->events->sortByDesc('occurred_at') as $ev)
                        <tr><td>{{ $ev->occurred_at?->format('d M Y H:i:s') }}</td><td><span class="badge-mkt info">{{ $ev->event_type }}</span></td><td>{{ $ev->source }}</td>
                            <td>{{ $ev->old_status ?? '-' }} → {{ $ev->new_status ?? '-' }}</td><td class="small">{{ $ev->notes }}</td></tr>
                    @empty
                        <tr class="empty-row"><td colspan="5">Belum ada riwayat.</td></tr>
                    @endforelse
                </tbody>
            </table></div></div>
        </div>
        <div class="panel"><div class="panel-head"><span class="panel-ico"><x-icon name="undo" /></span><div><h2 class="panel-title">Pengembalian / Refund</h2></div></div>
            <div class="panel-body">
                @forelse ($order->returns as $ret)
                    <div class="mb-2 pb-2 border-bottom">
                        <div class="fw-800">{{ $ret->marketplace_return_no }}</div>
                        <div class="small-mkt text-muted-mkt">{{ $ret->return_type }} · {{ $ret->status }} · Alasan: {{ $ret->reason ?? '-' }} · Refund {{ format_rupiah($ret->refund_total) }}</div>
                    </div>
                @empty
                    <p class="text-muted-mkt mb-0">Tidak ada data pengembalian.</p>
                @endforelse
            </div>
        </div>
    </div>
</div>
@endsection
