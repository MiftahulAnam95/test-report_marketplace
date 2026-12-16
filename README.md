# Marketplace Sales Management System

Aplikasi manajemen penjualan marketplace (Shopee) berbasis **Laravel 12 + MySQL**
untuk dua toko (**Bertamed** dan **Siamed**) yang mengolah file ekspor Shopee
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
`test_report_marketplace`, menjalankan migrasi. Setelah itu buat akun awal:

```bat
php artisan db:seed --force
serve.bat
```

`serve.bat` → `serve.php` menyalakan server di `http://127.0.0.1:8000` dan
menjalankan worker antrean (`php artisan import:work`) di latar belakang.

### Linux / macOS

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --force
php artisan db:seed --force
php artisan serve & php artisan import:work
```

Akun awal (dapat diubah lewat variabel `SEED_*` di `.env`, **ganti sebelum produksi**):
`admin@example.com / admin123` (Super Admin), `operator@example.com / operator123`
(Admin Operasional), `staff@example.com / staff123` (Staff).

## Modul

| Menu | Fungsi |
|---|---|
| Dashboard | Ringkasan total transaksi, pesanan, produk terjual, omzet, berhasil/cancel/failed/return/refund/% sukses; filter toko/tanggal/bulan/tahun; grafik tren penjualan, jumlah transaksi, status, produk, customer, perbandingan periode. |
| Upload File | Unggah 4 jenis file Shopee: `order_all`, `order_cancelled`, `order_failed_delivery`, `order_return`. Wajib pilih Toko, Marketplace, Periode, Jenis file. |
| Hasil Parsing | Daftar semua file + progress nyata (polling), detail per baris, daftar error yang dapat diunduh (CSV), hapus record (transaksi tidak ikut terhapus). |
| Dashboard Transaksi | Visualisasi transaksi dari agregasi SQL (status, tren, toko). |
| Transaksi | Daftar transaksi server-side (cari, filter, sort, paginasi), detail JSON modal, ekspor Excel. |
| Rekap per File | Kartu 12 bulan (jumlah transaksi, jumlah file, status upload), daftar file bulan terpilih, tombol unduh rekap Excel, filter toko & marketplace. |
| Rekap per Customer | Per `Username (Pembeli)`: jumlah pesanan, produk, subtotal, berhasil, cancel, return, refund, periode pembelian terakhir; cari, sort, paginasi, detail. |
| Mapping Produk | Produk hasil import (nama, SKU, variasi) → `website_product_id`; status Pending/Matched/Rejected; adapter master produk website (siap dihubungkan). |
| Laporan Pajak | Fondasi 10 komponen: nilai penjualan, diskon, pembatalan, pengembalian dana, biaya marketplace, biaya administrasi, kompensasi, nilai bersih, DPP, pajak terutang. Tarif **tidak di-hard-code**; diatur di Pengaturan. |
| Log Aktivitas | Audit: login/logout, upload/re-upload, import selesai/gagal, mapping, perubahan data, ekspor. |
| Pengaturan | Toko & akun marketplace, parameter import (chunk, worker, catatan), pengguna & role, konfigurasi pajak, status integrasi. |

## Peran & hak akses

- **Super Admin** — semua termasuk kelola pengguna.
- **Admin Operasional** — upload, hapus record import, mapping produk, kelola pajak & parameter import.
- **Staff** — lihat dashboard, hasil parsing, transaksi, rekap, laporan; tidak dapat upload/mengubah data.

## Mesin Import

Pipeline: `ImportService::store` (validasi) → simpan file dengan nama standar
`{prefix}_{YYYYMMDD}_{YYYYMMDD}.{ext}` di `storage/app/private/imports/YYYY/MM/`
→ job `ProcessImportFile` (baca header, staging per chunk) → `ProcessImportChunk`
(upsert transaksi per chunk 500 baris, dapat diatur) → `FinalizeImport`.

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

## Skema database (MySQL `test_report_marketplace`)

13 tabel domain: `shops`, `marketplace_accounts`, `import_periods`, `import_files`,
`import_jobs`, `import_staging_rows`, `import_errors`, `sales_orders`,
`sales_order_items`, `sales_order_events`, `sales_returns`, `sales_return_items`,
`product_marketplace_mappings`, ditambah pendukung: `users`, `activity_logs`,
`transaction_financials`, `tax_configurations`, `settlement_entries`, `settings`,
`jobs`, `failed_jobs`, `cache`, `sessions`.

Migrasi: `database/migrations/2026_01_01_000001..000006_*.php`.
Seeder: `ShopMarketplaceSeeder` (toko/akun dari config, idempoten), `UserSeeder`.

## Pengujian

```sh
php artisan test            # atau: vendor/phpunit/phpunit/phpunit --configuration phpunit.xml
```

Test memakai SQLite in-memory (`phpunit.xml`) sehingga tidak menyentuh MySQL.
Cakupan: normalisasi nilai & header, fingerprint & prioritas status, pipeline
Order.all + upload ulang, Cancel/Failed Delivery/Return, reporting (ringkasan,
customer, rekap file), auth & role, mapping produk & pajak, antrean database,
halaman & ekspor, parameter import.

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
app/Services/Import/      ImportService, ImportFileValidator, SpreadsheetReader, ValueNormalizer, HeaderMatcher, Fingerprint
app/Services/Transaction/ RowApplier, StatusResolver, FinanceService
app/Services/Reporting/   ReportFilter, SalesReportService, CustomerReportService, FileRecapService, ExcelExporter
app/Services/ProductMapping/ ProductMappingService, WebsiteProductAdapter, NullWebsiteProductAdapter
app/Jobs/                 ProcessImportFile, ProcessImportChunk, FinalizeImport
app/Console/Commands/     WorkImportQueue (import:work)
config/marketplace.php    brand, toko, jenis file, header, status, pajak, import
```
