@extends('layouts.app')
@section('title', 'Detail Customer')
@section('section', 'recap-customer')

@section('content')
<a class="page-back" href="{{ route('recap.customer', $backParams) }}">← Kembali ke Rekap Per Customer</a>

<div class="page-head">
    <span class="page-head-icon"><x-icon name="users" /></span>
    <div>
        <h1 class="page-title">Detail Transaksi: {{ $selectedCustomer }}</h1>
        <p class="page-sub">{{ format_angka($detail->count()) }} pesanan terakhir (maks. 50) pada {{ $filter->label() }}{{ $shopName !== '' ? ' · Toko '.$shopName : '' }}</p>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="file" /></span>
        <div>
            <h2 class="panel-title">Daftar Pesanan</h2>
        </div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap table-scroll-mobile">
            <table class="table-mkt table-detail-customer">
                <thead><tr><th>No.</th><th>No. Pesanan</th><th>Waktu</th><th>Toko</th><th>Status</th><th class="num">Qty</th><th class="num">Subtotal</th><th class="num">Refund</th><th>AKSI</th></tr></thead>
                <tbody>
                    @forelse ($detail as $o)
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td class="mono">{{ $o->marketplace_order_no }}</td>
                            <td>{{ $o->order_created_at?->format('d M Y H:i') }}</td>
                            <td>{{ $o->shop?->name }}</td>
                            <td>@include('imports.partials.order-status-badge', ['status' => $o->status])</td>
                            <td class="num">{{ format_angka($o->product_count) }}</td>
                            <td class="num">{{ format_rupiah($o->subtotal) }}</td>
                            <td class="num">{{ format_rupiah($o->returns->filter(fn ($r) => \App\Models\SalesReturn::isCompletedRefundStatus($r->status))->sum('refund_total')) }}</td>
                            <td><a class="btn btn-mkt-soft btn-sm" href="{{ route('transactions.show', $o) }}" title="Buka detail pesanan" aria-label="Buka detail pesanan {{ $o->marketplace_order_no }}"><x-icon name="eye" /></a></td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="9">Tidak ada pesanan pada rentang ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
