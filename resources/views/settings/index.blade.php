@extends('layouts.app')
@section('title', 'Pengaturan')
@section('section', 'settings')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="gear" /></span>
    <div>
        <h1 class="page-title">Pengaturan</h1>
        <p class="page-sub">Toko &amp; akun marketplace, konfigurasi pajak.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-12">
        <div class="panel h-100">
            <div class="panel-head"><span class="panel-ico"><x-icon name="home" /></span><div><h2 class="panel-title">Toko &amp; Akun Marketplace</h2><p class="panel-sub">Dari seeder/config marketplace.shop (idempoten)</p></div></div>
            <div class="panel-body pt-2">
                <div class="table-wrap table-scroll-mobile">
                    <table class="table-mkt">
                        <thead><tr><th>Toko</th><th>Kode</th><th>Marketplace</th><th>Akun</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($shops as $shop)
                                @foreach ($shop->accounts as $acc)
                                    <tr>
                                        <td class="fw-semibold">{{ $shop->name }}</td>
                                        <td class="mono small">{{ $shop->code }}</td>
                                        <td>{{ ucfirst($acc->marketplace) }}</td>
                                        <td>{{ $acc->label }}</td>
                                        <td><span class="badge-mkt {{ $acc->is_active ? 'ok' : 'neutral' }}">{{ $acc->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                                    </tr>
                                @endforeach
                            @endforeach
                            {{-- Baris empty-state statis: tanpa ini, tabel 0 baris
                                 diinit DataTables dan menampilkan teks Inggris
                                 bawaan "No data available in table". --}}
                            @if ($shops->every(fn ($s) => $s->accounts->isEmpty()))
                                <tr class="empty-row"><td colspan="5">Belum ada toko/akun marketplace.</td></tr>
                            @endif
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-12" id="pajak">
        <div class="panel">
            <div class="panel-head"><span class="panel-ico"><x-icon name="receipt" /></span><div><h2 class="panel-title">Konfigurasi Pajak</h2><p class="panel-sub">Jenis pajak, tarif (opsional), dan komponen dasar pengenaan. Tarif diisi setelah aturan akuntansi perusahaan ditetapkan.</p></div></div>
            <div class="panel-body pt-2">
                <div class="table-wrap table-scroll-mobile mb-3">
                    <table class="table-mkt">
                        <thead><tr><th>Nama</th><th>Jenis</th><th class="num">Tarif</th><th>Dasar</th><th>Berlaku</th><th>Status</th><th></th></tr></thead>
                        <tbody>
                            @forelse ($taxConfigs as $c)
                                <tr>
                                    <td class="fw-semibold">{{ $c->name }}</td><td>{{ $c->tax_type }}</td>
                                    <td class="num">{{ $c->rate !== null ? format_desimal($c->rate, 2).'%' : '—' }}</td>
                                    <td>{{ $c->base_component }}</td>
                                    <td>{{ $c->effective_from?->format('d M Y') ?? '-' }} – {{ $c->effective_to?->format('d M Y') ?? '-' }}</td>
                                    <td><span class="badge-mkt {{ $c->is_active ? 'ok' : 'neutral' }}">{{ $c->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                                    <td>
                                        @if ($c->is_active && auth()->user()->canManage())
                                            <form method="post" action="{{ route('settings.tax.deactivate', $c) }}">@csrf<button class="btn btn-mkt-outline btn-sm" type="submit">Nonaktifkan</button></form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr class="empty-row"><td colspan="7">Belum ada konfigurasi pajak.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                @if (auth()->user()->canManage())
                    <form method="post" action="{{ route('settings.tax.store') }}" class="row g-2 align-items-end">
                        @csrf
                        <div class="col-md-3"><label class="form-label" for="t-name">Nama</label><input class="form-control form-control-sm" id="t-name" name="name" required maxlength="150" placeholder="mis. PPN Keluaran"></div>
                        <div class="col-md-2"><label class="form-label" for="t-type">Jenis (kode)</label><input class="form-control form-control-sm" id="t-type" name="tax_type" required maxlength="50" placeholder="ppn"></div>
                        <div class="col-md-2"><label class="form-label" for="t-rate">Tarif % (opsional)</label><input class="form-control form-control-sm" id="t-rate" name="rate" type="number" step="0.0001" min="0" max="100" placeholder="belum ditentukan"></div>
                        <div class="col-md-2">
                            <label class="form-label" for="t-base">Dasar pengenaan</label>
                            <select class="form-select form-select-sm" id="t-base" name="base_component" required>
                                <option value="net_amount">Nilai bersih transaksi</option>
                                <option value="sales_amount">Nilai penjualan</option>
                                <option value="compensation_amount">Kompensasi</option>
                            </select>
                        </div>
                        <div class="col-md-1"><label class="form-label" for="t-from">Mulai</label><input class="form-control form-control-sm" id="t-from" name="effective_from" type="date"></div>
                        <div class="col-md-1"><label class="form-label" for="t-to">Sampai</label><input class="form-control form-control-sm" id="t-to" name="effective_to" type="date"></div>
                        <div class="col-md-1 d-grid"><button class="btn btn-mkt-primary btn-sm" type="submit">Tambah</button></div>
                    </form>
                @endif
            </div>
        </div>
    </div>

</div>
@endsection
