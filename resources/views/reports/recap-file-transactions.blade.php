@extends('layouts.app')
@section('title', 'Detail Rekap File')
@section('section', 'recap-file')

@section('content')
<a class="page-back" href="{{ route('recap.file', $backParams) }}">← Kembali ke Rekap Per File</a>

<div class="page-head">
    <span class="page-head-icon"><x-icon name="file" /></span>
    <div>
        <h1 class="page-title">Detail Rekap File</h1>
        <p class="page-sub">Periode: {{ $rangeLabel }} &nbsp;|&nbsp; Total {{ format_angka($files->count()) }} File &nbsp;|&nbsp; Total {{ format_angka($monthRecap['orders']) }} Transaksi</p>
    </div>
</div>

{{-- Kartu statistik periode terpilih — sama dengan halaman Rekap Per File --}}
@php
    $r = $monthRecap;
    $totalOrders = $r['orders'];
    $pct = fn ($n) => $totalOrders > 0 ? round($n / $totalOrders * 100, 1) : 0.0;
@endphp
<div class="stat-grid" style="grid-template-columns:repeat(5,minmax(0,1fr))">
    <div class="stat-card total">
        <span class="stat-ico"><x-icon name="layers" /></span>
        <div class="min-w-0">
            <div class="stat-label">Total Transaksi</div>
            <div class="stat-value">{{ format_angka($totalOrders) }}</div>
            <div class="stat-note">{{ $monthLabel }} · {{ $files->count() }} file</div>
        </div>
    </div>
    <div class="stat-card ok">
        <span class="stat-ico"><x-icon name="check" /></span>
        <div class="min-w-0">
            <div class="stat-label">Success</div>
            <div class="stat-value">{{ format_angka($r['completed']) }} <small>({{ format_persen($pct($r['completed'])) }})</small></div>
            <div class="stat-note">Pesanan selesai</div>
        </div>
    </div>
    <div class="stat-card cancel">
        <span class="stat-ico"><x-icon name="x" /></span>
        <div class="min-w-0">
            <div class="stat-label">Cancel</div>
            <div class="stat-value">{{ format_angka($r['cancelled']) }} <small>({{ format_persen($pct($r['cancelled'])) }})</small></div>
            <div class="stat-note">Pesanan dibatalkan</div>
        </div>
    </div>
    <div class="stat-card return">
        <span class="stat-ico"><x-icon name="undo" /></span>
        <div class="min-w-0">
            <div class="stat-label">Return</div>
            <div class="stat-value">{{ format_angka($r['returns']) }} <small>({{ format_persen($pct($r['returns'])) }})</small></div>
            <div class="stat-note">Refund {{ format_rupiah($r['refund']) }}</div>
        </div>
    </div>
    <div class="stat-card bad">
        <span class="stat-ico"><x-icon name="alert" /></span>
        <div class="min-w-0">
            <div class="stat-label">Failed</div>
            <div class="stat-value">{{ format_angka($r['failed_delivery']) }} <small>({{ format_persen($pct($r['failed_delivery'])) }})</small></div>
            <div class="stat-note">Gagal kirim</div>
        </div>
    </div>
</div>

<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="file" /></span>
        <div>
            <h2 class="panel-title">Daftar Transaksi</h2>
            <p class="panel-sub">Pencarian, filter Kategori Transaksi &amp; File, sorting (DataTables)</p>
        </div>
    </div>
    <div class="panel-body pt-2">
        <form class="filter-bar" method="get" action="{{ route('recap.file.transactions') }}">
            @foreach ($backParams as $bpKey => $bpVal)
                <input type="hidden" name="{{ $bpKey }}" value="{{ $bpVal }}">
            @endforeach
            <div class="f-item" style="flex: 1 1 260px; min-width: 220px;">
                <label for="dt-q">Cari</label>
                <input class="form-control form-control-sm" type="search" id="dt-q" name="q" value="{{ $q }}" placeholder="Cari no. pesanan, SKU, username...">
            </div>
            <div class="f-item">
                <label for="dt-status">Kategori Transaksi</label>
                <select class="form-select form-select-sm" id="dt-status" name="status" data-auto-submit>
                    <option value="">Semua Status</option>
                    @foreach ($statuses as $statusKey => $statusLabel)
                        <option value="{{ $statusKey }}" @selected($status === $statusKey)>{{ $statusLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="f-item" style="min-width: 260px;">
                <label for="dt-file">File</label>
                <select class="form-select form-select-sm" id="dt-file" name="file" data-auto-submit>
                    <option value="">Semua File</option>
                    @foreach ($files as $f)
                        <option value="{{ $f->id }}" @selected($selectedFile !== null && $selectedFile->id === $f->id)>{{ $f->original_name }} ({{ $f->fileTypeLabel() }})</option>
                    @endforeach
                </select>
            </div>
            {{-- Jumlah baris per halaman: dikendalikan client-side lewat DataTables
                 (tanpa name — tidak ikut submit form filter). --}}
            <div class="f-item">
                <label for="dt-length">Baris</label>
                <select class="form-select form-select-sm" id="dt-length" data-dt-length="#tbl-detail-rekap">
                    <option value="10">10 baris</option>
                    <option value="25" selected>25 baris</option>
                    <option value="50">50 baris</option>
                    <option value="100">100 baris</option>
                </select>
            </div>
        </form>

        <div class="table-wrap mt-3">
            <table class="table-mkt" id="tbl-detail-rekap" data-dt-page-length="25" data-dt-scroll-x="1">
                <thead>
                    <tr>
                        <th>No. Pesanan</th><th>No. Resi</th><th>Opsi Pengiriman</th><th>Waktu Pesanan Dibuat</th>
                        <th>Metode Pembayaran</th><th>Nama Produk</th><th>Nomor Referensi SKU</th><th>Nama Variasi</th>
                        <th class="num">Harga Setelah Diskon</th><th class="num">Jumlah</th><th class="num">Subtotal Pesanan</th>
                        <th>Username (Pembeli)</th><th>Kota/Kabupaten</th><th>Provinsi</th><th>Waktu Pesanan Selesai</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($orders as $o)
                        @php $firstItem = $o->items->first(); @endphp
                        <tr>
                            <td class="mono">{{ $o->marketplace_order_no }}</td>
                            <td class="mono">{{ $o->tracking_no ?? '-' }}</td>
                            <td>{{ $o->shipping_option ?? '-' }}</td>
                            <td>{{ $o->order_created_at?->format('d M Y H:i') ?? '-' }}</td>
                            <td>{{ $o->payment_method ?? '-' }}</td>
                            <td class="small">
                                @if ($firstItem !== null)
                                    <div>{{ \Illuminate\Support\Str::limit($firstItem->product_name, 46) }}</div>
                                    @if ($o->items->count() > 1)
                                        <div class="text-muted-mkt">+{{ $o->items->count() - 1 }} item lain</div>
                                    @endif
                                @else
                                    -
                                @endif
                            </td>
                            <td class="mono small">{{ $firstItem?->sku ?? '-' }}</td>
                            <td class="small">{{ \Illuminate\Support\Str::limit($firstItem?->variation ?? '', 30) ?: '-' }}</td>
                            <td class="num">{{ $firstItem !== null ? format_rupiah((float) $firstItem->price_after_discount) : '-' }}</td>
                            <td class="num">{{ format_angka((float) $o->product_count) }}</td>
                            <td class="num">{{ format_rupiah((float) $o->subtotal) }}</td>
                            <td>{{ $o->buyer_username ?? '-' }}</td>
                            <td>{{ $o->city ?? '-' }}</td>
                            <td>{{ $o->province ?? '-' }}</td>
                            <td>{{ $o->order_completed_at?->format('d M Y H:i') ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="15">Tidak ada transaksi yang cocok dengan filter/pencarian.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
