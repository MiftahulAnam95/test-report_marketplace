@extends('layouts.app')

@php
    $mpLabel = $marketplace['label'] ?? 'Semua Marketplace';
    $mpKey = $marketplaceKey ?? '';
    $marketplaces = $marketplaces ?? [];
    $scopeQuery = static fn (?string $mp): array => array_filter(['marketplace' => $mp ?? ''], static fn ($v) => $v !== '');
@endphp

@section('title', 'Rekap Data CS — '.$mpLabel)
@section('section', 'recap-customer')
@section('marketplace', $mpKey)

@section('content')
<main class="app-content"
      id="recapCustomerPage"
      data-marketplace="{{ $mpKey }}"
      data-cs-column="{{ $csColumn }}"
      data-action-endpoint="{{ url('/') }}">
    <div class="rf-title">
        <span class="rf-title-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24"><circle cx="9" cy="8" r="3.2"/><path d="M2.5 20c.6-3.4 3.2-5.3 6.5-5.3S14.9 16.6 15.5 20"/><circle cx="17" cy="9" r="2.6"/><path d="M15.6 14.7c2.9-.2 5.2 1.5 5.9 4.6"/></svg>
        </span>
        <div>
            <h1>Rekap per Customer (CS)</h1>
            <p>Kelompokkan data per nilai kolom <code>{{ $csColumn }}</code> (customer service) {{ $mpKey !== '' ? 'untuk '.$mpLabel : 'dari semua marketplace' }}, dengan jumlah baris dan jumlah nominal.</p>
        </div>
        <nav class="rf-tabs" aria-label="Filter marketplace">
            <a class="rf-tab {{ $mpKey === '' ? 'is-active' : '' }}" href="{{ url('/rekap-customer?'.http_build_query($scopeQuery(null))) }}">Semua</a>
            @foreach($marketplaces as $key => $meta)
                <a class="rf-tab {{ $mpKey === $key ? 'is-active' : '' }}" href="{{ url('/rekap-customer/'.$key) }}">{{ $meta['label'] }}</a>
            @endforeach
        </nav>
    </div>

    <section class="rf-panel p-3 p-md-4">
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
                <button id="csRun" type="button" class="btn btn-primary">Hitung</button>
            </div>
        </div>
        <div class="table-responsive mt-3">
            <table class="rf-table">
                <thead><tr><th>CS / Customer</th><th class="num">Jumlah baris</th><th class="num">Jumlah nominal</th></tr></thead>
                <tbody id="csRows"><tr><td colspan="3" class="text-center text-secondary py-3">Klik Hitung untuk memuat rekap.</td></tr></tbody>
            </table>
        </div>
        <p class="rf-note">Hanya nilai yang diproyeksikan (row sukses, di bawah batas proyeksi) yang ikut dihitung. Kolom nominal kosong = hitung baris saja.</p>
    </section>
</main>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/recap.js') }}?v={{ asset_version('assets/js/recap.js') }}" defer></script>
@endsection
