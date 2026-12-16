@extends('layouts.app')

@section('title', 'Rekap Data File '.$marketplace['label'])
@section('section', 'recap-file')
@section('marketplace', $marketplaceKey)

@section('content')
<main class="app-content"
      id="recapFilePage"
      data-marketplace="{{ $marketplaceKey }}"
      data-action-endpoint="{{ url('/') }}"
      data-uploads-endpoint="{{ url('/api/uploads') }}">
    <div class="app-header">
        <div>
            <h1>Rekap Data File {{ $marketplace['label'] }}</h1>
            <p>Daftar file {{ $marketplace['label'] }} yang tersimpan dan jumlah satu kolom angka per bulan laporan.</p>
        </div>
        <span class="app-badge">Marketplace: {{ $marketplace['label'] }}</span>
    </div>

    <section class="panel mb-4 p-3 p-md-4">
        <h2 class="h6 fw-bold mb-3">Rekap bulanan {{ $marketplace['label'] }}</h2>
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-5">
                <label for="recapColumn" class="form-label small mb-1">Nama kolom angka</label>
                <input id="recapColumn" type="text" class="form-control form-control-sm" list="recapColumnList" maxlength="255" placeholder="mis. Total Penjualan">
                <datalist id="recapColumnList"></datalist>
            </div>
            <div class="col-8 col-md-3">
                <label for="recapYear" class="form-label small mb-1">Tahun</label>
                <input id="recapYear" type="number" class="form-control form-control-sm" min="2000" max="2100" value="{{ now()->year }}">
            </div>
            <div class="col-4 col-md-2 d-grid">
                <button id="recapRun" type="button" class="btn btn-sm btn-primary">Hitung</button>
            </div>
        </div>
        <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Periode</th><th class="text-end">Jumlah</th><th class="text-end">Baris terhitung</th></tr></thead>
                <tbody id="recapRows"><tr><td colspan="3" class="text-center text-secondary py-3">Isi nama kolom lalu klik Hitung.</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="panel mb-4" id="fileListPanel">
        <div class="p-3 p-md-4 pb-md-3 d-flex flex-wrap justify-content-between align-items-start gap-2">
            <div>
                <h2 class="h6 fw-bold mb-1">File {{ $marketplace['label'] }} tersimpan</h2>
                <p class="small text-secondary mb-0">Klik "Lihat hasil" untuk membuka detail per row dari database.</p>
            </div>
            <div class="d-flex gap-2 align-items-end">
                <div>
                    <label for="filePeriod" class="form-label small mb-1">Filter periode</label>
                    <input id="filePeriod" type="month" class="form-control form-control-sm">
                </div>
                <button id="reloadFiles" type="button" class="btn btn-sm btn-outline-secondary">Refresh</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Waktu</th><th>Periode</th><th>Nama file</th><th>Pengunggah</th><th>Status</th><th class="text-end">Sukses / Total row</th><th></th></tr></thead>
                <tbody id="fileRows"><tr><td colspan="7" class="text-center text-secondary py-4">Memuat file…</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="panel p-3 p-md-4" id="resultPanel">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
            <div>
                <h2 class="h6 fw-bold mb-1">Hasil parsing file terpilih</h2>
                <p class="small text-secondary mb-0">Detail seluruh row file yang dipilih (tab Berhasil / Gagal).</p>
            </div>
            <div>
                <label for="resultFile" class="form-label small mb-1">File</label>
                <select id="resultFile" class="form-select form-select-sm"><option value="all">Semua file</option></select>
            </div>
        </div>
        <div class="nav nav-tabs" role="tablist" aria-label="Status parsing">
            <button id="tabSuccess" class="nav-link active" role="tab" aria-selected="true" aria-controls="resultBody" type="button">Berhasil <span id="resultSuccess" class="badge text-bg-success">0</span></button>
            <button id="tabFailed" class="nav-link" role="tab" aria-selected="false" aria-controls="resultBody" type="button">Gagal <span id="resultFailed" class="badge text-bg-danger">0</span></button>
        </div>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
            <span id="resultStatus" class="small text-secondary" role="status">Belum ada hasil parsing.</span>
            <button id="reloadResults" type="button" class="btn btn-sm btn-outline-secondary">Refresh hasil</button>
        </div>
        <div id="resultBody" role="tabpanel" aria-labelledby="tabSuccess">
            <div id="resultTables" class="result-scroll" tabindex="0" aria-label="Tabel seluruh data hasil parsing">
                <p class="text-secondary text-center py-4 mb-0">Belum ada data.</p>
            </div>
        </div>
    </section>
</main>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/app.js') }}?v={{ asset_version('assets/js/app.js') }}" defer></script>
<script src="{{ asset('assets/js/recap.js') }}?v={{ asset_version('assets/js/recap.js') }}" defer></script>
@endsection
