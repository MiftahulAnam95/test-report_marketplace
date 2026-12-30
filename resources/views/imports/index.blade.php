@extends('layouts.app')
@section('title', 'Hasil Parsing')
@section('section', 'imports')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="database" /></span>
    <div>
        <h1 class="page-title">Hasil Parsing</h1>
        <p class="page-sub">Semua file yang pernah diupload beserta status pemrosesan, progress nyata, dan laporan error.</p>
    </div>
    <div class="page-head-actions">
        @if (auth()->user()->canManage())
            <a class="btn btn-mkt-primary btn-sm" href="{{ route('imports.create') }}"><x-icon name="plus" /> Upload File</a>
        @endif
    </div>
</div>

<form class="filter-bar" method="get" action="{{ route('imports.index') }}">
    <div class="f-item">
        <label for="f-shop">Toko</label>
        <select class="form-select form-select-sm" id="f-shop" name="shop">
            <option value="">Semua Toko</option>
            @foreach ($shops as $s)
                <option value="{{ $s->code }}" @selected($filter['shop'] === $s->code)>{{ $s->name }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-marketplace">Marketplace</label>
        <select class="form-select form-select-sm" id="f-marketplace" name="marketplace">
            <option value="">Semua Marketplace</option>
            @foreach ($marketplaces as $mp)
                <option value="{{ $mp['code'] }}" @selected(($filter['marketplace'] ?? '') === $mp['code'])>{{ $mp['label'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-type">Jenis File</label>
        <select class="form-select form-select-sm" id="f-type" name="type">
            <option value="">Semua Jenis</option>
            @foreach ($fileTypes as $k => $m)
                <option value="{{ $k }}" @selected($filter['type'] === $k)>{{ $m['short'] }}</option>
            @endforeach
        </select>
    </div>
    <div class="f-item">
        <label for="f-status">Status</label>
        <select class="form-select form-select-sm" id="f-status" name="status">
            <option value="">Semua Status</option>
            @foreach (['queued' => 'Menunggu', 'processing' => 'Diproses', 'completed' => 'Selesai', 'partial' => 'Sebagian gagal', 'failed' => 'Gagal'] as $k => $label)
                <option value="{{ $k }}" @selected($filter['status'] === $k)>{{ $label }}</option>
            @endforeach
        </select>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.index') }}">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-body pt-3">
        <div class="table-wrap table-scroll-mobile wide">
            <table class="table-mkt">
                <thead>
                    <tr>
                        <th>Waktu Upload</th><th>File</th><th>Jenis</th><th>Toko</th><th>Periode</th>
                        <th style="width:170px">Progress</th><th>Status</th><th class="num">Baris</th><th class="num">Gagal</th><th>Pengunggah</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($files as $f)
                        <tr data-import-row="{{ $f->id }}">
                            <td>{{ $f->created_at?->format('d M Y H:i') }}</td>
                            <td>
                                <a href="{{ route('imports.show', $f) }}" class="fw-semibold">{{ $f->original_name }}</a>
                                <div class="small-mkt text-muted-mkt mono">{{ $f->standard_name }}</div>
                            </td>
                            <td>{{ $f->fileTypeLabel() }}</td>
                            <td>{{ $f->shop?->name }}</td>
                            <td>{{ $f->period?->label }}</td>
                            <td>
                                @php $pct = $f->progressPercent(); @endphp
                                @if ($pct === null)
                                    <span class="small-mkt text-muted-mkt">Membaca file…</span>
                                @else
                                    <div class="progress-mkt {{ in_array($f->status, ['completed','partial','failed']) ? '' : 'is-indeterminate' }}"><span style="width:{{ $pct }}%"></span></div>
                                    <div class="small-mkt text-muted-mkt mt-1">{{ $pct }}% · {{ format_angka($f->processed_rows) }}/{{ format_angka($f->total_rows) }} baris</div>
                                @endif
                            </td>
                            <td>@include('imports.partials.status-badge', ['status' => $f->status]) @if ($f->is_current)<span class="badge-mkt ok">Aktif</span>@elseif ($f->storage_state === 'history')<span class="badge-mkt neutral">History</span>@elseif ($f->storage_state === 'staging')<span class="badge-mkt warn">Staging</span>@endif @if ($f->is_reupload)<span class="badge-mkt info">Ulang</span>@endif</td>
                            <td class="num">{{ format_angka($f->total_rows) }}</td>
                            <td class="num">{{ format_angka($f->failed_rows) }}</td>
                            <td>{{ $f->uploaded_by_name ?? '-' }}</td>
                            <td class="text-nowrap">
                                <a class="btn btn-mkt-soft btn-sm" href="{{ route('imports.show', $f) }}">Detail</a>
                                @if ($f->failed_rows > 0)
                                    <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.errors', $f) }}">Error</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="11">Belum ada file yang diupload. <a href="{{ route('imports.create') }}">Upload file pertama</a>.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
