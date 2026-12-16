@extends('layouts.app')
@section('title', 'Error Import')
@section('section', 'imports')

@section('content')
<div class="breadcrumb-mkt"><a href="{{ route('imports.index') }}">Hasil Parsing</a> / <a href="{{ route('imports.show', $file) }}">{{ $file->original_name }}</a> / Error</div>
<div class="page-head">
    <span class="page-head-icon"><x-icon name="alert" /></span>
    <div>
        <h1 class="page-title">Daftar Error Baris</h1>
        <p class="page-sub">{{ $file->original_name }} · {{ $file->fileTypeLabel() }} · {{ $file->shop?->name }} · {{ $file->period?->label }}</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-mkt-outline btn-sm" href="{{ $exportUrl }}"><x-icon name="download" /> Unduh Error (CSV)</a>
        <a class="btn btn-mkt-soft btn-sm" href="{{ route('imports.show', $file) }}">Detail Import</a>
    </div>
</div>

<div class="panel">
    <div class="panel-body pt-3">
        <div class="table-wrap">
            <table class="table-mkt">
                <thead><tr><th class="num">Baris</th><th>Kolom</th><th>Tingkat</th><th>Kode</th><th>Pesan</th><th>Nilai</th></tr></thead>
                <tbody>
                    @forelse ($errorRows as $e)
                        <tr>
                            <td class="num">{{ $e->row_number }}</td>
                            <td>{{ $e->column_name ?? '-' }}</td>
                            <td><span class="badge-mkt {{ $e->severity === 'error' ? 'bad' : 'warn' }}">{{ $e->severity }}</span></td>
                            <td><span class="badge-mkt neutral">{{ $e->error_code }}</span></td>
                            <td>{{ $e->message }}</td>
                            <td class="mono small">{{ \Illuminate\Support\Str::limit((string) $e->raw_value, 60) }}</td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="6">Tidak ada error.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('partials.pagination', ['paginator' => $errorRows])
    </div>
</div>
@endsection
