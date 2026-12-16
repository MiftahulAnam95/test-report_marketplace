@extends('layouts.app')

@php
    $mpLabel = $marketplace['label'] ?? 'Semua Marketplace';
    $mpKey = $marketplaceKey ?? '';
    $marketplaces = $marketplaces ?? [];
    $fmt = static fn (int|float|null $n): string => number_format((float) ($n ?? 0), 0, ',', '.');
    $pct = static fn (?float $v): string => $v === null ? '–' : number_format($v, 1, ',', '.').'%';
    $statusMeta = [
        'SUCCESS' => ['label' => 'Berhasil', 'cls' => 'ok'],
        'PARTIAL' => ['label' => 'Sebagian', 'cls' => 'warn'],
        'FAILED' => ['label' => 'Gagal', 'cls' => 'bad'],
        'EMPTY' => ['label' => 'Kosong', 'cls' => 'neutral'],
        'SKIPPED' => ['label' => 'Dilewati', 'cls' => 'neutral'],
        'STORED' => ['label' => 'Tersimpan', 'cls' => 'neutral'],
        'RUNNING' => ['label' => 'Berjalan', 'cls' => 'neutral'],
    ];
    $uploadUrl = url('/').'?'.http_build_query(array_filter(['period' => $period, 'marketplace' => $mpKey], static fn ($v) => $v !== '')).'#uploadPanel';
    $scopeQuery = static fn (?string $mp): array => array_filter(['period' => $period, 'marketplace' => $mp ?? ''], static fn ($v) => $v !== '');
@endphp

@section('title', 'Rekap per File — '.$mpLabel)
@section('section', 'recap-file')
@section('marketplace', $mpKey)

@section('sidebar_promo')
<div class="app-promo">
    <div class="app-promo-art" aria-hidden="true">
        <svg viewBox="0 0 96 96" fill="none">
            <ellipse cx="48" cy="84" rx="30" ry="5" fill="#cfe1fb" opacity=".8"/>
            <rect x="26" y="16" width="40" height="52" rx="6" fill="#ffffff" stroke="#9dc2f7" stroke-width="2"/>
            <path d="M34 12h32a6 6 0 0 1 6 6v34" stroke="#c3dafb" stroke-width="2" stroke-linecap="round" opacity=".7"/>
            <rect x="34" y="28" width="12" height="4" rx="2" fill="#cfdbea"/>
            <rect x="34" y="38" width="24" height="4" rx="2" fill="#dbe5f1"/>
            <rect x="34" y="48" width="20" height="4" rx="2" fill="#dbe5f1"/>
            <rect x="34" y="58" width="14" height="4" rx="2" fill="#e4ecf5"/>
            <circle cx="62" cy="62" r="15" fill="#0d6efd"/>
            <path d="M62 69V55m0 0-6 6m6-6 6 6" stroke="#fff" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M18 30l4 3-4 3M78 44l-4 3 4 3" stroke="#9dc2f7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </div>
    <h3>Upload File Periodik (Bulanan)</h3>
    <p>Upload file transaksi setiap bulan untuk diproses (Order All, Gagal, dll) dengan format tabel yang sama.</p>
    <a class="btn btn-sm btn-outline-primary" href="{{ url('/').'?'.http_build_query(array_filter(['period' => $period, 'marketplace' => $mpKey], static fn ($v) => $v !== '')).'#uploadPanel' }}">Lihat Panduan Upload →</a>
</div>
@endsection

@section('topbar')
<header class="app-topbar">
    <form class="topbar-search" role="search" action="{{ url('/rekap-file') }}" method="get">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        @if($mpKey !== '')<input type="hidden" name="marketplace" value="{{ $mpKey }}">@endif
        <input type="hidden" name="period" value="{{ $period }}">
        <input type="search" id="fileSearch" value="{{ is_string(request('q')) ? request('q') : '' }}" placeholder="Cari file rekap (nama file, pengunggah)…" aria-label="Cari file rekap">
    </form>
    <div class="topbar-right">
        <span class="topbar-chip" title="Periode rekap yang sedang ditampilkan">
            <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3.5" y="5" width="17" height="15" rx="2.5"/><path d="M3.5 9.5h17M8 3.5V6M16 3.5V6"/></svg>
            <span>{{ $periodRange }}</span>
        </span>
        <a class="topbar-icon" href="{{ url('/log-aktivitas') }}" title="Log aktivitas" aria-label="Log aktivitas">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 9a6 6 0 1 1 12 0c0 5 2 6 2 6H4s2-1 2-6z"/><path d="M10 19a2 2 0 0 0 4 0"/></svg>
            <span class="dot" aria-hidden="true"></span>
        </a>
        <span class="topbar-user">
            <span class="avatar" aria-hidden="true"><svg viewBox="0 0 24 24"><circle cx="12" cy="8.2" r="4"/><path d="M4.5 20.5c.9-4 4-6 7.5-6s6.6 2 7.5 6z"/></svg></span>
            <span class="name">Operator</span>
            <svg class="caret" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
        </span>
    </div>
</header>
@endsection

@section('content')
<main class="app-content"
      id="recapFilePage"
      data-marketplace="{{ $mpKey }}"
      data-period="{{ $period }}"
      data-action-endpoint="{{ url('/') }}"
      data-uploads-endpoint="{{ url('/api/uploads') }}">

    <div class="rf-title">
        <span class="rf-title-ico" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/><path d="M9 13h6M9 17h6"/></svg>
        </span>
        <div>
            <h1>Rekap per File (Periodik Bulanan)</h1>
            <p>Rekapitulasi transaksi berdasarkan file upload pada setiap periode bulan.</p>
        </div>
        <nav class="rf-tabs" aria-label="Filter marketplace">
            <a class="rf-tab {{ $mpKey === '' ? 'is-active' : '' }}" href="{{ url('/rekap-file?'.http_build_query($scopeQuery(null))) }}">Semua</a>
            @foreach($marketplaces as $key => $meta)
                <a class="rf-tab {{ $mpKey === $key ? 'is-active' : '' }}" href="{{ url('/rekap-file/'.$key.'?'.http_build_query(['period' => $period])) }}">{{ $meta['label'] }}</a>
            @endforeach
        </nav>
    </div>

    @if($databaseError)
        <div class="alert alert-warning" role="alert">{{ $databaseError }}</div>
    @endif

    {{-- Kartu statistik periode terpilih --}}
    <section class="rf-stats" aria-label="Ringkasan periode {{ $periodLabel }}">
        <div class="rf-stat total">
            <span class="rf-stat-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m12 3 9 5-9 5-9-5 9-5z"/><path d="m3 13 9 5 9-5"/></svg></span>
            <div>
                <small>Total Transaksi</small>
                <div class="rf-stat-val"><strong>{{ $fmt($stats['total']) }}</strong></div>
                <div class="rf-stat-cap">baris terbaca · {{ $periodLabel }}</div>
            </div>
        </div>
        <div class="rf-stat success">
            <span class="rf-stat-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg></span>
            <div>
                <small>Success</small>
                <div class="rf-stat-val"><strong>{{ $fmt($stats['success']) }}</strong><span class="rf-stat-sub">{{ $pct($stats['successPct']) }}</span></div>
                <div class="rf-stat-cap">baris sukses</div>
            </div>
        </div>
        <div class="rf-stat failed">
            <span class="rf-stat-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 4 3 20h18L12 4z"/><path d="M12 10v4.5"/><circle cx="12" cy="17.2" r=".6" fill="currentColor" stroke="none"/></svg></span>
            <div>
                <small>Gagal</small>
                <div class="rf-stat-val"><strong>{{ $fmt($stats['failed']) }}</strong><span class="rf-stat-sub">{{ $pct($stats['failedPct']) }}</span></div>
                <div class="rf-stat-cap">baris gagal validasi</div>
            </div>
        </div>
        <div class="rf-stat files">
            <span class="rf-stat-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg></span>
            <div>
                <small>Total File</small>
                <div class="rf-stat-val"><strong>{{ $fmt($stats['files']) }}</strong></div>
                <div class="rf-stat-cap">file {{ $mpLabel === 'Semua Marketplace' ? 'semua marketplace' : $mpLabel }} · {{ $periodLabel }}</div>
            </div>
        </div>
    </section>

    {{-- Daftar Periode Upload --}}
    <section class="rf-panel" id="periodPanel" aria-label="Daftar periode upload">
        <div class="rf-panel-head">
            <span class="rf-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="15" rx="2.5"/><path d="M3.5 9.5h17M8 3.5V6M16 3.5V6"/></svg></span>
            <h2>Daftar Periode Upload</h2>
            <div class="rf-head-actions">
                <a class="rf-btn-add" href="{{ $uploadUrl }}">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    Upload File Periode Baru
                </a>
            </div>
        </div>
        <div class="rf-months">
            @if($prevYear)
                <a class="rf-months-nav" href="{{ url('/rekap-file'.($mpKey !== '' ? '/'.$mpKey : '').'?'.http_build_query(array_filter(['year' => $prevYear, 'marketplace' => $mpKey], static fn ($v) => $v !== ''))) }}" aria-label="Tahun {{ $prevYear }}" title="Tahun {{ $prevYear }}">
                    <svg viewBox="0 0 24 24"><path d="m14.5 5-7 7 7 7"/></svg>
                </a>
            @else
                <span class="rf-months-nav is-disabled" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m14.5 5-7 7 7 7"/></svg></span>
            @endif

            <div class="rf-months-track" id="monthTrack">
                @foreach($months as $m)
                    @php
                        $active = $m['month'] === (int) substr($period, 5, 2);
                        $href = url('/rekap-file'.($mpKey !== '' ? '/'.$mpKey : '').'?'.http_build_query(array_filter(['period' => $m['period'], 'marketplace' => $mpKey], static fn ($v) => $v !== '')));
                    @endphp
                    <a class="rf-month {{ $m['files'] > 0 ? 'is-filled' : 'is-empty' }} {{ $active ? 'is-active' : '' }}" href="{{ $href }}" aria-current="{{ $active ? 'true' : 'false' }}" data-period="{{ $m['period'] }}">
                        <span class="rf-month-name">{{ $m['label'] }}</span>
                        @if($m['files'] > 0)
                            <span class="rf-month-main">
                                <span class="rf-month-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m5 12.5 4.5 4.5L19 7.5"/></svg></span>
                                <span class="rf-month-num">{{ $fmt($m['total']) }}</span>
                            </span>
                            <span class="rf-month-sub">({{ $fmt($m['files']) }} file)</span>
                            @if($m['total'] > 0)
                                <span class="rf-month-pct"><span>✓ <b class="ok">{{ number_format($m['success'] / $m['total'] * 100, 1, ',', '.') }}%</b></span><span>✕ <b class="bad">{{ number_format($m['failed'] / $m['total'] * 100, 1, ',', '.') }}%</b></span></span>
                            @endif
                        @else
                            <span class="rf-month-main">
                                <span class="rf-month-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M12 7v5l3 2"/></svg></span>
                                <span class="rf-month-empty-text">Belum Upload</span>
                            </span>
                            <span class="rf-month-sub">(0 file)</span>
                        @endif
                    </a>
                @endforeach
            </div>

            @if($nextYear)
                <a class="rf-months-nav" href="{{ url('/rekap-file'.($mpKey !== '' ? '/'.$mpKey : '').'?'.http_build_query(array_filter(['year' => $nextYear, 'marketplace' => $mpKey], static fn ($v) => $v !== ''))) }}" aria-label="Tahun {{ $nextYear }}" title="Tahun {{ $nextYear }}">
                    <svg viewBox="0 0 24 24"><path d="m9.5 5 7 7-7 7"/></svg>
                </a>
            @else
                <span class="rf-months-nav is-disabled" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m9.5 5 7 7-7 7"/></svg></span>
            @endif
        </div>
    </section>

    {{-- Rekap File Periode terpilih --}}
    <section class="rf-panel" id="periodRecapPanel" aria-label="Rekap file periode {{ $periodLabel }}">
        <div class="rf-panel-head">
            <span class="rf-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><rect x="3.5" y="5" width="17" height="15" rx="2.5"/><path d="M3.5 9.5h17M8 3.5V6M16 3.5V6"/></svg></span>
            <div class="rf-head-text">
                <h2>Rekap File Periode: {{ $periodLabel }}</h2>
                <p class="rf-head-sub">
                    <span>Periode: {{ $periodRange }}</span>
                    <span class="sep"> | </span>
                    <span>Total {{ $fmt($stats['files']) }} file</span>
                    <span class="sep"> | </span>
                    <span>Total {{ $fmt($stats['total']) }} transaksi</span>
                    @if($mpKey !== '')
                        <span class="sep"> | </span><span>{{ $mpLabel }}</span>
                    @endif
                </p>
            </div>
            <div class="rf-head-actions">
                <a class="rf-btn-export {{ $stats['files'] === 0 ? 'is-muted' : '' }}" id="exportRecap" href="{{ url('/rekap-file/export').'?'.http_build_query(array_filter(['period' => $period, 'marketplace' => $mpKey], static fn ($v) => $v !== '')) }}" download>
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11m0 0-4.5-4.5M12 15l4.5-4.5M5 19.5h14"/></svg>
                    Unduh Rekap (Excel)
                </a>
            </div>
        </div>

        @if($files === [])
            <div class="rf-empty">
                <svg class="rf-empty-art" viewBox="0 0 112 112" fill="none" aria-hidden="true">
                    <ellipse cx="56" cy="98" rx="36" ry="6" fill="#dbe7f7"/>
                    <rect x="30" y="18" width="46" height="58" rx="7" fill="#ffffff" stroke="#9dc2f7" stroke-width="2"/>
                    <path d="M39 13h34a7 7 0 0 1 7 7v36" stroke="#c3dafb" stroke-width="2" stroke-linecap="round" opacity=".7"/>
                    <rect x="40" y="34" width="14" height="4" rx="2" fill="#cfdbea"/>
                    <rect x="40" y="45" width="27" height="4" rx="2" fill="#dbe5f1"/>
                    <rect x="40" y="56" width="22" height="4" rx="2" fill="#dbe5f1"/>
                    <rect x="40" y="67" width="16" height="4" rx="2" fill="#e4ecf5"/>
                    <circle cx="70" cy="72" r="17" fill="#0d6efd"/>
                    <path d="M70 80V64m0 0-6.5 6.5M70 64l6.5 6.5" stroke="#fff" stroke-width="3.2" stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M20 34l4.5 3.5L20 41M92 52l-4.5 3.5L92 59" stroke="#9dc2f7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    <circle cx="22" cy="60" r="2" fill="#c3dafb"/><circle cx="90" cy="30" r="2" fill="#c3dafb"/>
                </svg>
                <h3>Belum ada file yang diupload</h3>
                <p>Belum ditemukan file transaksi untuk periode {{ $periodLabel }}.</p>
                <div class="rf-add-actions">
                    <a class="rf-btn-add" href="{{ $uploadUrl }}">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V4m0 0 5 5m-5-5-5 5M4 19.5h16"/></svg>
                        Upload File Sekarang
                    </a>
                    <a class="rf-guide" href="{{ $uploadUrl }}" title="Langkah upload di halaman Dashboard">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 11v5"/><circle cx="12" cy="7.8" r=".6" fill="currentColor" stroke="none"/></svg>
                        Lihat Panduan Upload
                    </a>
                </div>
            </div>
        @else
            <div class="rf-file-list">
                @php $visibleFiles = $files; $query = is_string(request('q')) ? trim(request('q')) : ''; @endphp
                <div class="table-responsive">
                    <table class="rf-table" id="periodFiles">
                        <thead>
                        <tr>
                            <th>No</th>
                            <th>Waktu Upload</th>
                            <th>Nama File</th>
                            <th>Pengunggah</th>
                            @if($mpKey === '')<th>Marketplace</th>@endif
                            <th>Status</th>
                            <th class="num">Success</th>
                            <th class="num">Gagal</th>
                            <th class="num">Total</th>
                            <th></th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($visibleFiles as $index => $file)
                            @php
                                $sm = $statusMeta[$file['status']] ?? ['label' => $file['status'], 'cls' => 'neutral'];
                                $fileMp = $file['marketplace'] !== null ? ($marketplaces[$file['marketplace']]['label'] ?? $file['marketplace']) : '—';
                                $fileTotal = (int) $file['total'];
                                $filePct = $fileTotal > 0 ? number_format((int) $file['success'] / $fileTotal * 100, 1, ',', '.').'%' : '–';
                            @endphp
                            <tr data-file-name="{{ \Illuminate\Support\Str::lower($file['name']) }}" data-uploader="{{ \Illuminate\Support\Str::lower($file['uploader'] ?? '') }}" @if($query !== '' && ! str_contains(\Illuminate\Support\Str::lower($file['name'].' '.($file['uploader'] ?? '')), \Illuminate\Support\Str::lower($query))) hidden @endif>
                                <td>{{ $index + 1 }}</td>
                                <td class="small text-secondary">{{ $file['created_at'] !== '' ? \Carbon\Carbon::parse($file['created_at'])->format('d/m/Y H:i') : '—' }}</td>
                                <td><span class="fw-semibold">{{ $file['name'] }}</span></td>
                                <td class="small">{{ $file['uploader'] ?? '—' }}</td>
                                @if($mpKey === '')<td class="small">{{ $fileMp }}</td>@endif
                                <td><span class="rf-status {{ $sm['cls'] }}">{{ $sm['label'] }}</span></td>
                                <td class="num">{{ $fmt($file['success']) }} <span class="rf-note">({{ $filePct }})</span></td>
                                <td class="num">{{ $fmt($file['failed']) }}</td>
                                <td class="num fw-semibold">{{ $fmt($file['total']) }}</td>
                                <td>
                                    <div class="rf-file-actions">
                                        <button type="button" class="btn btn-sm btn-outline-primary js-open-result"
                                                data-id="{{ $file['id'] }}"
                                                data-attempt="{{ $file['attempt'] }}"
                                                data-name="{{ $file['name'] }}"
                                                data-status="{{ $file['status'] }}"
                                                data-total="{{ $file['total'] }}"
                                                data-success="{{ $file['success'] }}"
                                                data-failed="{{ $file['failed'] }}"
                                                data-marketplace="{{ $file['marketplace'] }}"
                                                @if(! $file['attempt'] || $fileTotal === 0) disabled @endif>Lihat hasil</button>
                                        <a class="btn btn-sm btn-outline-secondary" href="{{ url('/log-aktivitas') }}?upload={{ $file['id'] }}">Audit</a>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="rf-note" id="fileListNote" data-total="{{ count($visibleFiles) }}">Menampilkan {{ count($visibleFiles) }} file pada periode {{ $periodLabel }}. Klik <b>Lihat hasil</b> untuk membuka detail per row dari database.</p>
            </div>
        @endif
    </section>

    {{-- Detail hasil parsing file terpilih --}}
    <section class="rf-panel" id="resultPanel" @if($files === []) hidden @endif aria-label="Hasil parsing file terpilih">
        <div class="rf-panel-head">
            <span class="rf-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h10"/></svg></span>
            <div class="rf-head-text">
                <h2>Hasil Parsing: <span id="resultFileTitle">—</span></h2>
                <p class="rf-head-sub rf-result-panel-legend">Detail seluruh row file terpilih (tab Berhasil / Gagal).</p>
            </div>
            <div class="rf-head-actions">
                <div>
                    <label for="resultFile" class="visually-hidden">File</label>
                    <select id="resultFile" class="form-select form-select-sm"><option value="all">Semua file terpilih</option></select>
                </div>
            </div>
        </div>
        <div class="px-3 px-md-4">
            <div class="nav nav-tabs" role="tablist" aria-label="Status parsing">
                <button id="tabSuccess" class="nav-link active" role="tab" aria-selected="true" aria-controls="resultBody" type="button">Berhasil <span id="resultSuccess" class="badge text-bg-success">0</span></button>
                <button id="tabFailed" class="nav-link" role="tab" aria-selected="false" aria-controls="resultBody" type="button">Gagal <span id="resultFailed" class="badge text-bg-danger">0</span></button>
            </div>
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
                <span id="resultStatus" class="small text-secondary" role="status">Pilih file lalu klik "Lihat hasil".</span>
                <button id="reloadResults" type="button" class="btn btn-sm btn-outline-secondary">Refresh hasil</button>
            </div>
        </div>
        <div class="px-3 px-md-4 pb-3" id="resultBody" role="tabpanel" aria-labelledby="tabSuccess">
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
