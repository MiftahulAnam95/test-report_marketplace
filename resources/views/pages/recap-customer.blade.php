@extends('layouts.app')

@section('title', 'Rekap Data CS '.$marketplace['label'])
@section('section', 'recap-customer')
@section('marketplace', $marketplaceKey)

@section('content')
<main class="app-content"
      id="recapCustomerPage"
      data-marketplace="{{ $marketplaceKey }}"
      data-cs-column="{{ $csColumn }}"
      data-action-endpoint="{{ url('/') }}">
    <div class="app-header">
        <div>
            <h1>Rekap Data CS {{ $marketplace['label'] }}</h1>
            <p>Kelompokkan data {{ $marketplace['label'] }} per nilai kolom <code>{{ $csColumn }}</code> (customer service), dengan jumlah baris dan jumlah nominal.</p>
        </div>
        <span class="app-badge">Marketplace: {{ $marketplace['label'] }}</span>
    </div>

    <section class="panel mb-4 p-3 p-md-4">
        <h2 class="h6 fw-bold mb-3">Filter rekap</h2>
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-3">
                <label for="csColumn" class="form-label small mb-1">Kolom CS</label>
                <input id="csColumn" type="text" class="form-control form-control-sm" list="csColumnList" maxlength="255" value="{{ $csColumn }}">
                <datalist id="csColumnList"></datalist>
            </div>
            <div class="col-12 col-md-3">
                <label for="csValueColumn" class="form-label small mb-1">Kolom nominal (opsional)</label>
                <input id="csValueColumn" type="text" class="form-control form-control-sm" list="csValueColumnList" maxlength="255" placeholder="mis. Total Penjualan">
                <datalist id="csValueColumnList"></datalist>
            </div>
            <div class="col-8 col-md-2">
                <label for="csYear" class="form-label small mb-1">Tahun (opsional)</label>
                <input id="csYear" type="number" class="form-control form-control-sm" min="2000" max="2100" placeholder="semua">
            </div>
            <div class="col-4 col-md-2 d-grid">
                <button id="csRun" type="button" class="btn btn-sm btn-primary">Hitung</button>
            </div>
        </div>
        <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>CS / Customer</th><th class="text-end">Jumlah baris</th><th class="text-end">Jumlah nominal</th></tr></thead>
                <tbody id="csRows"><tr><td colspan="3" class="text-center text-secondary py-3">Klik Hitung untuk memuat rekap.</td></tr></tbody>
            </table>
        </div>
        <p class="small text-secondary mt-2 mb-0">Hanya nilai yang diproyeksikan (row sukses, di bawah batas proyeksi) yang ikut dihitung. Kolom nominal kosong = hitung baris saja.</p>
    </section>
</main>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/recap.js') }}?v={{ asset_version('assets/js/recap.js') }}" defer></script>
@endsection
