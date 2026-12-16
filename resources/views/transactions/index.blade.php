@extends('layouts.app')
@section('title', 'Daftar Transaksi')
@section('section', 'transactions-dashboard')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="chart" /></span>
    <div>
        <h1 class="page-title">Daftar Transaksi</h1>
        <p class="page-sub">{{ $filter->label() }} · {{ $filter->rangeLabel() }} · pencarian, filter, sorting, pagination server-side</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('transactions.dashboard', request()->except(['q','status','sort','dir','page'])) }}">Dashboard Transaksi</a>
        <a class="btn btn-mkt-primary btn-sm" href="{{ route('transactions.export', request()->except('page')) }}"><x-icon name="download" /> Export Excel</a>
    </div>
</div>

<form class="filter-bar" method="get" action="{{ route('transactions.index') }}">
    <div class="f-item">
        <label for="f-shop">Toko</label>
        <select class="form-select form-select-sm" id="f-shop" name="shop">
            <option value="">Semua Toko</option>
            @foreach ($shops as $s)
                <option value="{{ $s['code'] }}" @selected($filter->shopCode === $s['code'])>{{ $s['name'] }}</option>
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
    <div class="f-item">
        <label for="f-from">Dari Tanggal</label>
        <input class="form-control form-control-sm" type="date" id="f-from" name="from" value="{{ $filter->from ?? '' }}" title="Bila diisi, rentang tanggal menggantikan filter tahun/bulan">
    </div>
    <div class="f-item">
        <label for="f-to">Sampai Tanggal</label>
        <input class="form-control form-control-sm" type="date" id="f-to" name="to" value="{{ $filter->to ?? '' }}" title="Bila diisi, rentang tanggal menggantikan filter tahun/bulan">
    </div>
    <div class="f-item">
        <label for="f-status">Status</label>
        <select class="form-select form-select-sm" id="f-status" name="status">
            <option value="">Semua Status</option>
            @foreach (config('marketplace.status_labels') as $k => $label)
                <option value="{{ $k }}" @selected($status === $k)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item" style="min-width:230px">
        <label for="f-q">Cari</label>
        <input class="form-control form-control-sm" type="search" id="f-q" name="q" value="{{ $q }}" placeholder="No. pesanan, resi, pembeli, produk, SKU">
    </div>
    <input type="hidden" name="sort" value="{{ $sort }}">
    <input type="hidden" name="dir" value="{{ $dir }}">
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('transactions.index') }}">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-body pt-3">
        <div class="table-wrap">
            <table class="table-mkt">
                <thead>
                    <tr>
                        <th>No. Pesanan</th><th>Waktu Dibuat</th><th>Toko</th><th>Pembeli</th><th>Produk</th>
                        <th>Status</th><th class="num">Qty</th><th class="num">Subtotal</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $o)
                        <tr>
                            <td class="mono">{{ $o->marketplace_order_no }}</td>
                            <td>{{ $o->order_created_at?->format('d M Y H:i') }}</td>
                            <td>{{ $o->shop?->name }}</td>
                            <td>{{ $o->buyer_username ?? '-' }}</td>
                            <td class="small">
                                @foreach ($o->items->take(2) as $it)
                                    <div>{{ \Illuminate\Support\Str::limit($it->product_name, 46) }} @if ($it->variation)<span class="text-muted-mkt">· {{ \Illuminate\Support\Str::limit($it->variation, 20) }}</span>@endif</div>
                                @endforeach
                                @if ($o->items->count() > 2)
                                    <div class="text-muted-mkt">+{{ $o->items->count() - 2 }} item lain</div>
                                @endif
                            </td>
                            <td>@include('imports.partials.order-status-badge', ['status' => $o->status])</td>
                            <td class="num">{{ format_angka($o->product_count) }}</td>
                            <td class="num">{{ format_rupiah($o->subtotal) }}</td>
                            <td><button class="btn btn-mkt-soft btn-sm js-order-detail" type="button" data-url="{{ route('transactions.show', $o) }}" data-order="{{ $o->marketplace_order_no }}">Detail</button></td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="9">Tidak ada transaksi yang cocok dengan filter/pencarian.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('partials.pagination', ['paginator' => $orders])
    </div>
</div>

{{-- Modal detail transaksi --}}
<div class="modal fade" id="orderDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-800">Detail Transaksi <span class="mono" id="odOrderNo"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body" id="orderDetailBody">
                <div class="skeleton mb-2" style="height:18px;width:60%"></div>
                <div class="skeleton mb-2" style="height:14px;width:85%"></div>
                <div class="skeleton" style="height:120px"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-mkt-outline btn-sm" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/transactions.js') }}?v={{ asset_version('assets/js/transactions.js') }}"></script>
@endpush
