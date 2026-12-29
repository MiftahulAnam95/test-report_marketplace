@extends('layouts.app')
@section('title', 'Rekap Per File')
@section('section', 'recap-file')

@php
    $monthMap = [1=>'Jan','Feb','Mar','Apr','Mei','Jun','Jul','Agu','Sep','Okt','Nov','Des'];
    $routeParams = array_filter(['shop' => $shopCode, 'year' => $year], fn ($v) => $v !== null && $v !== '');
    $mp = $marketplace ?? null;
    $monthUrl = fn (int $m, int $y) => route('recap.file', array_filter(['shop' => $shopCode, 'marketplace' => $mp, 'year' => $y, 'month' => $m], fn ($v) => $v !== null && $v !== ''));
    // Dropdown "Pilih Tahun Periode": tahun sekarang, 3 tahun ke depan, 3 tahun ke belakang.
    $yearOpts = range(now()->year - 3, now()->year + 3);
    if (! in_array((int) $year, $yearOpts, true)) {
        $yearOpts[] = (int) $year;
        sort($yearOpts);
    }
@endphp

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="layers" /></span>
    <div>
        <h1 class="page-title">Rekap Per File (Periodik Bulanan)</h1>
        <p class="page-sub">Rekapitulasi transaksi berdasarkan file upload pada setiap periode bulan.</p>
    </div>
    <div class="page-head-actions">
        <form method="get" action="{{ route('recap.file') }}" class="d-flex gap-2 align-items-center">
            <input type="hidden" name="year" value="{{ $year }}">
            <input type="hidden" name="month" value="{{ $month }}">
            {{-- Dropdown "pilih toko" di pojok kanan atas dihapus — pilih toko lewat
                 link sidebar (Rekap Data Bertamed/Saimed atau induk "Rekap Data Per
                 File" untuk Semua Toko). Nilai toko tetap dikirim hidden agar saat
                 ganti marketplace konteks toko tidak ikut ter-reset. --}}
            <input type="hidden" name="shop" value="{{ $shopCode }}">
            <select class="form-select form-select-sm" name="marketplace" data-auto-submit aria-label="Filter marketplace" style="width:auto">
                <option value="">Semua Marketplace</option>
                @foreach ($marketplaces as $mpOpt)
                    <option value="{{ $mpOpt['code'] }}" @selected(($marketplace ?? '') === $mpOpt['code'])>{{ $mpOpt['label'] }}</option>
                @endforeach
            </select>
        </form>
    </div>
</div>

@if ($databaseError)
    <div class="alert-mkt warn mb-3" role="alert">{{ $databaseError }}</div>
@endif

{{-- Daftar Periode Upload --}}
<div class="panel mb-4">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="calendar" /></span>
        <div>
            <h2 class="panel-title">Daftar Periode Upload</h2>
            <p class="panel-sub">Periode laporan mengikuti tanggal pesanan dibuat (Waktu Pesanan Dibuat) · klik bulan untuk melihat rinciannya</p>
        </div>
    </div>
    <div class="panel-body">
        <form method="get" action="{{ route('recap.file') }}" class="d-flex align-items-center gap-2 flex-wrap mb-3" id="yearPeriodForm">
            <input type="hidden" name="month" value="{{ $month }}">
            <input type="hidden" name="shop" value="{{ $shopCode }}">
            <input type="hidden" name="marketplace" value="{{ $mp }}">
            <label class="small-mkt fw-800" for="yearPeriod">Pilih Tahun Periode</label>
            <select class="form-select form-select-sm" name="year" id="yearPeriod" data-auto-submit aria-label="Pilih tahun periode" style="width:auto">
                @foreach ($yearOpts as $y)
                    <option value="{{ $y }}" @selected((int) $year === $y)>{{ $y }}</option>
                @endforeach
            </select>
        </form>
        <p class="small-mkt text-muted-mkt mb-3">Angka besar = jumlah pesanan bulan itu · ✓ = pesanan selesai · ✕ = batal/gagal kirim · sisanya masih proses/belum final · (n file) = file terupload bulan itu</p>
        <div class="months-wrap">
            <button class="months-btn" type="button" id="monthsPrev" aria-label="Geser daftar bulan ke kiri" disabled>‹</button>
            <div class="months-track" id="monthsTrack">
                @foreach ($months as $m => $d)
                    @php $active = $m === $month; @endphp
                    <a class="month-card {{ $d['has_data'] ? '' : 'is-empty' }} {{ $active ? 'is-active' : '' }}"
                       href="{{ $monthUrl($m, $year) }}"
                       data-month="{{ $m }}" aria-current="{{ $active ? 'true' : 'false' }}">
                        <span class="month-name">{{ $monthMap[$m] }} {{ $year }}</span>
                        @if ($d['has_data'])
                            @if ($d['has_orders'])
                                <span class="month-line">
                                    <span class="month-dot ok"><x-icon name="check" /></span>
                                    <span class="month-num">{{ format_angka($d['orders']) }}</span><span style="font-size:11px;font-weight:600;color:#6b7a90">pesanan</span>
                                </span>
                                <span class="month-files">({{ $d['files'] }} file)</span>
                                <span class="month-grid-2">
                                    <span class="month-pct ok">✓ {{ format_persen($d['success_pct']) }}</span>
                                    <span class="month-pct bad">✕ {{ format_persen($d['orders'] > 0 ? ($d['cancelled'] + $d['failed_delivery']) / $d['orders'] * 100 : 0) }}</span>
                                </span>
                            @else
                                <span class="month-line">
                                    <span class="month-dot ok"><x-icon name="check" /></span>
                                    <span class="month-empty-text">{{ $d['files'] }} file</span>
                                </span>
                                <span class="month-files">belum ada transaksi</span>
                            @endif
                        @else
                            <span class="month-line">
                                <span class="month-dot empty"><x-icon name="clock" /></span>
                                <span class="month-empty-text">Belum Upload</span>
                            </span>
                            <span class="month-files">(0 file)</span>
                        @endif
                    </a>
                @endforeach
            </div>
            <button class="months-btn" type="button" id="monthsNext" aria-label="Geser daftar bulan ke kanan">›</button>
            <div class="months-nav">
                <a class="nav-btn" href="{{ $monthUrl($prevMonth['month'], $prevMonth['year']) }}">‹ {{ $monthMap[$prevMonth['month']] }} {{ $prevMonth['year'] }}</a>
                <a class="nav-btn" href="{{ $monthUrl($nextMonth['month'], $nextMonth['year']) }}">{{ $monthMap[$nextMonth['month']] }} {{ $nextMonth['year'] }} ›</a>
            </div>
        </div>
    </div>
</div>

{{-- Kartu statistik periode terpilih (data nyata dari database) --}}
@php
    $r = $monthRecap ?? ['orders' => 0, 'completed' => 0, 'cancelled' => 0, 'failed_delivery' => 0, 'processing' => 0, 'unknown' => 0, 'returns' => 0, 'refund' => 0, 'subtotal' => 0];
    $orders = $r['orders'];
    $pct = fn ($n) => $orders > 0 ? round($n / $orders * 100, 1) : 0.0;
@endphp
<div class="stat-grid" style="grid-template-columns:repeat(5,minmax(0,1fr))">
    <div class="stat-card total">
        <span class="stat-ico"><x-icon name="layers" /></span>
        <div class="min-w-0">
            <div class="stat-label">Total Transaksi</div>
            <div class="stat-value">{{ format_angka($orders) }}</div>
            <div class="stat-note">{{ $monthLabel }} · {{ $files->count() }} file</div>
        </div>
    </div>
    <div class="stat-card ok">
        <span class="stat-ico"><x-icon name="check" /></span>
        <div class="min-w-0">
            <div class="stat-label">Success</div>
            <div class="stat-value">{{ format_angka($r['completed']) }} <small>({{ format_persen($pct($r['completed'])) }})</small></div>
            <div class="stat-note">Pesanan selesai</div>
        </div>
    </div>
    <div class="stat-card cancel">
        <span class="stat-ico"><x-icon name="x" /></span>
        <div class="min-w-0">
            <div class="stat-label">Cancel</div>
            <div class="stat-value">{{ format_angka($r['cancelled']) }} <small>({{ format_persen($pct($r['cancelled'])) }})</small></div>
            <div class="stat-note">Pesanan dibatalkan</div>
        </div>
    </div>
    <div class="stat-card return">
        <span class="stat-ico"><x-icon name="undo" /></span>
        <div class="min-w-0">
            <div class="stat-label">Return</div>
            <div class="stat-value">{{ format_angka($r['returns']) }} <small>({{ format_persen($pct($r['returns'])) }})</small></div>
            <div class="stat-note">Refund {{ format_rupiah($r['refund']) }}</div>
        </div>
    </div>
    <div class="stat-card bad">
        <span class="stat-ico"><x-icon name="alert" /></span>
        <div class="min-w-0">
            <div class="stat-label">Failed</div>
            <div class="stat-value">{{ format_angka($r['failed_delivery']) }} <small>({{ format_persen($pct($r['failed_delivery'])) }})</small></div>
            <div class="stat-note">Gagal kirim</div>
        </div>
    </div>
</div>

{{-- Rekap File Periode terpilih --}}
<div class="panel">
    <div class="panel-head">
        <span class="panel-ico"><x-icon name="file" /></span>
        <div>
            <h2 class="panel-title">Rekap File Periode: {{ $monthLabel }}</h2>
            <p class="panel-sub">Periode: {{ $rangeLabel }} &nbsp;|&nbsp; Total {{ $files->count() }} file &nbsp;|&nbsp; Total {{ format_angka($orders) }} transaksi &nbsp;|&nbsp; Subtotal {{ format_rupiah($r['subtotal']) }}</p>
            <p class="panel-sub">TOTAL DATA = baris di dalam file · TOTAL PESANAN = pesanan unik yang disentuh file ini · TOTAL ITEM = jumlah produk/item dari pesanan-pesanan itu (1 pesanan bisa berisi beberapa item)</p>
        </div>
        <div class="panel-actions">
            @if ($files->isNotEmpty())
                <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.file.transactions', array_filter(['shop' => $shopCode, 'marketplace' => $mp, 'year' => $year, 'month' => $month])) }}"><x-icon name="eye" /> Details Rekap File</a>
            @else
                <button class="btn btn-mkt-outline btn-sm" type="button" disabled title="Belum ada file pada periode ini"><x-icon name="eye" /> Details Rekap File</button>
            @endif
            @if (auth()->user()->canManage() && $files->isNotEmpty())
                <a class="btn btn-mkt-primary btn-sm" href="{{ route('imports.create', array_filter(['period_start' => $periodStart, 'period_end' => $periodEnd, 'shop' => $shopCode])) }}"><x-icon name="upload" /> Upload File</a>
            @endif
            @if ($files->isNotEmpty())
                <a class="btn btn-mkt-outline btn-sm" href="{{ route('recap.file.export', array_filter(['shop' => $shopCode, 'marketplace' => $mp, 'year' => $year, 'month' => $month])) }}">
                    <x-icon name="download" /> Unduh Rekap (Excel)
                </a>
            @else
                <button class="btn btn-mkt-outline btn-sm" type="button" disabled title="Belum ada file pada periode ini"><x-icon name="download" /> Unduh Rekap (Excel)</button>
            @endif
        </div>
    </div>
    <div class="panel-body">
        @if ($files->isEmpty())
            <div class="empty-state">
                <img class="empty-art" alt="" src="data:image/svg+xml;utf8,{{ rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 152 118"><rect x="30" y="14" width="78" height="92" rx="10" fill="#EAF3FF" stroke="#9CC6FF" stroke-width="2"/><rect x="44" y="34" width="50" height="6" rx="3" fill="#BBD7FF"/><rect x="44" y="48" width="38" height="6" rx="3" fill="#BBD7FF"/><rect x="44" y="62" width="44" height="6" rx="3" fill="#BBD7FF"/><circle cx="104" cy="80" r="22" fill="#0D83FD"/><path d="M104 70v20M95 81l9-11 9 11" stroke="#fff" stroke-width="3.2" fill="none" stroke-linecap="round" stroke-linejoin="round"/></svg>') }}">
                <h2 class="empty-title">Belum ada file yang diupload</h2>
                <p class="empty-text">Belum ditemukan file transaksi untuk periode {{ $monthLabel }}. Upload file Order.all (dan file pendukung Cancel / Failed Delivery / Return bila ada) untuk mengisi rekap bulan ini.</p>
                <div class="empty-actions">
                    @if (auth()->user()->canManage())
                        <a class="btn btn-mkt-primary" href="{{ route('imports.create', array_filter(['period_start' => $periodStart, 'period_end' => $periodEnd, 'shop' => $shopCode])) }}"><x-icon name="upload" /> Upload File</a>
                    @else
                        <span class="badge-mkt neutral">Hubungi Admin Operasional untuk upload file</span>
                    @endif
                    <a class="btn btn-mkt-outline" href="{{ route('imports.create', array_filter(['period_start' => $periodStart, 'period_end' => $periodEnd, 'shop' => $shopCode])) }}#panduan">Lihat Panduan Upload</a>
                </div>
            </div>
        @else
            @php
                // Urut sesuai desain: Order All → Cancel → Return → Failed, lalu waktu upload.
                $typeRank = ['order_all' => 0, 'cancel' => 1, 'return' => 2, 'failed_delivery' => 3];
                $typeMeta = [
                    'order_all' => ['Order All', 'ok'],
                    'cancel' => ['Cancel', 'warn'],
                    'return' => ['Return', 'purple'],
                    'failed_delivery' => ['Failed', 'bad'],
                ];
                $tableFiles = $files->sortBy([
                    fn ($a, $b) => ($typeRank[$a->file_type] ?? 9) <=> ($typeRank[$b->file_type] ?? 9),
                    fn ($a, $b) => ($a->created_at?->getTimestamp() ?? 0) <=> ($b->created_at?->getTimestamp() ?? 0),
                ])->values();
                $totalData = 0;
                $totalPesanan = 0;
                $totalItem = 0;
                $totalNilai = 0.0;
            @endphp
            <div class="table-wrap">
                <table class="table-mkt table-recap-file">
                    <thead>
                        <tr>
                            <th>No.</th>
                            <th>Nama File</th>
                            <th>Jenis File</th>
                            <th>Tanggal Upload</th>
                            <th class="num">Total Data</th>
                            <th class="num">Total Pesanan</th>
                            <th class="num">Total Item</th>
                            <th class="num">Total Nilai</th>
                            <th>Status Parsing</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($tableFiles as $i => $f)
                            @php
                                $st = $fileStats[$f->id] ?? ['orders' => 0, 'items' => 0, 'amount' => 0.0];
                                $meta = $typeMeta[$f->file_type] ?? ['—', 'neutral'];
                                $totalData += (int) $f->total_rows;
                                $totalPesanan += (int) $st['orders'];
                                $totalItem += (int) $st['items'];
                                $totalNilai += (float) $st['amount'];
                            @endphp
                            <tr>
                                <td>{{ $i + 1 }}</td>
                                <td>
                                    <div>{{ $f->original_name }}</div>
                                    <div class="small-mkt text-muted-mkt"><span class="mono">{{ $f->standard_name }}</span></div>
                                    @if ($shopCode === '')
                                        <div class="small-mkt text-muted-mkt">{{ $f->shop?->name }}</div>
                                    @endif
                                </td>
                                <td><span class="badge-mkt {{ $meta[1] }}">{{ $meta[0] }}</span></td>
                                <td class="text-nowrap">{{ $f->created_at?->format('d M Y H:i') }}</td>
                                <td class="num">{{ format_angka($f->total_rows) }}</td>
                                <td class="num">{{ format_angka((int) $st['orders']) }}</td>
                                <td class="num">{{ format_angka((int) $st['items']) }}</td>
                                <td class="num">{{ format_rupiah($st['amount']) }}</td>
                                <td>
                                    @if ($f->status === 'completed')
                                        <span class="badge-mkt ok">✓ Berhasil</span>
                                    @elseif ($f->status === 'partial')
                                        <span class="badge-mkt warn">⚠ Sebagian</span>
                                    @elseif ($f->status === 'failed')
                                        <span class="badge-mkt bad">✕ Gagal</span>
                                    @elseif ($f->status === 'processing')
                                        <span class="badge-mkt info">Diproses</span>
                                    @else
                                        <span class="badge-mkt neutral">Menunggu</span>
                                    @endif
                                </td>
                                <td class="text-nowrap">
                                    <button class="btn btn-mkt-outline btn-sm js-file-history" type="button"
                                            data-url="{{ route('recap.file.history', $f) }}"
                                            data-name="{{ $f->original_name }}"
                                            title="History upload file ini"><x-icon name="clock" /> History</button>
                                    <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.show', $f) }}"><x-icon name="eye" /> Detail</a>
                                    <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.download', $f) }}" title="Unduh file asli"><x-icon name="download" /></a>
                                    @if (auth()->user()->canManage())
                                        <form method="post" action="{{ route('recap.file.destroy', $f) }}" class="d-inline" data-confirm="Hapus seluruh periode ini? Semua file pada periode ini (Order All, Cancel, Failed Delivery, Return) beserta data transaksi pesanan dan return pada bulan ini akan dihapus permanen. Tindakan ini tidak bisa dibatalkan.">
                                            @csrf @method('DELETE')
                                            <button class="btn btn-mkt-outline btn-sm text-danger" type="submit" title="Hapus seluruh periode ini dari rekap"><x-icon name="trash" /> Hapus Periode</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="4"><strong>Total</strong></td>
                            <td class="num"><strong>{{ format_angka($totalData) }}</strong></td>
                            <td class="num"><strong>{{ format_angka($totalPesanan) }}</strong></td>
                            <td class="num"><strong>{{ format_angka($totalItem) }}</strong></td>
                            <td class="num"><strong>{{ format_rupiah($totalNilai) }}</strong></td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </div>
</div>

{{-- Modal History upload per file — tabelnya disamakan dengan tabel Rekap File Periode --}}
<div class="modal fade" id="fileHistoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-800">History Upload File <span class="mono" id="fhFileName"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body" id="fileHistoryBody">
                <div class="skeleton mb-2" style="height:18px;width:60%"></div>
                <div class="skeleton mb-2" style="height:14px;width:85%"></div>
                <div class="skeleton" style="height:120px"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-mkt-outline btn-sm" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
  'use strict';
  var modalEl = document.getElementById('fileHistoryModal');
  if (!modalEl || !window.bootstrap) return;
  var modal = new bootstrap.Modal(modalEl);
  var body = document.getElementById('fileHistoryBody');
  var nameEl = document.getElementById('fhFileName');

  document.querySelectorAll('.js-file-history').forEach(function (btn) {
    btn.addEventListener('click', function () {
      nameEl.textContent = btn.getAttribute('data-name') || '';
      body.innerHTML = '<div class="skeleton mb-2" style="height:18px;width:60%"></div><div class="skeleton mb-2" style="height:14px;width:85%"></div><div class="skeleton" style="height:120px"></div>';
      modal.show();
      window.mktFetch(btn.getAttribute('data-url'), { headers: { 'Accept': 'text/html' } })
        .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.text(); })
        .then(function (html) { body.innerHTML = html; })
        .catch(function () { body.innerHTML = '<div class="alert-mkt bad mb-0">Gagal memuat history file.</div>'; });
    });
  });
})();
</script>
@endpush
