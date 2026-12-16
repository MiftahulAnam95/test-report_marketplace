@extends('layouts.app')
@section('title', 'Mapping Produk')
@section('section', 'mapping')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="tag" /></span>
    <div>
        <h1 class="page-title">Mapping Produk Marketplace</h1>
        <p class="page-sub">Hubungkan produk Shopee hasil import (nama, SKU, variasi) dengan ID produk website perusahaan.</p>
    </div>
</div>

@if (! $adapterAvailable)
    <div class="alert-mkt info mb-3"><strong>Integrasi master produk website belum aktif.</strong> {{ $adapterMessage }}</div>
@endif

<div class="tabs-mkt mb-3">
    <a class="{{ $status === '' ? 'is-active' : '' }}" href="{{ route('mapping.index', request()->except(['status', 'page'])) }}">Semua ({{ format_angka($counts['all']) }})</a>
    <a class="{{ $status === 'pending' ? 'is-active' : '' }}" href="{{ route('mapping.index', array_merge(request()->except(['status', 'page']), ['status' => 'pending'])) }}">Pending / Belum dimapping ({{ format_angka($counts['pending']) }})</a>
    <a class="{{ $status === 'matched' ? 'is-active' : '' }}" href="{{ route('mapping.index', array_merge(request()->except(['status', 'page']), ['status' => 'matched'])) }}">Matched ({{ format_angka($counts['matched']) }})</a>
    <a class="{{ $status === 'rejected' ? 'is-active' : '' }}" href="{{ route('mapping.index', array_merge(request()->except(['status', 'page']), ['status' => 'rejected'])) }}">Rejected ({{ format_angka($counts['rejected']) }})</a>
</div>

<form class="filter-bar" method="get" action="{{ route('mapping.index') }}">
    @if ($status !== '')<input type="hidden" name="status" value="{{ $status }}">@endif
    <div class="f-item" style="min-width:260px">
        <label for="f-q">Cari</label>
        <input class="form-control form-control-sm" type="search" id="f-q" name="q" value="{{ $q }}" placeholder="Nama produk Shopee, SKU Shopee, variasi, ID website">
    </div>
    <div class="f-item">
        <label for="f-sort">Urutkan</label>
        <select class="form-select form-select-sm" id="f-sort" name="sort">
            @foreach (['product_name' => 'Nama Produk', 'sku' => 'SKU', 'status' => 'Status', 'mapped_at' => 'Waktu Mapping'] as $k => $label)
                <option value="{{ $k }}" @selected($sort === $k)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item" style="min-width:100px">
        <label for="f-dir">Arah</label>
        <select class="form-select form-select-sm" id="f-dir" name="dir">
            <option value="asc" @selected($dir === 'asc')>Naik</option>
            <option value="desc" @selected($dir === 'desc')>Turun</option>
        </select>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('mapping.index') }}">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-body pt-3">
        <div class="table-wrap">
            <table class="table-mkt">
                <thead>
                    <tr><th>Nama Produk Shopee</th><th>SKU Shopee</th><th>Variasi</th><th>Akun</th><th>ID Produk Website</th><th>Status</th><th>Diubah</th><th></th></tr>
                </thead>
                <tbody>
                    @forelse ($mappings as $m)
                        @php $canEdit = auth()->user()->canManage(); @endphp
                        <tr>
                            <td class="fw-semibold" style="max-width:320px">{{ $m->product_name }}</td>
                            <td class="mono small">{{ $m->sku ?? '-' }}</td>
                            <td>{{ $m->variation ?? '-' }}</td>
                            <td class="small">{{ $m->account?->label ?? '-' }}</td>
                            <td>
                                @if ($m->website_product_id)
                                    <span class="mono small">{{ $m->website_product_id }}</span>
                                    @if ($m->website_product_label)<div class="small-mkt text-muted-mkt">{{ $m->website_product_label }}</div>@endif
                                @else
                                    <span class="text-muted-mkt">—</span>
                                @endif
                            </td>
                            <td>
                                @php $smap = ['pending' => ['neutral', 'Pending'], 'matched' => ['ok', 'Matched'], 'rejected' => ['bad', 'Rejected']]; [$cls, $label] = $smap[$m->status] ?? ['neutral', $m->status]; @endphp
                                <span class="badge-mkt {{ $cls }}">{{ $label }}</span>
                            </td>
                            <td class="small">{{ $m->mapped_at?->format('d M Y H:i') ?? '-' }} @if ($m->mapper)<div class="text-muted-mkt">{{ $m->mapper->name }}</div>@endif</td>
                            <td class="text-nowrap">
                                @if ($canEdit)
                                    <button class="btn btn-mkt-soft btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#mappingModal" data-mapping-modal
                                        data-action="{{ route('mapping.update', $m) }}"
                                        data-name="{{ $m->product_name }}"
                                        data-sku="{{ $m->sku }}" data-variation="{{ $m->variation }}"
                                        data-status="{{ $m->status }}"
                                        data-product-id="{{ $m->website_product_id }}"
                                        data-product-label="{{ $m->website_product_label }}"
                                        data-notes="{{ $m->notes }}">Mapping</button>
                                @else
                                    <span class="small-mkt text-muted-mkt">Hanya lihat</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="8">Belum ada produk hasil import. Produk akan muncul otomatis setelah file Order.all diproses.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('partials.pagination', ['paginator' => $mappings])
    </div>
</div>

<div class="modal fade" id="mappingModal" tabindex="-1" aria-hidden="true" data-search-url="{{ route('mapping.search') }}">
    <div class="modal-dialog">
        <form class="modal-content" method="post" id="mappingForm" action="">
            @csrf
            @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title fw-800">Mapping Produk</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="form-label mb-1">Produk Shopee</div>
                    <div class="fw-800" id="mmName" style="word-break:break-word"></div>
                    <div class="small-mkt text-muted-mkt">SKU: <span id="mmSku"></span> · Variasi: <span id="mmVariation"></span></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="mmStatus">Status Mapping <span class="text-danger">*</span></label>
                    <select class="form-select" id="mmStatus" name="status" required>
                        <option value="pending">Pending (belum dimapping)</option>
                        <option value="matched">Matched (terhubung ke produk website)</option>
                        <option value="rejected">Rejected (tidak dipakai)</option>
                    </select>
                </div>
                <div class="mb-3" id="mmWebsiteBox">
                    <label class="form-label" for="mmProductId">ID Produk Website</label>
                    <div class="d-flex gap-2">
                        <input class="form-control" type="text" id="mmProductId" name="website_product_id" maxlength="64" placeholder="mis. 12345 (ID produk master website)">
                        <button class="btn btn-mkt-outline btn-sm text-nowrap" type="button" id="mmSearchBtn" title="Cari ke master produk website (bila adapter aktif)"><x-icon name="search" /> Cari</button>
                    </div>
                    <div class="form-text" id="mmAdapterHint">Referensi disimpan sebagai website_product_id; foreign key ke tabel produk website ditambahkan setelah struktur database website diberikan.</div>
                    <div id="mmSearchResults" class="list-group list-group-flush small-mkt mt-1"></div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="mmLabel">Nama Produk Website (opsional)</label>
                    <input class="form-control" type="text" id="mmLabel" name="website_product_label" maxlength="255" placeholder="Label produk website untuk tampilan">
                </div>
                <div class="mb-0">
                    <label class="form-label" for="mmNotes">Catatan</label>
                    <textarea class="form-control" id="mmNotes" name="notes" rows="2" maxlength="1000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-mkt-outline btn-sm" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-mkt-primary btn-sm">Simpan Mapping</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/mapping.js') }}?v={{ asset_version('assets/js/mapping.js') }}"></script>
@endpush
