@extends('layouts.app')
@section('title', 'Pengaturan')
@section('section', 'settings')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="gear" /></span>
    <div>
        <h1 class="page-title">Pengaturan</h1>
        <p class="page-sub">Toko &amp; akun marketplace, pengguna (role), konfigurasi pajak, integrasi, dan parameter import.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-6">
        <div class="panel h-100">
            <div class="panel-head"><span class="panel-ico"><x-icon name="home" /></span><div><h2 class="panel-title">Toko &amp; Akun Marketplace</h2><p class="panel-sub">Dari seeder/config marketplace.shop (idempoten)</p></div></div>
            <div class="panel-body pt-2">
                <div class="table-wrap">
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
                        </tbody>
                    </table>
                </div>
                <div class="alert-mkt info small-mkt mt-3 mb-0">Menambah toko/akun Shopee baru: tambahkan di <code>config/marketplace.php</code> (bagian <code>shops</code>/<code>accounts</code>) lalu jalankan <code>php artisan db:seed --class=ShopMarketplaceSeeder</code>. Seluruh arsitektur sudah multi-toko.</div>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="panel h-100">
            <div class="panel-head"><span class="panel-ico"><x-icon name="database" /></span><div><h2 class="panel-title">Sistem &amp; Integrasi</h2></div></div>
            <div class="panel-body">
                <dl class="kv">
                    <dt>Antrean (queue)</dt><dd>{{ $queue }} @if ($queue === 'sync')<span class="badge-mkt warn">sync — sebaiknya database + worker</span>@endif</dd>
                    <dt>Ukuran chunk</dt><dd>{{ format_angka($chunkSize) }} baris @if ($chunkSize !== $chunkSizeDefault)<span class="small-mkt text-muted-mkt">(default config: {{ format_angka($chunkSizeDefault) }})</span>@endif</dd>
                    <dt>Worker default</dt><dd>{{ $workers }} @if ($workers !== $workersDefault)<span class="small-mkt text-muted-mkt">(default config: {{ $workersDefault }})</span>@endif</dd>
                    <dt>Adapter produk website</dt><dd class="small" style="word-break:break-all">{{ $integration['adapter'] }}</dd>
                    <dt>Integrasi produk</dt><dd><span class="badge-mkt {{ $integration['available'] ? 'ok' : 'neutral' }}">{{ $integration['available'] ? 'Aktif' : 'Belum aktif' }}</span></dd>
                    <dt>Database</dt><dd>{{ config('database.default') }} · {{ config('database.connections.'.config('database.default').'.database') }}</dd>
                </dl>
                <div class="alert-mkt info small-mkt mt-3 mb-0">{{ $integration['message'] }}</div>

                @if (auth()->user()->canManage())
                    <hr class="my-3">
                    <h3 class="panel-title mb-1" style="font-size:1rem">Parameter Import</h3>
                    <p class="panel-sub mb-2">Disimpan di tabel <code>settings</code>; dipakai job import berikutnya dan perintah <code>php artisan import:work</code>.</p>
                    <form method="post" action="{{ route('settings.app.update') }}" class="row g-2 align-items-end">
                        @csrf @method('PUT')
                        <input type="hidden" name="group" value="import">
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="s-chunk">Ukuran chunk (baris)</label>
                            <input class="form-control form-control-sm" id="s-chunk" name="import_chunk_size" type="number" min="50" max="5000" step="50" value="{{ $chunkSize }}">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label" for="s-workers">Worker default</label>
                            <input class="form-control form-control-sm" id="s-workers" name="import_workers" type="number" min="1" max="16" value="{{ $workers }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="s-note">Catatan operasional (opsional)</label>
                            <div class="d-flex gap-2">
                                <input class="form-control form-control-sm" id="s-note" name="import_note" maxlength="300" value="{{ $importNote }}" placeholder="mis. jadwal upload bulanan tiap tanggal 3">
                                <button class="btn btn-mkt-primary btn-sm text-nowrap" type="submit">Simpan</button>
                            </div>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    </div>

    <div class="col-12" id="pajak">
        <div class="panel">
            <div class="panel-head"><span class="panel-ico"><x-icon name="receipt" /></span><div><h2 class="panel-title">Konfigurasi Pajak</h2><p class="panel-sub">Jenis pajak, tarif (opsional), dan komponen dasar pengenaan. Tarif diisi setelah aturan akuntansi perusahaan ditetapkan.</p></div></div>
            <div class="panel-body pt-2">
                <div class="table-wrap mb-3">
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

    @if ($canManageUsers)
        <div class="col-12">
            <div class="panel">
                <div class="panel-head"><span class="panel-ico"><x-icon name="users" /></span><div><h2 class="panel-title">Pengguna &amp; Role</h2><p class="panel-sub">Super Admin · Admin Operasional · Staff — data pengguna siap dipakai SSO; kata sandi disimpan sebagai hash bcrypt</p></div></div>
                <div class="panel-body pt-2">
                    <div class="alert-mkt info small-mkt mb-3">Login lokal sedang dinonaktifkan sementara (menunggu SSO). Semua halaman memakai pengguna lokal <strong>Miftahul Anam</strong> (Super Admin). Data pengguna &amp; role di bawah tetap disimpan untuk pemetaan role saat SSO aktif.</div>
                    <div class="table-wrap mb-3">
                        <table class="table-mkt">
                            <thead><tr><th>Nama</th><th>Email</th><th>Role</th><th>Status</th><th>Login Terakhir</th><th>Ubah</th></tr></thead>
                            <tbody>
                                @foreach ($users as $u)
                                    <tr>
                                        <td class="fw-semibold">{{ $u->name }}</td>
                                        <td>{{ $u->email }}</td>
                                        <td><span class="badge-mkt {{ $u->isSuperAdmin() ? 'purple' : ($u->canManage() ? 'info' : 'neutral') }}">{{ $u->roleLabel() }}</span></td>
                                        <td><span class="badge-mkt {{ $u->is_active ? 'ok' : 'bad' }}">{{ $u->is_active ? 'Aktif' : 'Nonaktif' }}</span></td>
                                        <td>{{ $u->last_login_at?->format('d M Y H:i') ?? '-' }}</td>
                                        <td>
                                            <form method="post" action="{{ route('settings.users.update', $u) }}" class="d-flex gap-1 align-items-center">
                                                @csrf @method('PUT')
                                                <select class="form-select form-select-sm" name="role" style="width:auto">
                                                    @foreach (\App\Models\User::ROLES as $rk => $rl)
                                                        <option value="{{ $rk }}" @selected($u->role === $rk)>{{ $rl }}</option>
                                                    @endforeach
                                                </select>
                                                <input type="hidden" name="is_active" value="{{ $u->is_active ? 0 : 1 }}">
                                                <button class="btn btn-mkt-outline btn-sm" type="submit" title="Simpan role / ubah status aktif">{{ $u->is_active ? 'Nonaktifkan' : 'Aktifkan' }}</button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <form method="post" action="{{ route('settings.users.store') }}" class="row g-2 align-items-end">
                        @csrf
                        <div class="col-md-3"><label class="form-label" for="u-name">Nama</label><input class="form-control form-control-sm" id="u-name" name="name" required maxlength="150"></div>
                        <div class="col-md-3"><label class="form-label" for="u-email">Email</label><input class="form-control form-control-sm" id="u-email" name="email" type="email" required maxlength="191"></div>
                        <div class="col-md-2"><label class="form-label" for="u-pass">Kata sandi (min. 8)</label><input class="form-control form-control-sm" id="u-pass" name="password" type="password" required minlength="8"></div>
                        <div class="col-md-2">
                            <label class="form-label" for="u-role">Role</label>
                            <select class="form-select form-select-sm" id="u-role" name="role" required>
                                @foreach (\App\Models\User::ROLES as $rk => $rl)<option value="{{ $rk }}" @selected($rk === 'staff')>{{ $rl }}</option>@endforeach
                            </select>
                        </div>
                        <div class="col-md-2 d-grid"><button class="btn btn-mkt-primary btn-sm" type="submit">Tambah Pengguna</button></div>
                    </form>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
