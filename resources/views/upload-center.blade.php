<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Upload Center · {{ config('app.name') }}</title>
<link rel="stylesheet" href="{{ asset('assets/vendor/bootstrap/bootstrap.min.css') }}?v={{ asset_version('assets/vendor/bootstrap/bootstrap.min.css') }}">
<link rel="stylesheet" href="{{ asset('assets/css/app.css') }}?v={{ asset_version('assets/css/app.css') }}">
</head>
<body>
<header class="topbar">
    <div class="container py-3 d-flex justify-content-between align-items-center gap-2">
        <span class="fw-bold text-white">FILE CENTER <span class="text-white-50 fw-normal ms-2">/ Upload</span></span>
        <span class="small text-white-50">Laravel {{ app()->version() }} · MySQL {{ config('database.connections.'.config('database.default').'.database') }}</span>
    </div>
</header>
<main class="container py-4 py-lg-5"
      data-max-bytes="{{ $maxBytes }}"
      data-upload-endpoint="{{ url('/api/upload') }}"
      data-action-endpoint="{{ url('/') }}"
      data-csrf="{{ csrf_token() }}"
      data-uploads-endpoint="{{ url('/api/uploads') }}"
      id="uploadCenter">
    <div class="mb-4">
        <div class="eyebrow">OPERATIONS / FILE MANAGEMENT</div>
        <h1 class="h2 fw-bold mt-2 mb-1">Upload Center</h1>
        <p class="text-secondary mb-0">Upload file, parsing setiap row XLSX/CSV, dan pantau hasil validasi.</p>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-6 col-lg-3"><div class="metric"><small>Total file</small><strong id="total">0</strong></div></div>
        <div class="col-6 col-lg-3"><div class="metric"><small>Berhasil</small><strong class="text-success" id="success">0</strong></div></div>
        <div class="col-6 col-lg-3"><div class="metric"><small>Gagal / sebagian</small><strong class="text-danger" id="failed">0</strong></div></div>
        <div class="col-6 col-lg-3"><div class="metric"><small>Dalam antrean</small><strong id="pending">0</strong></div></div>
    </div>
    <div class="row g-3 mb-4">
        <div class="col-4"><div class="metric"><small>Total row terbaca</small><strong id="rowtotal">0</strong></div></div>
        <div class="col-4"><div class="metric"><small>Row sukses</small><strong class="text-success" id="rowsuccess">0</strong></div></div>
        <div class="col-4"><div class="metric"><small>Row gagal</small><strong class="text-danger" id="rowfailed">0</strong></div></div>
    </div>

    <section class="panel mb-4 p-3 p-md-4">
        <h2 class="h5 fw-bold mb-3">Upload files</h2>
        <div class="row g-2 mb-3">
            <div class="col-12 col-md-4">
                <label for="uploadPeriod" class="form-label small mb-1">Periode laporan (bulan)</label>
                <input id="uploadPeriod" type="month" class="form-control form-control-sm" placeholder="YYYY-MM">
            </div>
            <div class="col-12 col-md-4">
                <label for="uploadUploader" class="form-label small mb-1">Nama pengunggah (opsional)</label>
                <input id="uploadUploader" type="text" class="form-control form-control-sm" maxlength="100" placeholder="mis. Nama kamu">
            </div>
            <div class="col-12 col-md-4 d-flex align-items-end">
                <span class="small text-secondary">Periode dipakai untuk rekap bulanan &amp; mencegah laporan bulan sama tersimpan dobel tanpa sengaja.</span>
            </div>
        </div>
        <div id="excelHealth" class="alert alert-secondary small py-2" role="status">Memeriksa kesiapan PhpSpreadsheet…</div>
        <div id="dbHealth" class="alert alert-secondary small py-2" role="status">Memeriksa koneksi database…</div>
        <div id="drop" class="dropzone text-center" tabindex="0" role="button" aria-label="Pilih atau jatuhkan file untuk upload">
            <div class="upload-icon" aria-hidden="true">↑</div>
            <h3 class="h6 fw-bold mt-3">Drag &amp; drop file di sini</h3>
            <p class="text-secondary small mb-3">Parsing: XLSX &amp; CSV · Format lain hanya disimpan · Maks. @bytes($maxBytes) per file</p>
            <button id="choose" type="button" class="btn btn-outline-primary btn-sm px-4">Pilih file</button>
            <input id="files" type="file" multiple hidden accept=".{{ implode(',.', $extensions) }}">
        </div>
        <div class="d-flex flex-wrap justify-content-between align-items-center mt-4 gap-2">
            <span class="fw-semibold small">Overall upload progress</span>
            <span class="small text-secondary" id="overallText">0%</span>
        </div>
        <div class="progress mt-2" role="progressbar" aria-label="Overall upload progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div id="overall" class="progress-bar" style="width:0%"></div></div>
        <div class="mt-4 d-flex justify-content-between gap-2">
            <span class="fw-semibold small">Parsing progress (file aktif)</span>
            <span class="small text-secondary" id="parseText">0%</span>
        </div>
        <div class="progress parsing-progress mt-2" role="progressbar" aria-label="Parsing progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div id="parseBar" class="progress-bar bg-success" style="width:0%"></div></div>
        <div id="parseDetail" class="small text-secondary mt-2" role="status">Menunggu upload file.</div>
        <div class="stage-track mt-3" id="stages">
            <span data-stage="upload">1. Upload</span>
            <span data-stage="stored">2. Simpan file</span>
            <span data-stage="reading">3. Baca file</span>
            <span data-stage="parsing">4. Parsing row</span>
            <span data-stage="done">5. Hasil</span>
        </div>
        <p id="status" class="small text-secondary mt-2 mb-0" role="status">Belum ada file yang dipilih.</p>
        <div class="d-flex flex-wrap gap-2 mt-3">
            <button id="start" class="btn btn-primary" disabled>Mulai upload</button>
            <button id="retry" class="btn btn-outline-secondary" disabled>Ulangi yang gagal</button>
            <button id="clear" class="btn btn-outline-secondary" disabled>Bersihkan daftar</button>
        </div>
    </section>

    <section class="panel mb-4">
        <div class="p-3 p-md-4 pb-md-3">
            <h2 class="h5 fw-bold mb-1">File queue</h2>
            <p class="small text-secondary mb-0">Daftar file dalam sesi halaman ini.</p>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Nama file</th><th>Ukuran</th><th>Progress</th><th>Status</th><th>Keterangan</th></tr></thead>
                <tbody id="rows"><tr><td colspan="5" class="text-center text-secondary py-4">Belum ada file.</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="panel mb-4 p-3 p-md-4" id="resultPanel">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Hasil upload &amp; parsing</h2>
                <p class="small text-secondary mb-0">Semua data hasil parsing, termasuk isi setiap kolom asli. Tidak ada batas tampilan 25 row.</p>
            </div>
            <div>
                <label for="resultFile" class="form-label small mb-1">Filter file</label>
                <select id="resultFile" class="form-select form-select-sm"><option value="all">Semua file</option></select>
            </div>
        </div>
        <div class="nav nav-tabs" role="tablist" aria-label="Status parsing">
            <button id="tabSuccess" class="nav-link active" role="tab" aria-selected="true" aria-controls="resultBody" type="button">Berhasil <span id="resultSuccess" class="badge text-bg-success">0</span></button>
            <button id="tabFailed" class="nav-link" role="tab" aria-selected="false" aria-controls="resultBody" type="button">Gagal <span id="resultFailed" class="badge text-bg-danger">0</span></button>
        </div>
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 py-3">
            <span id="resultStatus" class="small text-secondary" role="status">Belum ada hasil parsing.</span>
            <button id="reloadResults" type="button" class="btn btn-sm btn-outline-secondary">Refresh hasil</button>
        </div>
        <div id="resultBody" role="tabpanel" aria-labelledby="tabSuccess">
            <div id="resultTables" class="result-scroll" tabindex="0" aria-label="Tabel seluruh data hasil parsing">
                <p class="text-secondary text-center py-4 mb-0">Belum ada data.</p>
            </div>
        </div>
    </section>

    <section class="panel mb-4" id="historyPanel">
        <div class="p-3 p-md-4 pb-md-3 d-flex flex-wrap justify-content-between align-items-start gap-2">
            <div>
                <h2 class="h5 fw-bold mb-1">Riwayat upload tersimpan</h2>
                <p class="small text-secondary mb-0">Tersimpan permanen di MySQL. Klik "Lihat hasil" untuk membuka detail per row.</p>
            </div>
            <div class="d-flex gap-2 align-items-end">
                <div>
                    <label for="historyPeriod" class="form-label small mb-1">Filter periode</label>
                    <input id="historyPeriod" type="month" class="form-control form-control-sm">
                </div>
                <button id="reloadHistory" type="button" class="btn btn-sm btn-outline-secondary">Refresh riwayat</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr><th>Waktu</th><th>Periode</th><th>Nama file</th><th>Pengunggah</th><th>Status</th><th class="text-end">Row</th><th></th></tr></thead>
                <tbody id="historyRows"><tr><td colspan="7" class="text-center text-secondary py-4">Memuat riwayat…</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="panel mb-4 p-3 p-md-4" id="recapPanel">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Rekap per periode</h2>
                <p class="small text-secondary mb-0">Jumlahkan satu kolom angka dari semua laporan bulanan pada satu tahun (dari <code>upload_row_values</code>).</p>
            </div>
        </div>
        <div class="row g-2 align-items-end">
            <div class="col-12 col-md-5">
                <label for="recapColumn" class="form-label small mb-1">Nama kolom</label>
                <input id="recapColumn" type="text" class="form-control form-control-sm" maxlength="255" placeholder="mis. Total Penjualan">
            </div>
            <div class="col-8 col-md-3">
                <label for="recapYear" class="form-label small mb-1">Tahun</label>
                <input id="recapYear" type="number" class="form-control form-control-sm" min="2000" max="2100" value="{{ now()->year }}">
            </div>
            <div class="col-4 col-md-2 d-grid">
                <button id="recapRun" type="button" class="btn btn-sm btn-primary">Hitung</button>
            </div>
        </div>
        <div class="table-responsive mt-3">
            <table class="table table-sm align-middle mb-0">
                <thead><tr><th>Periode</th><th class="text-end">Jumlah</th><th class="text-end">Baris terhitung</th></tr></thead>
                <tbody id="recapRows"><tr><td colspan="3" class="text-center text-secondary py-3">Isi nama kolom lalu klik Hitung.</td></tr></tbody>
            </table>
        </div>
    </section>

    <section class="panel p-3 p-md-4">
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
            <div>
                <h2 class="h5 fw-bold mb-1">Upload log</h2>
                <p class="small text-secondary mb-0">Log upload dan parsing per row · 200 baris terakhir (download untuk log lengkap)</p>
            </div>
            <div class="d-flex gap-2">
                <button id="refresh" class="btn btn-outline-secondary btn-sm">Refresh</button>
                <a class="btn btn-outline-primary btn-sm" href="{{ url('/api/download') }}">Download .txt</a>
            </div>
        </div>
        <pre id="log" class="log mb-2" tabindex="0">Memuat log...</pre>
        <div id="logStatus" class="small text-secondary" role="status"></div>
    </section>

    <footer class="small text-secondary mt-4">File disimpan di storage server; metadata, hasil parsing, dan nilai sel tersimpan di MySQL {{ config('database.connections.'.config('database.default').'.database') }}.</footer>
</main>
<script src="{{ asset('assets/js/app.js') }}?v={{ asset_version('assets/js/app.js') }}" defer></script>
</body>
</html>
