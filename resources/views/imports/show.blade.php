@extends('layouts.app')
@section('title', 'Detail Import')
@section('section', 'imports')

@section('content')
<div class="breadcrumb-mkt"><a href="{{ route('imports.index') }}">Hasil Parsing</a> / {{ $file->original_name }}</div>
<a class="page-back" href="{{ route('recap.file', array_filter(['year' => $file->period?->year, 'month' => $file->period?->month, 'shop' => $file->shop?->code, 'marketplace' => $file->account?->marketplace])) }}">← Kembali ke Rekap Per File</a>

<div class="page-head">
    <span class="page-head-icon"><x-icon name="file" /></span>
    <div class="min-w-0">
        <h1 class="page-title" style="word-break:break-word">{{ $file->original_name }}</h1>
        <p class="page-sub">
            {{ $file->fileTypeLabel() }} · {{ $file->shop?->name }} · {{ $file->period?->label }}
            · <span class="mono">{{ $file->standard_name }}</span>
        </p>
    </div>
    <div class="page-head-actions">
        @if ($errorCount > 0)
            <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.errors', $file) }}"><x-icon name="alert" /> Lihat {{ format_angka($errorCount) }} Error</a>
            <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.errors.export', $file) }}"><x-icon name="download" /> Unduh Error (CSV)</a>
        @endif
        @if (auth()->user()->canManage())
            <form method="post" action="{{ route('imports.destroy', $file) }}" data-confirm="Hapus data file ini? Record import, staging, berkas file, dan data transaksi yang berasal dari file ini akan dihapus. Data yang juga berasal dari file lain tetap ada. File yang masih diproses akan berhenti.">
                @csrf @method('DELETE')
                <button class="btn btn-mkt-outline btn-sm text-danger" type="submit"><x-icon name="trash" /> Hapus Data</button>
            </form>
        @endif
    </div>
</div>

<div class="panel mb-4" id="importProgressPanel" data-import-id="{{ $file->id }}" data-progress-url="{{ route('imports.progress', $file) }}" data-finished="{{ in_array($file->status, ['completed','partial','failed']) ? '1' : '0' }}">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="refresh" /></span>
        <div>
            <h2 class="panel-title">Progress Pemrosesan</h2>
            <p class="panel-sub" id="progressStatusText">{{ $file->statusLabel() }}</p>
        </div>
        <div class="panel-actions">
            @include('imports.partials.status-badge', ['status' => $file->status])
            @if (! in_array($file->status, ['completed','partial','failed']))
                <span class="badge-mkt warn" id="liveBadge">Live · diperbarui otomatis</span>
            @endif
        </div>
    </div>
    <div class="panel-body">
        <div class="d-flex justify-content-between small-mkt mb-1">
            <span id="progressDetailText">
                @php $pct = $file->progressPercent(); @endphp
                @if ($pct === null)
                    {{ $file->status === 'queued' ? 'Menunggu antrean worker...' : 'Membaca dan memvalidasi file...' }}
                @else
                    {{ $pct }}% — {{ format_angka($file->processed_rows) }} dari {{ format_angka($file->total_rows) }} baris diproses
                @endif
            </span>
            <span id="progressPctText">{{ $pct !== null ? $pct.'%' : '' }}</span>
        </div>
        <div class="progress-mkt {{ $pct === null || in_array($file->status, ['completed','partial','failed']) ? '' : '' }} {{ $pct === null ? 'is-indeterminate' : '' }}" id="progressBarWrap">
            <span id="progressBar" style="width:{{ $pct ?? 35 }}%"></span>
        </div>

        <div class="stat-grid cols-6 mt-3 mb-0" style="grid-template-columns:repeat(6,minmax(0,1fr))">
            <div class="stat-card neutral" style="min-height:76px;padding:12px 14px">
                <div><div class="stat-label">Total Baris</div><div class="stat-value" id="statTotal" style="font-size:1.25rem">{{ format_angka($file->total_rows) }}</div></div>
            </div>
            <div class="stat-card neutral" style="min-height:76px;padding:12px 14px">
                <div><div class="stat-label">Diproses</div><div class="stat-value" id="statProcessed" style="font-size:1.25rem">{{ format_angka($file->processed_rows) }}</div></div>
            </div>
            <div class="stat-card ok" style="min-height:76px;padding:12px 14px">
                <div><div class="stat-label">Berhasil</div><div class="stat-value" id="statSuccess" style="font-size:1.25rem">{{ format_angka($file->success_rows) }}</div></div>
            </div>
            <div class="stat-card bad" style="min-height:76px;padding:12px 14px">
                <div><div class="stat-label">Gagal</div><div class="stat-value" id="statFailed" style="font-size:1.25rem">{{ format_angka($file->failed_rows) }}</div></div>
            </div>
            <div class="stat-card total" style="min-height:76px;padding:12px 14px">
                <div><div class="stat-label">Baru</div><div class="stat-value" id="statNew" style="font-size:1.25rem">{{ format_angka($file->new_rows) }}</div></div>
            </div>
            <div class="stat-card return" style="min-height:76px;padding:12px 14px">
                <div><div class="stat-label">Diperbarui</div><div class="stat-value" id="statUpdated" style="font-size:1.25rem">{{ format_angka($file->updated_rows) }}</div></div>
            </div>
        </div>
        <div class="small-mkt text-muted-mkt mt-2">
            Chunk: {{ $jobs->where('job_type', 'chunk')->where('status', 'completed')->count() }}/{{ $jobs->where('job_type', 'chunk')->count() }} selesai
            @if ($jobs->where('job_type', 'chunk')->where('status', 'failed')->count() > 0)
                · <span class="text-danger">{{ $jobs->where('job_type', 'chunk')->where('status', 'failed')->count() }} chunk gagal</span>
            @endif
            · Tidak berubah: <span id="statUnchanged">{{ format_angka($file->unchanged_rows) }}</span>
            @if ($parseJob?->error_message)
                · <span class="text-danger">Error baca: {{ $parseJob->error_message }}</span>
            @endif
        </div>
        @if ($file->error_summary)
            <div class="alert-mkt {{ in_array($file->status, ['failed']) ? 'bad' : 'warn' }} mt-3 mb-0 small-mkt">{{ $file->error_summary }}</div>
        @endif
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="file" /></span>
                <div><h2 class="panel-title">Informasi File</h2></div>
            </div>
            <div class="panel-body">
                <dl class="kv mb-0">
                    <dt>Jenis File</dt><dd>{{ $file->fileTypeLabel() }}</dd>
                    <dt>Toko</dt><dd>{{ $file->shop?->name }}</dd>
                    <dt>Akun Marketplace</dt><dd>{{ $file->account?->label }}</dd>
                    <dt>Periode Laporan</dt><dd>{{ $file->period?->label }} ({{ $file->period?->period_start?->format('d M Y') }} – {{ $file->period?->period_end?->format('d M Y') }})</dd>
                    <dt>Nama Asli</dt><dd style="word-break:break-word">{{ $file->original_name }}</dd>
                    <dt>Nama Standar</dt><dd class="mono">{{ $file->standard_name }}</dd>
                    <dt>Ukuran</dt><dd>{{ format_bytes((int) $file->size_bytes) }} ({{ $file->extension }})</dd>
                    <dt>Checksum SHA-256</dt><dd class="mono small" style="word-break:break-all">{{ $file->checksum_sha256 }}</dd>
                    <dt>Posisi Storage</dt><dd>{{ $file->storageLabel() }}@if ($file->is_current) (versi aktif periode ini)@endif</dd>
                    <dt>Upload Ulang?</dt><dd>{{ $file->is_reupload ? 'Ya' : 'Tidak' }}</dd>
                    <dt>Diunggah Oleh</dt><dd>{{ $file->uploaded_by_name ?? '-' }}</dd>
                    <dt>Waktu Upload</dt><dd>{{ $file->created_at?->format('d M Y H:i:s') }}</dd>
                    <dt>Mulai / Selesai</dt><dd>{{ $file->started_at?->format('H:i:s') ?? '-' }} / {{ $file->finished_at?->format('H:i:s') ?? '-' }}</dd>
                </dl>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="panel h-100">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="alert" /></span>
                <div>
                    <h2 class="panel-title">Kesalahan Baris</h2>
                    <p class="panel-sub">{{ format_angka($errorCount) }} error tercatat{{ $errorCount > 100 ? ' (menampilkan 100 pertama)' : '' }}</p>
                </div>
                <div class="panel-actions">
                    @if ($errorCount > 0)
                        <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.errors', $file) }}">Semua Error</a>
                        <a class="btn btn-mkt-soft btn-sm" href="{{ route('imports.errors.export', $file) }}">Unduh CSV</a>
                    @endif
                </div>
            </div>
            <div class="panel-body pt-2">
                @if ($errorCount === 0)
                    <div class="alert-mkt ok mb-0">Tidak ada kesalahan baris untuk file ini.</div>
                @else
                    @if ($errorByCode->isNotEmpty())
                        <div class="d-flex flex-wrap gap-2 mb-3">
                            @foreach ($errorByCode as $ec)
                                <span class="badge-mkt bad">{{ $ec->error_code }}: {{ format_angka($ec->c) }}</span>
                            @endforeach
                        </div>
                    @endif
                    <div class="table-wrap table-scroll-mobile">
                        <table class="table-mkt">
                            <thead><tr><th class="num">Baris</th><th>Kolom</th><th>Kode</th><th>Pesan</th><th>Nilai</th></tr></thead>
                            <tbody>
                                @foreach ($errorRows as $e)
                                    <tr>
                                        <td class="num">{{ $e->row_number }}</td>
                                        <td>{{ $e->column_name ?? '-' }}</td>
                                        <td><span class="badge-mkt bad">{{ $e->error_code }}</span></td>
                                        <td>{{ $e->message }}</td>
                                        <td class="mono small">{{ \Illuminate\Support\Str::limit((string) $e->raw_value, 40) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="panel mt-4">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="refresh" /></span>
        <div><h2 class="panel-title">Job Antrean</h2><p class="panel-sub">1 job parse + 1 job per chunk ({{ (int) config('marketplace.import.chunk_size', 500) }} baris)</p></div>
    </div>
    <div class="panel-body pt-2">
        <div class="table-wrap table-scroll-mobile wide">
            <table class="table-mkt">
                <thead><tr><th>Jenis</th><th class="num">Chunk</th><th class="num">Baris</th><th>Status</th><th class="num">Diproses</th><th class="num">Berhasil</th><th class="num">Gagal</th><th class="num">Baru</th><th class="num">Diperbarui</th><th>Mulai</th><th>Selesai</th><th>Error</th></tr></thead>
                <tbody>
                    @forelse ($jobs as $j)
                        <tr>
                            <td><span class="badge-mkt info">{{ $j->job_type }}</span></td>
                            <td class="num">{{ $j->job_type === 'chunk' ? $j->chunk_index + 1 : '-' }}</td>
                            <td class="num">{{ format_angka($j->total_rows) }}</td>
                            <td>
                                @php $jmap = ['pending' => 'neutral', 'running' => 'warn', 'completed' => 'ok', 'failed' => 'bad']; @endphp
                                <span class="badge-mkt {{ $jmap[$j->status] ?? 'neutral' }}">{{ $j->status }}</span>
                            </td>
                            <td class="num">{{ format_angka($j->processed_rows) }}</td>
                            <td class="num">{{ format_angka($j->success_rows) }}</td>
                            <td class="num">{{ format_angka($j->failed_rows) }}</td>
                            <td class="num">{{ format_angka($j->new_rows) }}</td>
                            <td class="num">{{ format_angka($j->updated_rows) }}</td>
                            <td>{{ $j->started_at?->format('H:i:s') ?? '-' }}</td>
                            <td>{{ $j->finished_at?->format('H:i:s') ?? '-' }}</td>
                            <td class="small">{{ \Illuminate\Support\Str::limit((string) $j->error_message, 60) }}</td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="12">Belum ada job.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/import-progress.js') }}?v={{ asset_version('assets/js/import-progress.js') }}"></script>
@endpush
