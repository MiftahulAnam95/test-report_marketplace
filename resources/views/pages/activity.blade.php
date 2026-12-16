@extends('layouts.app')

@section('title', 'Log Aktivitas')
@section('section', 'activity')

@section('content')
<main class="app-content"
      id="activityPage"
      data-action-endpoint="{{ url('/') }}">
    <div class="app-header">
        <div>
            <h1>Log Aktivitas</h1>
            <p>Log upload dan parsing per row · {{ $logTailLines }} baris terakhir (download untuk log lengkap) dan jejak audit database.</p>
        </div>
        <div class="d-flex gap-2">
            <button id="refresh" class="btn btn-outline-secondary btn-sm">Refresh</button>
            <a class="btn btn-outline-primary btn-sm" href="{{ url('/api/download') }}">Download .txt</a>
        </div>
    </div>

    <section class="panel p-3 p-md-4 mb-4">
        <h2 class="h6 fw-bold mb-3">Log TXT (upload_log.txt)</h2>
        <pre id="log" class="log mb-2" tabindex="0">Memuat log...</pre>
        <div id="logStatus" class="small text-secondary" role="status"></div>
    </section>

    <section class="panel p-3 p-md-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h2 class="h6 fw-bold mb-1">Jejak audit database</h2>
                <p class="small text-secondary mb-0">Kejadian terbaru dari tabel <code>upload_events</code> (parsing, penolakan, periode dobel).</p>
            </div>
            <button id="reloadEvents" class="btn btn-sm btn-outline-secondary">Refresh</button>
        </div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Waktu</th><th>Level</th><th>Event</th><th>Upload</th><th>Pesan</th></tr></thead>
                <tbody id="eventRows"><tr><td colspan="5" class="text-center text-secondary py-4">Memuat jejak audit…</td></tr></tbody>
            </table>
        </div>
    </section>
</main>
@endsection

@section('scripts')
<script src="{{ asset('assets/js/recap.js') }}?v={{ asset_version('assets/js/recap.js') }}" defer></script>
@endsection
