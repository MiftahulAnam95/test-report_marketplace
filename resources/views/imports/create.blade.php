@extends('layouts.app')
@section('title', 'Upload File')
@section('section', 'imports-create')

@section('content')
<div class="page-head">
    <span class="page-head-icon"><x-icon name="upload" /></span>
    <div>
        <h1 class="page-title">Upload File</h1>
        <p class="page-sub">Unggah file laporan Shopee: Order.all (utama), Cancel Order, Failed Delivery, Return / Refund.</p>
    </div>
    <div class="page-head-actions">
        <a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.index') }}">Hasil Parsing</a>
    </div>
</div>

@if (! auth()->user()->canManage())
    <div class="alert-mkt warn mb-3">Role Anda ({{ auth()->user()->roleLabel() }}) hanya dapat melihat data. Upload file dilakukan oleh Admin Operasional atau Super Admin.</div>
@else
<div class="row g-4">
    <div class="col-lg-7">
        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="file" /></span>
                <div><h2 class="panel-title">Form Upload</h2><p class="panel-sub">Validasi: ekstensi, ukuran, header kolom, jenis file, periode, toko, duplikat hash</p></div>
            </div>
            <div class="panel-body">
                <form id="uploadForm" method="post" action="{{ route('imports.store') }}" enctype="multipart/form-data" novalidate
                      data-prefixes="{{ json_encode(collect($fileTypes)->map(fn ($m) => $m['prefix'])) }}"
                      data-max-bytes="{{ $maxBytes }}"
                      data-allowed="{{ json_encode($allowed) }}">
                    @csrf
                    @if ($shops->isEmpty())
                        <div class="alert-mkt warn mb-3" role="alert">
                            <strong>Daftar toko belum tersedia.</strong> Tabel <code>shops</code> masih kosong (database belum siap atau belum di-seed).
                            Jalankan <code>php artisan db:seed --class=ShopMarketplaceSeeder --force</code> lalu muat ulang halaman ini.
                        </div>
                    @endif
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="shop">Toko <span class="text-danger">*</span></label>
                            <select class="form-select @error('shop') is-invalid @enderror" id="shop" name="shop" required>
                                <option value="">— Pilih toko —</option>
                                @foreach ($shops as $shop)
                                    <option value="{{ $shop->code }}" @selected(old('shop', $prefillShop) === $shop->code)>{{ $shop->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="marketplace">Marketplace</label>
                            <select class="form-select" id="marketplace" name="marketplace">
                                @foreach ($marketplaces ?? [['code' => 'shopee', 'label' => 'Shopee']] as $mp)
                                    <option value="{{ $mp['code'] }}" @selected(old('marketplace', 'shopee') === $mp['code'])>{{ $mp['label'] }}</option>
                                @endforeach
                            </select>
                            <div class="form-text">Tahap berikutnya dapat ditambah marketplace lain tanpa ubah sistem.</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="file_type">Jenis File <span class="text-danger">*</span></label>
                            <select class="form-select @error('file_type') is-invalid @enderror" id="file_type" name="file_type" required>
                                <option value="">— Pilih jenis file —</option>
                                @foreach ($fileTypes as $key => $meta)
                                    <option value="{{ $key }}" @selected(old('file_type', $prefillType) === $key)>{{ $meta['label'] }} ({{ $meta['prefix'] }}_YYYYMMDD_YYYYMMDD)</option>
                                @endforeach
                            </select>
                            <div class="form-text" id="typeHint">Header kolom file akan divalidasi sesuai jenis file yang dipilih.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="period_start">Periode Mulai <span class="text-danger">*</span></label>
                            <input class="form-control @error('period_start') is-invalid @enderror" type="date" id="period_start" name="period_start" value="{{ old('period_start', $defaultStart) }}" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="period_end">Periode Akhir <span class="text-danger">*</span></label>
                            <input class="form-control @error('period_end') is-invalid @enderror" type="date" id="period_end" name="period_end" value="{{ old('period_end', $defaultEnd) }}" required>
                            <div class="form-text">Periode laporan mengikuti <strong>Waktu Pesanan Dibuat</strong> (contoh: 1–31 Oktober 2026).</div>
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="file">File Laporan <span class="text-danger">*</span></label>
                            <input class="form-control @error('file') is-invalid @enderror" type="file" id="file" name="file" accept="{{ collect($allowed)->map(fn ($e) => '.'.$e)->implode(',') }}" required>
                            <div class="form-text">Format: {{ strtoupper(implode(', ', $allowed)) }} · maksimal {{ format_bytes($maxBytes) }}. Nama standar otomatis: <code id="stdNamePreview">order_all_YYYYMMDD_YYYYMMDD.xlsx</code> (nama asli tetap disimpan).</div>
                        </div>
                        <div class="col-12">
                            <div class="alert-mkt info small-mkt">
                                <strong>Cara kerja:</strong> file disimpan, divalidasi header-nya, lalu diproses bertahap di antrean (chunk {{ (int) config('marketplace.import.chunk_size', 500) }} baris) sehingga halaman tidak menunggu seluruh parsing.
                                @if ($queueIsSync)
                                    <br><strong>Catatan:</strong> QUEUE_CONNECTION=sync — proses berjalan saat upload selesai hingga tuntas. Untuk file besar gunakan <code>QUEUE_CONNECTION=database</code> dan jalankan worker (<code>php artisan import:work</code>, sudah dijalankan otomatis oleh serve.php).
                                @endif
                                Upload ulang untuk periode yang sama akan <strong>memperbarui</strong> pesanan yang ada, menambah yang baru, tanpa menghapus data lama.
                            </div>
                        </div>
                    </div>
                    <div class="d-flex gap-2 mt-3">
                        <button class="btn btn-mkt-primary" type="submit" id="uploadSubmit"><x-icon name="upload" /> Upload &amp; Proses</button>
                        <a class="btn btn-mkt-outline" href="{{ route('imports.index') }}">Batal</a>
                    </div>
                    <div class="progress-box mt-3 d-none" id="uploadProgress">
                        <div class="d-flex justify-content-between small-mkt mb-1"><span id="uploadProgressText">Mengunggah file...</span><span id="uploadProgressPct"></span></div>
                        <div class="progress-mkt"><span id="uploadProgressBar" style="width:0%"></span></div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="panel mb-4" id="panduan">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="shield" /></span>
                <div><h2 class="panel-title">Panduan Upload</h2><p class="panel-sub">Standar nama file &amp; aturan periode</p></div>
            </div>
            <div class="panel-body">
                <ul class="note-list mb-3">
                    <li><strong>Order.all</strong> = sumber transaksi utama. Ambil 15 kolom: No. Pesanan, No. Resi, Opsi Pengiriman, Waktu Pesanan Dibuat, Metode Pembayaran, Nama Produk, Nomor Referensi SKU, Nama Variasi, Harga Setelah Diskon, Jumlah, Subtotal Pesanan, Username (Pembeli), Kota/Kabupaten, Provinsi, Waktu Pesanan Selesai.</li>
                    <li><strong>Cancel Order</strong> melengkapi status pembatalan pesanan (berdasarkan No. Pesanan) — tidak membuat transaksi baru.</li>
                    <li><strong>Failed Delivery</strong> mencatat gagal kirim + kompensasi — tidak otomatis dianggap cancel.</li>
                    <li><strong>Return / Refund</strong> dicatat terpisah di tabel pengembalian — tidak mengubah status transaksi utama.</li>
                </ul>
                <div class="small-mkt">
                    <div class="fw-800 mb-1">Standar nama file</div>
                    <div class="mono">order_all_20261001_20261031.xlsx</div>
                    <div class="mono">order_cancelled_20261001_20261031.xlsx</div>
                    <div class="mono">order_failed_delivery_20261001_20261031.xlsx</div>
                    <div class="mono">order_return_20261001_20261031.xlsx</div>
                </div>
            </div>
        </div>

        <div class="panel">
            <div class="panel-head">
                <span class="panel-ico"><x-icon name="database" /></span>
                <div><h2 class="panel-title">Kolom Wajib per Jenis File</h2><p class="panel-sub">Header dicocokkan otomatis (tidak peka huruf besar/spasi)</p></div>
            </div>
            <div class="panel-body">
                <div class="small-mkt">
                    @foreach ($fileTypes as $key => $meta)
                        <details class="mb-2" @if ($loop->first) open @endif>
                            <summary class="fw-800" style="cursor:pointer">{{ $meta['label'] }}</summary>
                            <div class="mt-1">
                                <strong>Wajib:</strong> {{ implode(', ', $headerSpecs[$key]['required'] ?? []) }}
                                @if (! empty($headerSpecs[$key]['optional']))
                                    <br><strong>Opsional:</strong> {{ implode(', ', $headerSpecs[$key]['optional']) }}
                                @endif
                            </div>
                        </details>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>
@endif

@if ($recent->isNotEmpty())
    <div class="panel mt-4">
        <div class="panel-head">
            <span class="panel-ico"><x-icon name="clock" /></span>
            <div><h2 class="panel-title">Upload Terakhir</h2></div>
            <div class="panel-actions"><a class="btn btn-mkt-outline btn-sm" href="{{ route('imports.index') }}">Semua</a></div>
        </div>
        <div class="panel-body pt-2">
            <div class="table-wrap">
                <table class="table-mkt">
                    <thead><tr><th>Waktu</th><th>Toko</th><th>Jenis</th><th>File</th><th>Periode</th><th>Status</th></tr></thead>
                    <tbody>
                        @foreach ($recent as $f)
                            <tr>
                                <td>{{ $f->created_at?->format('d M Y H:i') }}</td>
                                <td>{{ $f->shop?->name }}</td>
                                <td>{{ $f->fileTypeLabel() }}</td>
                                <td><a href="{{ route('imports.show', $f) }}">{{ $f->original_name }}</a></td>
                                <td>{{ $f->period?->label }}</td>
                                <td>@include('imports.partials.status-badge', ['status' => $f->status])</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif
@endsection

@push('scripts')
<script src="{{ asset('assets/js/import.js') }}?v={{ asset_version('assets/js/import.js') }}"></script>
@endpush
