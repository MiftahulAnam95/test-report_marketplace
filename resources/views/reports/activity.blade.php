@extends('layouts.app')
@section('title', 'Log Aktivitas')
@section('section', 'activity')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="clock" /></span>
    <div>
        <h1 class="page-title">Log Aktivitas</h1>
        <p class="page-sub">Jejak audit: upload, upload ulang, import berhasil/gagal, mapping produk, perubahan data, export laporan, dan aktivitas login/SSO bila aktif.</p>
    </div>
</div>

<form class="filter-bar" method="get" action="{{ route('activity.index') }}">
    <div class="f-item" style="min-width:220px">
        <label for="f-action">Aksi</label>
        <select class="form-select form-select-sm" id="f-action" name="action">
            <option value="">Semua Aksi</option>
            @foreach ($actions as $a)
                <option value="{{ $a }}" @selected($action === $a)>{{ $a }}</option>
            @endforeach
        </select>
    </div>
    <div class="d-flex gap-2">
        <button class="btn btn-mkt-primary btn-sm" type="submit">Terapkan</button>
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('activity.index') }}">Reset</a>
    </div>
</form>

<div class="panel">
    <div class="panel-body pt-3">
        <div class="table-wrap">
            <table class="table-mkt">
                <thead><tr><th>Waktu</th><th>Pengguna</th><th>Aksi</th><th>Keterangan</th><th>IP</th></tr></thead>
                <tbody>
                    @forelse ($logs as $log)
                        <tr>
                            <td class="text-nowrap">{{ $log->created_at?->format('d M Y H:i:s') }}</td>
                            <td>{{ $log->user_name ?? '-' }}</td>
                            <td><span class="badge-mkt {{ str_contains($log->action, 'fail') ? 'bad' : (str_contains($log->action, 'login') ? 'info' : (str_contains($log->action, 'export') ? 'purple' : (str_starts_with($log->action, 'import') ? 'ok' : 'neutral'))) }}">{{ $log->action }}</span></td>
                            <td>{{ $log->description }}</td>
                            <td class="mono small">{{ $log->ip_address ?? '-' }}</td>
                        </tr>
                    @empty
                        <tr class="empty-row"><td colspan="5">Belum ada log aktivitas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @include('partials.pagination', ['paginator' => $logs])
    </div>
</div>
@endsection
