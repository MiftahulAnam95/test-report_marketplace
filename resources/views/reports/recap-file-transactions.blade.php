@extends('layouts.app')
@section('title', 'Daftar Transaksi — Details Rekap File')
@section('section', 'recap-file')

@section('content')
<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="file" /></span>
        <div>
            <h2 class="panel-title">Daftar Transaksi</h2>
            <p class="panel-sub">Periode {{ $monthLabel }}{{ $shopName !== '' ? ' · Toko: '.$shopName : '' }} · {{ format_angka($orders->count()) }} transaksi · pencarian, filter, sorting (DataTables)</p>
        </div>
        <div class="panel-actions">
            <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.file', $backParams) }}">Kembali ke Rekap</a>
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
        </form>

        <div class="table-wrap mt-3">
            <table class="table-mkt" data-dt-page-length="25">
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
                            <td class="small">{{ ($firstItem?->variation ?: '-') }}</td>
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
