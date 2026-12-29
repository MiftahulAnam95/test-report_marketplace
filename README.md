# Marketplace Sales Management System

Aplikasi manajemen penjualan marketplace (Shopee) berbasis **Laravel 12 + MySQL**
untuk dua toko (**Bertamed** dan **Saimed**) yang mengolah file ekspor Shopee
(Excel/CSV) menjadi data transaksi, rekap, dan fondasi laporan pajak.

Dibangun mengikuti spesifikasi bertahap: analisis & arsitektur → database →
autentikasi & layout → mesin import Order.all → file pendukung (Cancel, Failed
Delivery, Return/Refund) → mapping produk → dashboard & laporan → fondasi pajak →
testing & optimasi.

## Kebutuhan

- PHP **8.2+**, Composer 2 (ekstensi `zip`, `gd`, `pdo_mysql`, `mbstring`, `xml`, `dom`, `fileinfo`).
- **MySQL/MariaDB** — database `test_report_marketplace`.
- `storage/` dan `bootstrap/cache/` dapat ditulis proses PHP.
- Document root web server wajib `public/`.

## Instalasi cepat (Windows / XAMPP)

```bat
setup.bat
```

`setup.bat` → `tools/setup.php` akan: diagnosa lingkungan, unduh Composer bila belum
ada, `composer install`, salin `.env`, buat `APP_KEY`, membuat database
`test_report_marketplace`, menjalankan migrasi, lalu mengisi toko & akun
marketplace dari config (`ShopMarketplaceSeeder`, idempoten). Setelah itu cukup:

```bat
serve.bat
```

Toko (Bertamed, Saimed) juga diisi otomatis oleh `serve.php` dan oleh aplikasi
sendiri (`App\Support\ShopBootstrap`) bila tabel `shops` masih kosong, jadi pilihan
Toko di form Upload / filter tidak pernah kosong. Akun pengguna contoh untuk
pemetaan role SSO bersifat opsional: `php artisan db:seed --class=UserSeeder --force`.

`serve.bat` → `serve.php` menyalakan server di `http://127.0.0.1:8000` dan
menjalankan worker antrean (`php artisan import:work`) di latar belakang.

### Linux / macOS

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --force
php artisan db:seed --class=ShopMarketplaceSeeder --force
php artisan serve & php artisan import:work
```

> **Database lama (sebelum fitur pajak)?** Jalankan ulang `php artisan migrate` —
> migrasi `000007` melengkapi tabel `tax_configurations` & kolom
> `transaction_financials` yang belum ada. Tanpa ini upload file gagal massal
> dengan `Base table ... tax_configurations doesn't exist`.

**Login dinonaktifkan sementara (menunggu SSO).** Tidak ada halaman `/login` maupun
`/logout`; semua halaman langsung terbuka memakai pengguna lokal sementara
**"Miftahul Anam"** (role Super Admin, tidak disimpan ke database) lewat middleware
`UseLocalUser`. Role, tabel `users`, `UserSeeder` (`admin@example.com`, `operator@example.com`,
`staff@example.com` — dapat diubah lewat variabel `SEED_*` di `.env`), middleware `role`,
dan audit log tetap ada dan siap dipakai SSO nanti. Mode diatur di `.env`
(`AUTH_MODE=none`; nilai `sso` menolak akses tanpa pengguna terautentikasi — implementasi
SSO menyusul). Seeder tetap membuat 3 akun contoh untuk pemetaan role saat SSO aktif.

## Modul

| Menu | Fungsi |
|---|---|
| Dashboard | Ringkasan total transaksi, pesanan, produk terjual, omzet, berhasil/cancel/failed/return/refund/% sukses; termasuk grafik **Tren Retur, Cancel & Failed Delivery** (dipindah dari Dashboard Transaksi); filter toko/marketplace/tahun/bulan dan rentang tanggal (dari–sampai) — pada Dashboard filter-bar memakai modifier **`filter-fill`** sehingga kolom filternya melebar (flex) memenuhi seluruh lebar card sampai tombol Terapkan/Reset; label **Periode:** (+badge Rentang tanggal) dihapus dari filter bar Dashboard; default saat halaman dibuka = tahun terakhir berdata dengan **Bulan = "Semua Bulan"** (bukan bulan berjalan); grafik tren penjualan, jumlah transaksi, status, produk, customer, dan perbandingan periode (delta vs bulan/tahun/rentang sebelumnya + garis pembanding tahun lalu) — panel chart pada `chart-grid` saling menyesuaikan tinggi baris: `chart-box` meregang (flex) mengisi body panel sehingga **tidak ada ruang kosong** di bawah chart (mis. Tren Retur berdampingan dengan tabel Customer Teratas) dan chart tampil terpusat memenuhi panel (Chart.js responsive ikut mengisi); panel **Penjualan per Toko** (item terakhir grid) memakai `span-2` sehingga lebar penuh — cell kanannya tidak lagi kosong setengah baris.  Tabel **Customer Teratas**, **Penjualan per Toko** & **File Terbaru** punya kolom **No.** **Tampilan mobile (≤760px):** kartu statistik 2 kolom (kartu terakhir selebar penuh, kartu dipadatkan), filter 2 kolom + tombol Terapkan/Reset selebar penuh, tabel lebar (Penjualan per Toko & File Terbaru) bisa digeser horizontal di dalam panel (kelas `table-scroll-mobile`, min-width 520px — di desktop tetap tanpa scroll), padding panel dipadatkan, tombol Upload File selebar penuh, font & legend chart lebih kecil. |
| Upload File | Unggah 4 jenis file Shopee: `order_all`, `order_cancelled`, `order_failed_delivery`, `order_return`. Wajib pilih Toko, Marketplace, Periode, Jenis file. Tombol **Upload & Proses** menampilkan progress bar nyata **hanya di modal SweetAlert2**: persentase byte terkirim dari `xhr.upload.onprogress`, lalu **angka progres pemrosesan nyata** — persentase + jumlah baris diproses + estimasi sisa waktu — dari stream NDJSON (`X-Upload-Progress`, `QUEUE_CONNECTION=sync`) atau polling `/progress` per detik (antrean database); popup baru ditutup setelah selesai lalu membuka halaman hasil — tidak ada layar gantung tanpa angka dan tidak ada progress bar tambahan di halaman. |
| Hasil Parsing | Daftar semua file (filter toko/marketplace/jenis/status) + progress nyata (polling + estimasi sisa waktu/ETA), detail per baris, daftar error yang dapat diunduh (CSV), hapus data file beserta transaksi yang berasal darinya (termasuk file yang masih diproses), link **← Kembali ke Rekap Per File** (kelas `page-back`, sama seperti di halaman Detail Rekap File) di halaman detail untuk balik ke rekap periode file tersebut (selalu tampil di semua status, lengkap dengan konteks periode/toko/marketplace). **Tab sidebar dihapus** — halaman tetap ada (link dari empty-state Dashboard & panel File Terbaru). |
| Dashboard Transaksi | Visualisasi transaksi dari agregasi SQL (status, tren, toko).  Tabel **Penjualan per Toko** punya kolom **No.** **Tab sidebar dihapus**; grafik **Tren Retur, Cancel & Failed Delivery** dipindah ke halaman Dashboard utama. |
| Transaksi | Daftar transaksi (filter toko/marketplace/status/tanggal + pencarian server `q`), sorting & paginasi client-side via DataTables, detail JSON modal, ekspor Excel.  Halaman **Detail Pesanan** (`/transaksi/{id}`) sesuai desain baru: tombol **← Kembali ke Detail Customer** (ke halaman sebelumnya, fallback Daftar Transaksi), judul **Detail Pesanan** + nama toko + baris **No Pesanan:** + badge status, 3 kartu info sejajar memakai field readonly (Nama Username / Asal Provinsi / Asal Kota; No Resi / Metode Pengiriman / Waktu Pesanan Dibuat; Metode Pembayaran / Total Nominal + field **Alasan** — hanya tampil untuk status `cancelled`/`failed_delivery`/return, pesanan sukses tidak menampilkannya; isinya `cancel_reason` → `failed_delivery_status` → alasan record pengembalian), lalu panel **Daftar Barang Pesanan** dengan tombol **Export Data** (→ `/transaksi/{id}/export`, xlsx per pesanan), pencarian **Cari Produk** — satu-satunya search bar di halaman: input ini mengendalikan DataTables lewat atribut `data-dt-search-input` sehingga kotak "Cari:" bawaan tidak dirender, dan tabel 7 kolom (No, Nama Produk, No Ref SKU, Nama Variasi, Harga Setelah Diskon, Qty — center, Sub Total). |
| Tabel Data | **Semua** tabel data di seluruh halaman (dashboard, transaksi, rekap, upload/hasil parsing, error, log aktivitas, mapping, pengaturan, pajak) memakai **DataTables** — pencarian, sorting, dan pagination client-side dengan label Bahasa Indonesia; urutan awal mengikuti server; tipe khusus agar sort tanggal (`15 Oct 2026 14:30`/ISO), uang (`Rp 15.000`), dan angka (`1.234`) benar; paginasi server (partial `pagination`) dihapus; baris **empty-state** (satu sel `colspan`) tidak diinit sebagai data sehingga tidak memicu alert DataTables `Requested unknown parameter` (tn/4) dan info "1 data" yang keliru; tabel 0 baris menampilkan teks kosong Indonesia "Tidak ada data" (`emptyTable`), bukan bawaan Inggris; **tanpa scroll horizontal** — header/sel wrap (`overflow-wrap: anywhere`), `.table-wrap` tidak lagi `overflow-x`, tabel modal transaksi tanpa `table-responsive`. |
| Rekap Per File | Kartu 12 bulan (jumlah transaksi, jumlah file, status upload), daftar file bulan terpilih, tombol unduh rekap Excel, filter marketplace di pojok kanan atas — **dropdown "pilih toko" dihapus** (pilih toko lewat link sidebar Rekap Data Bertamed/Saimed, atau induk "Rekap Data Per File" untuk Semua Toko; nilai toko tetap dikirim hidden agar ganti marketplace tidak mereset konteks toko).  Tombol atas (urut): **Details Rekap File** (otomatis **disabled** — berupa `<button disabled>` — bila periode terpilih belum ada file yang diupload) → membuka halaman **Detail Rekap File** (back link + subtitle periode + 5 kartu statistik seperti halaman rekap, lalu tabel **Daftar Transaksi**: 15 kolom, filter bar bergaya kartu putih sejajar seperti kartu statistik (grid 3 kolom di latar abu: **Kategori Transaksi**, **Metode Pengiriman**, **Metode Pembayaran** — select auto-submit server-side; pencarian `q`, filter File & select Baris sudah dihapus dari baris filter), DataTables 25 baris — scroll horizontal diizinkan khusus halaman ini via `data-dt-scroll-x`, dengan `white-space: nowrap` hanya dipasang setelah tabel di-init DataTables (kelas `.dataTable`) agar saat data kosong sel tetap wrap dan 15 kolom tidak meluber ke luar panel) → **Upload File** (dulu "Upload File Sekarang") → Unduh Rekap.  Di kolom **Aksi** tiap baris file ada tombol **Hapus Periode** (khusus Super Admin/Admin Operasional, dengan konfirmasi) yang menghapus **seluruh periode** file tersebut untuk toko + akun itu — semua file pada periode yang sama (semua jenis) dibuang beserta record import, staging, error, job, dan berkas fisiknya (route `recap.file.destroy` → `ImportPeriodDeleter`), lalu pesanan dan return berdasarkan partition bulan periode ikut disapu bersih beserta item/keuangan/event-nya. Dengan begitu tidak ada lagi sisa data periode hanya karena pesanan sempat disentuh file pendukung (Cancel/Failed/Return) pada periode yang sama. Penghapusan satu file saja tetap tersedia di halaman Hasil Parsing (`ImportFileDeleter`: pesanan eksklusif file ikut hilang, item yang terakhir disentuh file dibuang + subtotal dihitung ulang, return eksklusif hilang, status Cancel/Failed dikembalikan menurut event). File yang masih `queued`/`processing` pun boleh dihapus — proses antreannya berhenti karena record & staging-nya dibuang. Di kolom **Aksi** tiap baris file juga ada tombol **History** → modal berisi riwayat semua file yang pernah di-upload untuk identitas yang sama (`standard_name` + toko, route `recap.file.history` → fragment HTML); kolom tabel history **disamakan** dengan tabel Rekap File Periode, dan baris file yang diklik ditandai `table-active`.  Kolom **Jenis File**, **Status Parsing**, dan **Aksi** di kedua tabel (utama + history) **rata tengah** (th & td) via CSS scoped `.table-recap-file`. |
| Rekap per Customer | Desain baru: judul **Rekapan Transaksi Per Customer {Toko}** + sub "Merangkum performa customer berdasarkan username"; filter bar 4 kontrol auto-submit (**Periode berupa date-range preset**: Hari ini, Minggu ini — default, Bulan ini, Bulan Kemarin, Tahun ini, Tahun Lalu, Pilih Tanggal + input From/To + tombol Reset; parameter lama `year`/`month`/`period` tetap diterima; Provinsi, Metode Pengiriman, Metode Pembayaran) — tiga select-nya ter-init **Selectize.js 0.15** (npm `@selectize/selectize`, atribut `data-selectize` + `data-placeholder` — **bisa search: ketik langsung di dalam field**, dropdown menyaring opsi saat diketik; placeholder per filter: "Pilih provinsi...", "Pilih metode pengiriman...", "Pilih metode pembayaran..." tampil selama belum dipilih; auto-submit di-binding lewat DELEGASI jQuery di document (selectize.init() memanggil $input.replaceWith() yang menghapus handler langsung di select lewat jQuery.cleanData — handler di document selamat dan trigger change membuih ke document); aset Select2 dilepas) + Marketplace di page-head — **dropdown Toko dihapus dari pojok kanan atas** (pemilihan toko lewat sidebar Rekap CS {Toko}); 5 kartu ringkasan (Total Customer Aktif, Total Transaksi, Total Nominal Transaksi, Transaksi Customer Tertinggi + username, Provinsi Terbanyak); tombol **Export Data**; panel **Daftar Customer** + **Cari Username** di panel-head; tabel 13 kolom (No., Username, Provinsi, Total Transaksi, Success, Cancel, Return, Failed, Metode Pengiriman, Metode Pembayaran — **nilai mayoritas per customer**, Total Nominal, Transaksi Terakhir `d M Y`, Aksi → **Detail** membuka **halaman terpisah** `/rekap-customer/detail` (panel inline `#detail-customer` di bawah tabel dihapus; link lama `?customer=` otomatis dialihkan ke halaman detail; tabel detail 9 kolom: No., No. Pesanan, Waktu, Toko, Status, Qty, Subtotal, Refund, **AKSI** (tombol Buka) — panel judulnya hanya **Daftar Pesanan** (nama customer & hint \"Klik Buka\" dihapus), dan **No., Toko, Status, Qty, Aksi rata tengah** (th & td, via CSS scoped `.table-detail-customer`; Qty menimpa rata-kanan `.num`)); footer DataTables `Menampilkan 1–8 dari N customer` + `Tampilkan 8`, tanpa search bawaan; penyesuaian kolom (No. & status nowrap, Provinsi 9,5% lebih lega, Transaksi Terakhir 88px lebih sempit, header Total Transaksi tumpuk (Total/Transaksi) + center, Success/Cancel/Return/Failed/Aksi center, header Total Nominal left); parameter lama `year`/`month` tetap diterima. |
| Mapping Produk | Produk hasil import (nama, SKU, variasi) → `website_product_id`; status Pending/Matched/Rejected; adapter master produk website (siap dihubungkan). |
| Laporan Pajak | Fondasi 10 komponen: nilai penjualan, diskon, pembatalan, pengembalian dana, biaya marketplace, biaya administrasi, kompensasi, nilai bersih, DPP, pajak terutang. Tarif **tidak di-hard-code**; diatur di Pengaturan. |
| Log Aktivitas | Audit: upload/re-upload, import selesai/gagal, mapping, perubahan data, ekspor (aksi login/logout otomatis tercatat lagi setelah SSO aktif). |
| Pengaturan | Toko & akun marketplace + konfigurasi pajak. Bagian **Pengguna & Role** dan **Sistem & Integrasi** (status sistem, integrasi produk, form parameter import, info penambahan toko via seeder) dihapus dari halaman (route `settings.users.*`, `settings.app.update`, tabel `users` tetap ada untuk SSO/migrasi & tes). |

## Peran & hak akses

- **Super Admin** — semua termasuk kelola pengguna.
- **Admin Operasional** — upload, hapus record import, mapping produk, kelola pajak & parameter import.
- **Staff** — lihat dashboard, hasil parsing, transaksi, rekap, laporan; tidak dapat upload/mengubah data.

**Saat ini login dinonaktifkan sementara (menunggu SSO):** tanpa langkah login, setiap
request mendapat pengguna lokal sementara **"Miftahul Anam"** ber-role Super Admin
(`config/marketplace.php` → `auth.mode = 'none'`, middleware `UseLocalUser`, tidak
disimpan ke database sehingga `activity_logs.user_id`/`import_files.uploaded_by` bernilai
NULL dengan nama "Miftahul Anam"). Pembatasan `role` per rute tetap aktif dan teruji; bila
`AUTH_MODE=sso` diaktifkan sebelum SSO terpasang, halaman internal menolak akses
(403 halaman / 401 JSON).

## Mesin Import

Pipeline: `ImportService::store` (validasi) → simpan file dengan nama standar
`{prefix}_{YYYYMMDD}_{YYYYMMDD}.{ext}` di storage berdasarkan **periode laporan**:
`imports/{YYYY}/{YYYY-MM}/staging/{marketplace}/{toko}/` → job `ProcessImportFile`
(baca header, staging per chunk) → `ProcessImportChunk` (upsert transaksi per
chunk 500 baris, dapat diatur) → `FinalizeImport`. Setelah selesai, file
`completed`/`partial` menjadi satu-satunya versi **active** untuk kombinasi
toko + akun + periode + jenis file; versi aktif lama dipindahkan ke
`history` dan ditandai `superseded_by_id`, sedangkan file gagal masuk
`history/failed` tanpa menggantikan versi aktif. Registry database menyimpan
`storage_disk`, `storage_state`, `is_current`, `period_year`, dan
`period_month`. File lama dapat ditata dengan `imports:organize-storage`
(cek dulu dengan `--dry-run`), tanpa langsung memecah database per bulan.

Di database, tabel-tabel besar `sales_orders`, `sales_order_items`,
`sales_order_events`, `sales_returns`, `sales_return_items`,
`transaction_financials`, `import_jobs`, `import_staging_rows`, dan
`import_errors` memiliki kolom routing `partition_year`/`partition_month`
(Fase 2). Pesanan/item/keuangan mengikuti bulan `order_created_at`, return
mengikuti bulan pesanan pada baris return, sedangkan staging/job/error
mengikuti periode file. Perintah `imports:archive-year {tahun}` membuat
snapshot tahun itu ke tabel `*_archive` (dengan `archive_year` + `source_id`),
mencatat count & checksum per entitas di `archive_year_runs`, dan menandai
`import_files.archived_at`. Snapshot bersifat idempoten dan **tidak
menghapus data panas**; `import_staging_rows` tidak diarsipkan karena file
asli di storage dapat diproses ulang. Tabel arsip dipersiapkan agar kelak
bisa dipindah per tahun ke database arsip tersendiri tanpa mengubah kode
aplikasi utama.

- Identitas pesanan: `shop_id + marketplace_account_id + marketplace_order_no`.
  Identitas item: `sales_order_id + source_line_key` (fingerprint identitas item
  + nomor kemunculan untuk baris identik).
- **Upload ulang idempoten**: tidak membuat transaksi ganda, memperbarui yang
  berubah, menambah yang baru, menyimpan riwayat di `sales_order_events`,
  mencatat `new_rows`/`updated_rows`/`unchanged_rows`/`failed_rows`.
  Transaksi lama yang tidak ada di file baru **tidak** dihapus otomatis.
- Status internal: `completed`, `cancelled`, `failed_delivery`, `processing`,
  `unknown`; prioritas konflik `unknown < processing < completed < failed_delivery < cancelled`
  (lihat `config/marketplace.php`). Return dicatat terpisah di `sales_returns`.
- Cancel & Failed Delivery hanya **melengkapi** pesanan yang sudah ada (tidak pernah
  membuat transaksi baru). Return bisa tercatat walau pesanan belum ada.
- Validasi: ekstensi, ukuran, header kolom, jenis file, toko, periode, duplikat
  hash SHA-256, kecocokan jenis file dengan prefix nama file.
- Error per baris tersimpan di `import_errors` (kode, kolom, pesan, nilai mentah);
  status file `partial` bila sebagian gagal — tidak dianggap sukses.
- **Partition & arsip (Fase 2)**: lihat paragraf di atas. Return lintas tahun
  tetap tercatat di tahun pesanannya; laporan lintas periode dan pengaitan
  cancel/return ke pesanan lama tidak berubah karena database panas tetap satu.
- **Kecepatan import (Fase 3)**: XLSX dibaca secara **streaming**
  (`ZipArchive` + `XMLReader` di `SpreadsheetReader`, PhpSpreadsheet hanya
  fallback/format lain) sehingga file tidak lagi dimuat utuh berulang kali:
  validasi header berhenti di 20 baris pertama, dan tahap parse memakai
  **single-pass** (pencarian header + parsing dalam satu iterasi). Penerapan
  baris juga dibuat massal per chunk: item pesanan/return dimuat sekali,
  ringkasan pesanan dihitung dari cache item, keuangan transaksi
  disinkronkan sekali per pesanan (`FinanceService::syncMany`) **sebelum**
  commit chunk, event ditulis bulk-insert setelah commit, dan satu chunk
  berjalan dalam satu transaksi (baris gagal di-rollback ke savepoint-nya).
  Benchmark sandbox (8000 baris Order.all, SQLite in-memory): ±60 detik →
  ±30 detik. Angka di mesin nyata (MySQL/XAMPP) berbeda, tetapi arah dan
  urutan besarnya sama; keuntungan transaksi chunk terutama terasa di MySQL.
- **Kecepatan load data (skema big data, migrasi `000010`)**: halaman laporan
  tidak lagi menghitung ulang agregat yang sama dalam satu request, dan
  statistik per file tidak lagi menarik `normalized_json` staging ke PHP:
  - `import_staging_rows.order_no` disalin dari JSON saat baris ditulis
    (backfill migrasi untuk baris lama). `fileStats()` menjadi **satu query
    SQL** — pasangan `(file, order_no)` unik dari staging `applied` di-join ke
    pesanan & itemnya — menggantikan pola muat-seluruh-staging + decode JSON
    per baris + query terpisah per file.
  - Covering index sesuai pola filter laporan:
    `sales_orders(shop_id, marketplace_account_id, order_created_at, status, subtotal, product_count)`
    dan pasangan terbaliknya (marketplace dulu), indeks sejenis di
    `sales_returns`, `sales_order_items(last_import_file_id, sales_order_id, subtotal)`,
    serta `import_files(shop_id, standard_name, created_at)` untuk modal History.
    Agregasi dashboard/rekap cukup membaca index.
  - `FileRecapService` meng-cache hasil `yearOverview`/`availableYears`/
    `latestMonthWithData` per request, dan `latestMonthWithData` kini dua
    query `MAX(...)` ringan (sebelumnya membangun overview 12 bulan penuh,
    dipanggil berulang kali saat halaman memilih tahun/bulan terbaru).
    `SalesReportService::monthlyTrendForYear` juga di-cache per request.
  Benchmark sandbox (240.000 pesanan, SQLite in-memory): halaman Rekap Per
  File ±2,6–3,0 detik → ±0,8 detik (request pertama) / ±0,12 detik (hangat).

## Skema database (MySQL `test_report_marketplace`)

13 tabel domain: `shops`, `marketplace_accounts`, `import_periods`, `import_files`,
`import_jobs`, `import_staging_rows`, `import_errors`, `sales_orders`,
`sales_order_items`, `sales_order_events`, `sales_returns`, `sales_return_items`,
`product_marketplace_mappings`, ditambah pendukung: `users`, `activity_logs`,
`transaction_financials`, `tax_configurations`, `settlement_entries`, `settings`,
`jobs`, `failed_jobs`, `cache`, `sessions`.

Migrasi: `database/migrations/2026_01_01_000001..000007_*.php` + `2026_12_28_000008_add_storage_lifecycle_to_import_files.php` (kolom lifecycle storage + backfill versi aktif per kunci alami; pemindahan fisik file lama lewat `imports:organize-storage`) + `2026_12_28_000009_add_partition_routing_and_archive_tables.php` (kolom `partition_year/month` + backfill dari tanggal/relasi lama, tabel `*_archive` per entitas tanpa FK ke tabel panas, registry `archive_year_runs`, dan `import_files.archived_at`) + `2026_12_28_000010_add_bigdata_performance_indexes.php` (kolom `import_staging_rows.order_no` + backfill dari `normalized_json`, covering index pola laporan di `sales_orders`/`sales_returns`, index item per file asal, dan index history file).
Seeder: `ShopMarketplaceSeeder` (toko/akun dari config, idempoten), `UserSeeder`.

## Pengujian

```sh
php artisan test            # atau: vendor/phpunit/phpunit/phpunit --configuration phpunit.xml
```

Test memakai SQLite in-memory (`phpunit.xml`) sehingga tidak menyentuh MySQL.
Cakupan: normalisasi nilai & header, fingerprint & prioritas status, pipeline
Order.all + upload ulang, Cancel/Failed Delivery/Return, reporting (ringkasan,
customer, rekap file), akses tanpa login & role, mapping produk & pajak, antrean database,
halaman & ekspor, parameter import, filter marketplace & rentang tanggal,
perbandingan periode, ETA progress.

## Pengujian & optimasi (PHASE 9)

### Hasil tes otomatis

- **159 tes, 1471 assertion — OK** (±47 detik), PHPUnit 11.5 / PHP 8.4 (runtime uji
  sandbox), SQLite in-memory. Di XAMPP (PHP 8.2) perintahnya sama: `php artisan test`.
- Berkas tes & fokusnya:

| Berkas | Fokus |
|---|---|
| `tests/Unit/ValueNormalizerTest.php` | angka Indonesia/US, tanggal Indonesia, serial Excel, kosong/rusak |
| `tests/Unit/HeaderMatcherTest.php` | pencocokan header longgar + alias + header di baris judul |
| `tests/Unit/FingerprintStatusTest.php` | fingerprint identitas baris + prioritas status |
| `tests/Feature/ImportOrderAllTest.php` | pipeline Order.all 15 kolom, upload ulang idempoten (baru/diperbarui/tidak berubah), tidak menghapus data lama, baris identik, error per baris → `partial`, header salah, ekstensi, duplikat SHA-256, toko/periode salah, jenis file tidak cocok, CSV, upload HTTP JSON, + skenario DB lama tanpa `tax_configurations` (gagal rapi tanpa FK kaskade → migrasi upgrade → upload ulang pulih) |
| `tests/Feature/ImportStorageLifecycleTest.php` | lifecycle storage Fase 1: file sukses masuk `active` berdasarkan periode, upload ulang memindahkan versi lama ke `history` dengan `superseded_by_id`, file gagal masuk `history/failed` tanpa menggantikan aktif, file `partial` tetap aktif, badge Aktif/History di UI, serta perintah `imports:organize-storage` (`--dry-run` tidak mengubah apa pun, run nyata memindahkan file lama) |
| `tests/Feature/ImportArchiveYearTest.php` | partition & arsip Fase 2: partition pesanan/item/keuangan mengikuti `order_created_at` (termasuk pesanan November dalam file periode Oktober), return mengikuti bulan pesanan, `imports:archive-year` menyalin snapshot ke `*_archive` dengan count & checksum yang sama saat dijalankan ulang (idempoten, tanpa duplikat dan tanpa menghapus data panas), return lintas tahun tetap diarsipkan pada tahun pesanannya, serta mode `--dry-run` perintah tidak menyalin apa pun |
| `tests/Unit/SpreadsheetReaderStreamingTest.php` | pembaca XLSX streaming Fase 3: shared strings, angka, serial tanggal, boolean, baris kosong di tengah, sel sparse, karakter khusus XML, dan batas jumlah baris (`rows(limit)`) untuk validasi header |
| `tests/Feature/ImportWorkerAutostartTest.php` | self-healing worker antrean: `import:work` singleton (flock `storage/framework/import-worker.lock` — keluar bila sudah ada yang hidup) + endpoint progress menyalakan ulang worker otomatis, agar komputer yang servernya dimulai tanpa `serve.bat` tidak macet di "Menunggu antrean worker..." |
| `tests/Feature/DataTablesUiTest.php` | layout memuat aset DataTables (core + Bootstrap 5 + `datatables.js`) dengan hook `table-mkt`, dan daftar Hasil Parsing tanpa paginasi server (`pagination-mkt`/`partials.pagination` sudah dihapus) |
| `tests/Feature/TaxConfigUpgradeTest.php` | migrasi `000007` idempoten: membuat `tax_configurations`/`transaction_financials` bila hilang, menambah kolom `tax_configuration_id`/`source` pada `transaction_financials` versi lama, aman dijalankan berulang |
| `tests/Feature/ImportSupportingFilesTest.php` | Cancel hanya melengkapi pesanan (tidak membuat transaksi), prioritas cancel, Failed Delivery + kompensasi, Return terpisah & multi-return per pesanan, urutan file salah, upload ulang pendukung  + sniff isi file (magic bytes) sehingga file return ekstensi `.xls` berisi XLSX/CSV/HTML tetap terbaca — bukan gagal "not recognised as an OLE file" |
| `tests/Feature/ReportingTest.php` | ringkasan status internal, filter toko & rentang tanggal, tren 12 bulan, status, produk, customer, rekap per customer (paginasi/sort/cari/detail), rekap per file, ekspor Excel/CSV |
| `tests/Feature/RecapFileDeleteTest.php` | **Hapus Periode** di Rekap Per File: satu periode utuh (Order.all + Cancel + Return) terhapus bersih termasuk pesanan yang sempat disentuh file pendukung, periode/toko lain aman, tombol tampil untuk Admin Operasional dan Staff terlarang (403). Penghapusan satu file dari Hasil Parsing: pesanan eksklusif ikut hilang, pesanan bersama dipertahankan + subtotal terhitung ulang, hapus Return menghitung ulang refund, hapus Cancel mengembalikan status |
| `tests/Feature/ImportShowBackToRecapTest.php` | link **Kembali ke Rekap Per File** (`page-back`, disamakan dengan halaman Detail Rekap File) di halaman detail Hasil Parsing selalu tampil di semua status file (completed/processing/queued/failed) dan mengarah ke rekap periode file tersebut dengan konteks tahun/bulan/toko/marketplace |
| `tests/Feature/FileStatsOrderNoTest.php` | statistik per file dari kolom `staging.order_no` (migrasi `000010`): baris duplikat satu pesanan dihitung sekali, pesanan bersama dua file terhitung di keduanya, baris `pending`/nomor tak dikenal diabaikan, dan `normalized_json` kosong tetap terbaca lewat kolom |
| `tests/Feature/ReportingFiltersAndComparisonTest.php` | **baru**: filter marketplace di semua laporan (order, item, return, file, customer), sanitasi parameter marketplace, rentang tanggal `from`/`to`, ringkasan & tren pembanding (bulan/tahun/rentang), halaman dengan filter baru, ETA progress |
| `tests/Feature/CustomerRecapDesignTest.php` | **baru**: halaman Rekap Customer sesuai desain (judul, filter, 5 kartu, 13 kolom, footer DataTables kustom), kolom mayoritas provinsi/pengiriman/pembayaran per customer, filter level order provinsi/metode, kompatibilitas `year`/`month`, kartu ringkasan dihitung dari data |
| `tests/Feature/AuthAndPagesTest.php` | tanpa login semua halaman terbuka (pengguna lokal tidak disimpan), rute `/login` & `/logout` sudah 404, topbar tanpa tombol Keluar, upload/pengaturan tercatat atas nama "Miftahul Anam", mode `sso` menolak akses, user nonaktif ditolak, matriks hak akses 3 role, hash password tidak bocor ke HTML, header keamanan, halaman Pengaturan |
| `tests/Feature/ProductMappingAndTaxTest.php` | mapping pending → matched → rejected, upload ulang tidak menimpa mapping, filter/cari mapping, adapter default nonaktif, fondasi pajak tanpa tarif hard-code, validasi konfigurasi pajak, halaman laporan pajak & log aktivitas |
| `tests/Feature/AsyncImportAndPagesTest.php` | antrean database menunda proses sampai worker jalan, progress JSON nyata, chunk kecil → banyak job, job gagal tercatat, halaman detail/error/export, daftar & detail transaksi JSON + export, hapus data file beserta transaksinya dan boleh saat masih antre/diproses, semua halaman utama render |
| `tests/Feature/SettingsParamsTest.php` | parameter import (chunk/worker/catatan) tersimpan & tervalidasi, setting chunk dipakai saat import, tombol hapus dengan konfirmasi tanpa inline JS, modal mapping |
| `tests/Feature/ButtonIconsAndShopBootstrapTest.php` | ikon `<svg>` berukuran default 1em + CSS `.btn svg` (16px) / `.btn-sm svg` (14px) / `.month-dot svg` (13px) sehingga tombol tidak membesar, toko dari config terisi otomatis saat tabel `shops` kosong (form Upload, filter laporan, Pengaturan), toko yang sudah ada tidak ditimpa, seeder toko idempoten, sidebar grup "Rekap Data Per File" / "Rekap Data Per CS" dipisah per toko (anak berikon file/users: Rekap Data Bertamed/Saimed & Rekap CS Bertamed/Saimed) dengan tombol buka/tutup submenu (`data-nav-toggle` + `aria-expanded` + chevron, `.app-nav-sub`/`.is-open`, label induk anti-turun-baris via `.nav-txt` nowrap), **sidebar desktop bisa ditutup** (toggle `data-sidebar-collapse` + persistensi `localStorage`; saat tertutup `--mkt-sidebar-w` 78px, nav jadi ikon + `title`, dan logo utama berganti ke `assets/img/logo-icon.png`), nama toko "Saimed"  + `test_tabel_tanpa_overflow_horizontal` (`.table-wrap` tanpa `overflow-x`, sel/header `overflow-wrap: anywhere`, `transactions.js` tanpa `table-responsive`) |
| `tests/Feature/UploadProgressModalTest.php` | halaman Upload memuat `import.js` + SweetAlert2 **tanpa box progress di halaman**, modal `Mengunggah...` berisi progress bar (teks status, `progress-mkt`, persentase), progress nyata dari `xhr.upload.onprogress` / `xhr.upload.onload` (indeterminate saat validasi & antrean), `setProgress` hanya menyentuh elemen modal, + gaya CSS `.swal2-popup .progress-mkt` |
| `tests/Feature/RecapFileLayoutAndFaviconTest.php` | urutan section `/rekap-file` (Daftar Periode Upload → kartu statistik 5 status → Rekap File Periode), carousel Daftar Periode Upload (track scroll horizontal tampil 5 kartu + tombol ‹ › `monthsPrev`/`monthsNext` di app.js sejajar kartu via `flex: 1 1 0`, auto-scroll ke bulan aktif, dropdown "Pilih Tahun Periode" tahun sekarang ±3, pill tahun dihapus), favicon `assets/img/favicon.png` berupa logo PNG valid, + sidebar tanpa tab "Upload File" & tombol "Upload File Sekarang" membawa `period_start`/`period_end`/`shop` sehingga halaman upload otomatis memilih toko + periode (Bertamed – Oktober 2026), + tabel **Rekap File Periode** sesuai desain (No./Nama File/Jenis File/Tanggal Upload/Total Data/Total Pesanan/Total Item/Total Nilai/Status Parsing/Aksi dengan baris footer Total, statistik per file dari baris staging applied, tombol unduh file asli via route `imports.download`), + tombol **History** per baris (endpoint `/rekap-file/history/{file}` mengembalikan tabel riwayat upload dengan 10 kolom yang sama, baris aktif `table-active`), + label satuan "pesanan" pada angka kartu bulan dan kolom Total Pesanan rata kanan agar angka kartu bulan tidak disalahartikan pengguna |

- Pemeriksaan manual yang tercakup tes: **upload ulang** (tidak duplikat, update,
  tambah baru, tidak hapus yang hilang), **duplikat file** (hash SHA-256 sama
  ditolak), **file invalid** (ekstensi/header/jenis/periode), **mapping**,
  **rekap per file/customer**, **hak akses role** (staff tidak bisa upload/ubah).

### Benchmark 7.500 baris (dataset sintetis, SQLite, antrean `sync`)

Skenario: 5.000 pesanan × 1–2 item = **7.500 baris Order.all**; upload ulang
berisi revisi harga seluruh produk (+Rp2.000) dan 200 pesanan baru = 7.800 baris.

| Tahap | Sebelum optimasi | Sesudah optimasi | Selisih |
|---|---|---|---|
| Import pertama (7.500 baris, 15 chunk) | 74,27 dtk | **56,99 dtk** | −23% |
| Upload ulang (7.800 baris: 200 baru, 7.600 diperbarui) | 96,09 dtk | **73,09 dtk** | −24% |
| Memori puncak | 46 MB | 44 MB | — |
| `SalesReportService::summary()` (5.200 pesanan) | 6 ms | 4 ms | — |

Hasil tetap identik: `completed`, 7.500/7.500 baris berhasil, 5.000 pesanan /
7.500 item; setelah upload ulang 5.200 pesanan / 7.800 item, tanpa duplikat.

Waktu render halaman setelah 5.200 pesanan (SQLite, 1 proses):

| Halaman | Waktu | Query |
|---|---|---|
| `/` (Dashboard) | 127 ms | 23 |
| `/dashboard-transaksi` | 48 ms | 20 |
| `/transaksi` | 35 ms | 9 |
| `/rekap-file` | 59 ms | 21 |
| `/rekap-customer` | 28 ms | 8 |
| `/mapping-produk` | 11 ms | 9 |
| `/laporan-pajak` | 20 ms | 9 |
| `/log-aktivitas` | 8 ms | 4 |

**Optimasi yang diterapkan (PHASE 9):**

1. `RowApplier::beginChunk()` memindai seluruh pesanan & produk unik satu chunk
   dengan satu query `WHERE ... IN (...)` (dipecah per 500) alih-alih satu query
   per baris; pesanan baru diingat di cache chunk sehingga beberapa baris item
   untuk pesanan yang sama memakai objek yang sama.
2. `ProductMappingService::beginBatch()/endBatch()` — produk baru hasil
   `discover()` dikumpulkan lalu ditulis dengan `insertOrIgnore` massal (per 200)
   di akhir chunk, bukan satu insert per baris.
3. `FinanceService` membaca Σ item & Σ refund lewat agregat SQL (bukan memuat
   relasi) dan meng-cache konfigurasi pajak aktif selama satu chunk
   (`beginBatch()/endBatch()`), sehingga tidak ada query berulang per baris.
4. `ProcessImportChunk` memperbarui status staging `applied` secara massal per
   200 baris (`whereIn(...)->update(...)`), bukan satu UPDATE per baris.
5. Progress kini menyertakan **`eta_seconds`** (dihitung dari laju nyata
   `processed_rows / waktu berjalan`) dan ditampilkan di halaman detail import.
6. Halaman **Detail Rekap File** (`RecapFileController::transactions()`): daftar
   transaksi kini diambil lewat query builder (stdClass, bukan hidrasi model
   Eloquent) dengan hanya kolom yang ditampilkan view; item tidak lagi
   di-eager-load seluruhnya — view hanya butuh item pertama + jumlah item
   ("+n item lain"), jadi keduanya diambil lewat agregat `COUNT(*)`/`MIN(id)`
   per chunk 1.000 pesanan; tanggal diformat dengan operasi string (nama bulan
   tetap mengikuti locale aplikasi); filter marketplace memakai daftar id akun
   (`whereIn`) alih-alih `whereHas` berkorelasi. Migrasi `000011` menambah
   covering index `(shop_id, order_created_at, shipping_option)`,
   `(shop_id, order_created_at, payment_method)`, dan `(shop_id, order_created_at)`
   untuk query opsi filter + urutan terbaru. Benchmark dataset sintetis
   240.000 pesanan (±360.000 item, SQLite): halaman Detail ±2,0 dtk → **±0,4 dtk**
   dengan bytes respons identik.
7. Fungsi **hapus** (`ImportFileDeleter` & `ImportPeriodDeleter`): ditulis ulang
   set-based. Cara lama memutar query per pesanan (`find` + 2× `SUM` + `save` +
   `FinanceService::sync()` per pesanan, plus satu query event per pesanan saat
   mengembalikan status file pendukung, dan Hapus Periode memanggil deleter
   per file berurutan). Kini: penghapusan per batch 5.000 baris
   (`ChunkedDeletes`), pengembalian status pendukung dengan satu query join +
   `UPDATE ... CASE`, dan hitung ulang pesanan bertahan dengan agregat
   terkelompok + `FinanceService::syncMany()`; Hapus Periode beroperasi atas
   seluruh file periode sekaligus (bukan per file). Semantik penghapusan tidak
   berubah (pesanan eksklusif, item terakhir disentuh, pengembalian status
   Cancel/Failed, sapuan partition, pesan counts). Benchmark SQLite
   (10.500 pesanan, sandbox): hapus periode 12,0 → **0,96 dtk**, hapus file
   Cancel 4,2 → **0,27 dtk**, hapus file Order.all 7,9 → **1,85 dtk**.

**Catatan kinerja di MySQL (dependensi lingkungan):** benchmark di atas berjalan
di SQLite dalam sandbox tanpa MySQL, sehingga `EXPLAIN` MySQL belum dapat diukur.
Indeks yang relevan sudah tersedia: `sales_orders` (unique `shop_id +
marketplace_account_id + marketplace_order_no`; idx `order_created_at+status`,
`status+order_created_at`, `buyer_username+order_created_at`, `tracking_no`),
`sales_order_items` (unique `sales_order_id+source_line_key`; idx `sku`,
`product_name`), `sales_returns` (unique + idx `order_created_at`,
`marketplace_order_no`), `import_staging_rows` (`import_file_id+chunk_index`,
`import_file_id+status`), `import_files` (hash idx, periode+status),
`import_errors` (`import_file_id+severity`). Di MySQL produksi, jalankan
`EXPLAIN` untuk query `summary()/monthlyTrend()` setelah data nyata masuk; bila
diperlukan, tambahkan indeks komposit `(shop_id, order_created_at, status)`.

### Keamanan yang diverifikasi

- Login lokal dihapus sementara (menunggu SSO): tidak ada rute `/login`/`/logout`;
  middleware `UseLocalUser` memasang pengguna lokal sementara "Miftahul Anam"
  (Super Admin) hanya saat `auth.mode = 'none'`. Rute internal tetap memakai
  middleware `role`; hak kelola (upload, hapus, mapping, pengaturan) dibatasi
  per role (diuji di `AuthAndPagesTest`).
- CSRF aktif untuk seluruh form; AJAX memakai header `X-CSRF-TOKEN`
  (`window.mktFetch`) dan `Accept: application/json`.
- Validasi server-side untuk upload (ekstensi, ukuran, header, jenis file, toko,
  periode, duplikat SHA-256, kecocokan prefix jenis file) dan semua input filter.
- File disimpan di disk `local` (`storage/app/private`), nama file acak +
  nama standar; nama asli hanya metadata.
- Data pengguna tetap siap untuk SSO: password di-hash (`Hash::make`), hash tidak
  pernah ditampilkan di HTML/log; route `settings.users.*` + tabel `users`
  tetap ada untuk pemetaan role (bagian UI-nya dihapus dari halaman Pengaturan).
- Header keamanan (CSP `script-src 'self'` tanpa inline script, X-Frame-Options,
  X-Content-Type-Options, Referrer-Policy) dipasang middleware `SecurityHeaders`.
- Semua query memakai query builder/Eloquent dengan binding parameter; input
  pencarian di-escape (`addcslashes`), parameter filter divalidasi whitelist.
- Import memakai transaksi DB per baris + per flush; error baris tidak
  menggagalkan baris valid; audit log mencatat upload, hasil import, mapping,
  perubahan data, ekspor (dan login/logout setelah SSO aktif).

## Asumsi & dependensi yang perlu dikonfirmasi

- **Header Excel Shopee** mengikuti 15 kolom Order.all pada spesifikasi; nama
  header dicocokkan tanpa beda huruf besar/kecil/spasi/tanda baca dan dapat diberi
  alias di `config/marketplace.php` (bagian `file_types.*.headers`) bila versi
  ekspor Shopee berbeda. Kolom tambahan dicatat, tidak menggagalkan import.
- **Format angka & tanggal**: menerima format Indonesia (`50.000`, `50.000,25`)
  dan US (`50,000.25`), nama bulan Indonesia (`1 Okt 2026`), serta tanggal serial Excel.
  Sel numerik kosong dianggap `0.00`.
- **Produk website**: struktur database master produk belum tersedia → mapping
  menyimpan `website_product_id` sebagai referensi sementara tanpa foreign key;
  adapter default `NullWebsiteProductAdapter` (pencarian mengembalikan "belum terhubung").
- **Pajak**: tarif default `0.0` dan `tax_payable` = `null` sampai konfigurasi pajak
  diisi di Pengaturan; dasar pengenaan default `net_amount`.
- **Biaya marketplace/administrasi** (`marketplace_fee`, `admin_fee`) bernilai `null`
  sampai data penyelesaian (settlement) tersedia.
- `cancelled_at` / `failed_delivery_at` memakai waktu dari file, fallback ke
  `order_created_at` bila kolom waktu tidak ada di file pendukung.
- `sales_orders` menyimpan status `processing` untuk pesanan Order.all tanpa
  `Waktu Pesanan Selesai`.

## Struktur penting

```
app/Imports/              OrdersImport, CancelledImport, FailedDeliveryImport, ReturnsImport
app/Services/Import/      ImportService, ImportStorageService (path periode staging/active/history/failed), ImportFileValidator, SpreadsheetReader (streaming XLSX Fase 3), ValueNormalizer, HeaderMatcher, Fingerprint
app/Services/Transaction/ RowApplier, StatusResolver, FinanceService
app/Services/Archive/     ArchiveYearService (snapshot tahunan count+checksum ke tabel *_archive)
app/Services/Reporting/   ReportFilter, SalesReportService, CustomerReportService, FileRecapService, ExcelExporter
app/Services/ProductMapping/ ProductMappingService, WebsiteProductAdapter, NullWebsiteProductAdapter
app/Jobs/                 ProcessImportFile, ProcessImportChunk, FinalizeImport
app/Console/Commands/     WorkImportQueue (import:work), OrganizeImportStorage (imports:organize-storage), ArchiveImportYear (imports:archive-year)
app/Http/Middleware/      SecurityHeaders, EnsureRole (role), UseLocalUser (pengguna lokal sementara, mode auth 'none')
config/marketplace.php    brand, auth (mode none/sso), toko, jenis file, header, status, pajak, import
```

## Status login / SSO

- **Sekarang:** login lokal sudah dihapus. `LoginController`, view `auth/login`,
  rute `GET/POST /login`, `POST /logout`, dan redirect guest (`redirectGuestsTo`)
  tidak ada lagi. Semua halaman bisa langsung dibuka; topbar menampilkan
  "Miftahul Anam — Super Admin" dengan keterangan "Login dinonaktifkan sementara —
  menunggu SSO" (tanpa tombol Keluar).
- **Yang dipertahankan untuk SSO:** tabel `users` + `UserSeeder`, model `User`
  (role `super_admin` / `admin_operational` / `staff`), middleware `EnsureRole`
  (`role:...` per rute), `ActivityLogger` (mencatat `user_name` "Miftahul Anam"
  saat tanpa pengguna), kolom `uploaded_by`/`mapped_by`, serta route
  `settings.users.*` (halaman Pengguna & Role sudah dihapus dari Pengaturan).
- **Cara mengaktifkan SSO nanti:** set `AUTH_MODE=sso` (atau ubah
  `config/marketplace.php` → `auth.mode`), pasang guard/middleware SSO yang
  memanggil `Auth::login($user)` untuk pengguna hasil pemetaan SSO, lalu
  `UseLocalUser` otomatis berhenti memasang pengguna lokal. Tidak ada kode lain
  yang perlu diubah karena view, controller, dan audit log sudah membaca
  `auth()->user()`.
