# Upload Center — Laravel 12

Fitur Upload Center dipindahkan ke **Laravel 12** mengikuti struktur dan konvensi
proyek [`saimed-digital-link-hub`](https://github.com/MiftahulAnam95/saimed-digital-link-hub):
`bootstrap/app.php` bergaya Laravel 12, `routes/web.php` dengan dispatch `?page=`/`?action=`,
helper di `app/Support`, logika di `app/Services`, dan view Blade/`resources/views`.

Semua perilaku V5 dipertahankan: upload 100 MB, parsing XLSX/CSV per row, progress
NDJSON real-time, tabel hasil lengkap (Berhasil/Gagal), log TXT dan halaman health
PhpSpreadsheet, dengan **MySQL** (database `test_report_marketplace`) sebagai penyimpan
riwayat upload, ringkasan attempt, dan detail setiap row.

## Kebutuhan

- PHP **8.2+** dan Composer 2.
- **MySQL/MariaDB** (XAMPP: `Start` MySQL di XAMPP Control Panel) dan ekstensi `pdo_mysql`.
- Ekstensi wajib Laravel: `openssl`, `mbstring`, `xml`, `tokenizer`, `ctype`, `fileinfo`, `dom`, `json`.
- Untuk XLSX (PhpSpreadsheet): `zip`, `gd`, `simplexml`, `xmlreader`, `xmlwriter`, `iconv`, `zlib`.
  `composer check-platform-reqs --no-dev` membantu memverifikasi.
- `storage/` dan `bootstrap/cache/` harus dapat ditulis proses PHP.
- Document root web server **wajib** `public/`, bukan root proyek (`.env`, `storage/` dan
  `vendor/` tidak boleh dapat diakses dari web).

## Instalasi

```sh
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate          # buat 7 tabel skema produksi (lihat 'Skema database')
php artisan serve            # http://127.0.0.1:8000
```

Database `test_report_marketplace` dibuat otomatis oleh `setup.bat`/`php serve.php`.
Untuk membuat manual di phpMyAdmin:

```sql
CREATE DATABASE test_report_marketplace CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Pada clone baru, **`php artisan serve` saja tidak cukup**: `APP_KEY` belum ada sehingga
muncul `No application encryption key has been specified`. Gunakan `php serve.php`
(membuat `.env` + `APP_KEY` otomatis) atau jalankan `php artisan key:generate` lebih dulu.

`composer.lock` memuat 83 paket produksi + 33 paket dev (versi terkunci, termasuk
PhpSpreadsheet 5.12.0 dan `phpunit/phpunit` 11.5.58). Folder `vendor/` **tidak** disertakan
di repositori (lihat `.gitignore`); `composer install` wajib dijalankan sekali sebelum
aplikasi bisa boot, karena perintah itu yang membuat autoloader dan `vendor/bin/*`.

### Windows / XAMPP

Cara tercepat — satu perintah, semua disiapkan otomatis:

```bat
serve.bat
```

`serve.bat` → `serve.php` akan: cek PHP 8.2+, jalankan `tools/setup.php` bila `vendor/`
belum ada, membuat `.env` + `APP_KEY` bila belum ada, lalu menyalakan server di
`http://127.0.0.1:8000`. Port lain: `serve.bat 8080`.

**Jangan** menjalankan `php artisan serve` langsung pada clone baru: `artisan serve` tidak
membuat `APP_KEY`, sehingga halaman akan gagal dengan
`No application encryption key has been specified`. Kalau tetap ingin memakai `artisan`
langsung, jalankan dulu `php tools\bootstrap-app.php` (atau
`copy .env.example .env` + `php artisan key:generate`).

Pilihan lain:

```bat
setup.bat
php artisan serve
```

`setup.bat` hanyalah pembungkus tipis; seluruh logika ada di **`tools/setup.php`**
(padanan lintas platform, bisa dipanggil langsung):

```bat
php tools\setup.php
php artisan serve
```

Urutan yang dijalankan `tools/setup.php`:

1. `tools/check-env.php` — cek PHP 8.2+, 17 ekstensi wajib (`zip`, `gd`, `fileinfo`, …),
   folder `storage/` + `bootstrap/cache/` writable, dan batas upload `php.ini`.
2. Cari Composer: `composer` di PATH → `composer.phar` lokal → unduh otomatis ke
   `tools/composer.phar` (getcomposer.org, lalu mirror GitHub bila diblokir).
3. `composer install --no-interaction --no-scripts` → membuat `vendor/` dan `vendor/autoload.php`,
   lalu `artisan package:discover` dijalankan terpisah (opsional; kalau gagal, cache manifest
   dihapus dan Laravel membuatnya sendiri saat pertama dijalankan).
   `--no-scripts` dipakai agar hook `package:discover` tidak berjalan di dalam Composer, dan
   `optimize-autoloader` dimatikan di `composer.json` karena membuat Composer membaca ±5.850
   file vendor — di Windows dengan antivirus aktif langkah `Generating optimized autoload files`
   bisa menggantung menit-an. Composer sekarang berhenti di baris `Generating autoload files`
   (tanpa "optimized"), yang berjalan jauh lebih cepat.
4. Salin `.env.example` → `.env` (bila belum ada), `php artisan key:generate`, `config:clear`.
5. **Database**: samakan `.env` lama (`DB_CONNECTION=sqlite` → `mysql`, `DB_DATABASE` →
   `test_report_marketplace`; `DB_PASSWORD` tidak pernah ditimpa), buat database bila belum ada
   (butuh akun dengan izin `CREATE DATABASE`, default `root` tanpa password), lalu
   `php artisan migrate --force`.

Diagnosa saja, tanpa memasang apa pun:

```bat
php tools\check-env.php
```

Kesalahan umum:

| Pesan | Penyebab & solusi |
| --- | --- |
| `require(...\vendor/autoload.php): Failed to open stream` | `vendor/` belum dibuat. Jalankan **`php tools\setup.php`** (atau `composer install`) di folder proyek. |
| `setup.bat` berhenti setelah `[2/6]` tanpa pesan | Versi lama memanggil `composer` (yaitu `composer.bat`) tanpa `CALL`, sehingga batch ikut berhenti. Versi sekarang memakai `tools/setup.php`; `git pull` lalu ulangi. |
| `'composer' is not recognized` | Tidak masalah: `tools/setup.php` mengunduh Composer sendiri. Bila unduhan diblokir jaringan, simpan `composer.phar` ke `tools/composer.phar`. |
| `'php' is not recognized` | Tambahkan `C:\xampp\php` ke PATH, atau pakai `C:\xampp\php\php.exe tools\setup.php`. |
| `Class "ZipArchive" not found` (saat baca XLSX) | Aktifkan `extension=zip` (juga `fileinfo`, `gd`, `mbstring`, `openssl`) di `C:\xampp\php\php.ini`, lalu restart. Cek `php -m` atau `php tools\check-env.php`. |
| `No application encryption key has been specified` | `.env` belum ada atau `APP_KEY` kosong. Jalankan **`php tools\bootstrap-app.php`** (otomatis membuat `.env` + `APP_KEY`), lalu ulangi. Ini yang terjadi bila `php artisan serve` dijalankan pada clone baru tanpa `key:generate`. |
| Halaman tampil tanpa CSS/JS | Buka lewat `http://127.0.0.1:8000`, bukan `file://` atau path `htdocs` langsung. |
| `php -v` menampilkan PHP < 8.2 | XAMPP lama. Perbarui XAMPP karena Laravel 12 membutuhkan PHP 8.2+. |
| `package:discover` gagal setelah install | `composer install --no-scripts` lalu `php artisan package:discover`. Setup sudah memakai cara ini. |
| `SQLSTATE[HY000] [2002] Connection refused` saat buka aplikasi | MySQL belum jalan. Start MySQL di XAMPP Control Panel, lalu `php tools\setup.php` untuk membuat database + tabel. |
| `SQLSTATE[HY000] [1049] Unknown database 'test_report_marketplace'` | Database belum dibuat (mis. terhapus di phpMyAdmin). Jalankan `setup.bat` / `php tools\setup.php` — database dibuat ulang otomatis lalu tabelnya dibuat. Manual: buat database di phpMyAdmin lalu `php artisan migrate --force`. |
| Pesan "masih memakai skema testing lama" di `/api/health` | Database masih berskema uji (3 tabel). Jalankan `php tools\setup.php` atau `php artisan migrate:fresh --force` — database dibangun ulang ke 7 tabel produksi. |
| `could not find driver` / `pdo_mysql` hilang | Aktifkan `extension=pdo_mysql` di `php.ini`, restart, cek `php tools\check-env.php`. |
| Upload berhenti dengan pesan "Database belum siap" | Buka `/api/health` untuk melihat penyebabnya (server mati, database belum ada, atau migrasi belum dijalankan). |
| Berhenti/menggantung di `Generating optimized autoload files` | Pembuatan classmap optimal: Composer membaca ±5.850 file vendor, lambat di Windows + antivirus. `optimize-autoloader` kini `false`, jadi cukup `git pull` lalu ulangi `setup.bat` — Composer hanya menulis `Generating autoload files`. Bila sudah terlanjur macet: `Ctrl+C`, lalu `composer install --no-scripts --no-autoloader` dan `composer dump-autoload --no-scripts`. |
| Setup diam lama tanpa pesan baru | Bukan macet: sejak versi ini `tools/setup.php` mencetak `... masih berjalan (N detik)` setiap 15 detik tanpa keluaran. |
| Diagnosa menampilkan `(sqlite)` pada baris Database | `.env` lama sebelum fitur database. Versi terbaru `setup.bat`/`bootstrap-app.php` menyamakannya otomatis; atau ubah manual `DB_CONNECTION=mysql` dan `DB_DATABASE=test_report_marketplace`. |
| `upload_max_filesize 2M` / `post_max_size 8M` | Batas bawaan Herd/XAMPP. Edit `php.ini` yang ditampilkan `php tools\check-env.php` (mis. `C:\Users\...\herd\bin\php84\php.ini`) menjadi `100M`/`110M`, lalu restart. |

Jangan membuka proyek lewat `http://localhost/test-report_marketplace/public` bila
`mod_rewrite` belum aktif; untuk pengembangan gunakan `php artisan serve`. Untuk Apache
produksi, arahkan DocumentRoot ke `public/` (file `public/.htaccess` sudah disertakan).

Batas upload PHP (`php.ini`/`php -d`) perlu disesuaikan agar sama dengan batas aplikasi:

```sh
php -d upload_max_filesize=100M -d post_max_size=110M -d max_execution_time=600 -d memory_limit=512M artisan serve
```

Di XAMPP ubah langsung `C:\xampp\php\php.ini` (bukan hanya `-d` di command line) agar
`post_max_size` juga berlaku saat diakses lewat Apache:

```ini
upload_max_filesize = 100M
post_max_size = 110M
max_execution_time = 600
max_input_time = 600
memory_limit = 512M
```

Setelah mengubah `php.ini`, restart Apache/`php artisan serve`.

## Konfigurasi

Semua pengaturan Upload Center ada di `config/upload_center.php` dan dapat ditimpa `.env`:

| Variabel | Default | Keterangan |
| --- | --- | --- |
| `UPLOAD_MAX_BYTES` | `104857600` | Batas 100 MB per file |
| `UPLOAD_MAX_REQUEST_KB` | `112640` | Batas request (post_max_size) |
| `UPLOAD_ROW_LIMIT` | `250000` | Baris maksimum per sheet/CSV |
| `UPLOAD_COLUMN_LIMIT` | `1024` | Kolom maksimum |
| `UPLOAD_CELL_LIMIT` | `500000` | Batas posisi cell workbook XLSX |
| `UPLOAD_RESULT_PAGE_SIZE` | `250` | Row per halaman endpoint hasil |
| `UPLOAD_LOG_TAIL_LINES` | `200` | Baris log yang ditampilkan |
| `UPLOAD_XLSX_UNCOMPRESSED_LIMIT` | `134217728` | Batas ukuran XLSX setelah dibuka (anti zip-bomb) |

Daftar ekstensi yang diterima (`xlsx`, `xls`, `csv`, `txt`, `pdf`, `docx`, `doc`, `zip`,
`png`, `jpg`, `jpeg`, `webp`, `json`) dan ekstensi yang benar-benar di-parse (`xlsx`, `csv`)
diatur langsung di `config/upload_center.php`; ekstensi lain disimpan dengan status `SKIPPED`.

Hasil parsing disimpan ke **MySQL**. Sesi tetap memakai file karena hanya untuk token CSRF:
`SESSION_DRIVER=file`, `SESSION_ENCRYPT=true`, `CACHE_STORE=file`, `QUEUE_CONNECTION=sync`.

Konfigurasi database (`.env`):

| Variabel | Default | Keterangan |
| --- | --- | --- |
| `DB_CONNECTION` | `mysql` | Driver database |
| `DB_HOST` | `127.0.0.1` | Alamat MySQL (XAMPP lokal) |
| `DB_PORT` | `3306` | Port MySQL |
| `DB_DATABASE` | `test_report_marketplace` | Nama database |
| `DB_USERNAME` | `root` | User MySQL |
| `DB_PASSWORD` | (kosong) | Password MySQL XAMPP |

### Skema database (produksi)

Skema dirancang untuk **laporan bulanan** (7.000 row/bulan, 20 kolom → 7.000 baris `upload_rows`
+ ±140.000 baris `upload_row_values` per laporan). Semua tabel InnoDB `utf8mb4`.

| Tabel | Isi | Kunci / index |
| --- | --- | --- |
| `report_periods` | periode laporan bulanan: `year`, `month`, `label` ("November 2026") | `UNIQUE(year, month)` |
| `uploads` | satu baris per file: `upload_id` (hex 32), `period_id` → periode, `marketplace` (`bertamed`/`saimed`), `original_name`, `extension`, `size_bytes`, `checksum_sha256`, `storage_path`, `uploaded_by`, `status`, `latest_attempt`, ringkasan `total_rows`/`success_rows`/`failed_rows`, `reason`, `archived_at` | `UNIQUE(upload_id)`, `INDEX(created_at)`, `INDEX(status)`, `INDEX(period_id, status)`, `INDEX(marketplace, created_at)`, `INDEX(uploaded_by, created_at)` |
| `upload_attempts` | satu baris per percobaan parsing: `status`, `total`, `expected`, `success`, `failed`, `complete`, `reason`, `started_at`, `finished_at`, `duration_ms` | `UNIQUE(upload_id, attempt)` → `uploads(upload_id)` CASCADE |
| `upload_columns` | katalog kolom per `(upload_id, attempt, sheet, position)`: `name`, `normalized_name`, `inferred_type` (`integer`/`decimal`/`date`/`boolean`/`text`) | `UNIQUE(upload_id, attempt, sheet, position)`, `INDEX(upload_id, attempt, normalized_name)` |
| `upload_rows` | arsip tiap row apa adanya: `kind` (`success`/`failed`), `row_number`, `sheet`, `reason_code` (`EMPTY_ROW`, `COLUMN_MISMATCH`, …), `reason`, `headers` JSON, `values` JSON | `INDEX(upload_id, attempt, kind, row_number)` (pagination `/api/results`), `INDEX(upload_id, attempt, kind, reason_code)` |
| `upload_row_values` | proyeksi nilai tiap sel: `row_id` → `upload_rows`, `column_id` → `upload_columns`, `value_text`, `value_num DECIMAL(24,6)`, `value_date` | `INDEX(row_id)`, `INDEX(column_id)`, `INDEX(upload_id, attempt, column_id, value_num)` |
| `upload_events` | audit trail: `upload_id`, `attempt`, `level`, `event` (`PARSE_STARTED`, `PARSE_SUMMARY`, …), `message`, `context` JSON, `created_at` | `INDEX(upload_id, created_at)`, `INDEX(event, created_at)` |

**Cara kerjanya (hybrid):**
- `upload_rows.headers/values` tetap menyimpan isi file **apa adanya** (arsip/bukti) dan dipakai
  halaman detail hasil — jadi `/api/results` tidak berubah kontraknya.
- Untuk row **sukses**, tiap sel juga ditulis ke `upload_row_values` dalam bentuk yang bisa
  di-query: teks, angka (`1.234,56` → `1234.56`, locale `UPLOAD_NUMBER_LOCALE=id`), dan tanggal.
  Row gagal hanya diarsipkan di `upload_rows` (tidak diproyeksikan).
- Proyeksi dibatasi `UPLOAD_VALUE_PROJECTION_ROW_LIMIT` (default 50.000 row per upload); di atas
  itu hanya arsip JSON yang ditulis sehingga file raksasa tidak menghasilkan jutaan baris nilai.
- Penulisan batch 500 row (`RowBuffer`) dipecah otomatis bila satu batch melewati ±4 MB
  (aman terhadap `max_allowed_packet` MySQL 16 MB).

Rincian kolom, index, volume data, dan jalur upgrade ada di [`docs/database-design.md`](docs/database-design.md).

Contoh query rekap (atau lewat UI **Rekap per periode** / `GET /api/summary?column=Total%20Penjualan&year=2026`):

```sql
SELECT p.label AS periode, SUM(v.value_num) AS total
FROM upload_row_values v
JOIN upload_columns c ON c.id = v.column_id
JOIN uploads u ON u.upload_id = v.upload_id
JOIN report_periods p ON p.id = u.period_id
WHERE c.normalized_name = 'total penjualan'
  AND v.attempt = u.latest_attempt
  AND p.year = 2026
GROUP BY p.year, p.month, p.label
ORDER BY p.month;
```

**Upgrade dari skema testing lama.** Database lama (3 tabel tanpa `period_id`,
`upload_columns`, `upload_row_values`, `upload_events`) terdeteksi otomatis oleh
`tools/setup.php` / `serve.php` lalu dibangun ulang dengan `php artisan migrate:fresh`
(isinya hanya data uji). Manual: `php artisan migrate:fresh --force`. Database yang
terhapus (mis. di phpMyAdmin) dibuat ulang otomatis oleh `setup.bat` — atau:

```bat
php tools\setup.php
```

Setelah mengubah konfigurasi jalankan `php artisan config:clear`.

## Struktur

```
bootstrap/app.php                 bootstrap Laravel 12 + middleware keamanan
routes/web.php                    halaman, endpoint ?action= dan /api/*
app/Http/Controllers/
  UploadCenterController.php      dashboard, health, logs, download, results, reject
  UploadController.php            upload + parsing dengan streaming NDJSON
app/Services/
  UploadService.php               validasi, penyimpanan idempoten, retry tanpa duplikat
  ParseService.php                orkestrasi parsing, status SUCCESS/PARTIAL/FAILED/EMPTY/SKIPPED
  RowParser.php                   validasi header/row CSV & XLSX
  ResultStore.php                 metadata upload + attempt + kolom + detail row + nilai sel (MySQL)
  ReportQuery.php                 rekap SUM kolom per periode dari upload_row_values
  RowBuffer.php                   buffer INSERT batch 500 row
  DatabaseStatus.php              status koneksi database untuk /api/health
  UploadLog.php                   log TXT (200 baris terakhir di UI, unduh lengkap)
  ExcelStatus.php                 kesiapan PhpSpreadsheet dan ekstensi PHP
app/Support/helpers.php           helper view (h, asset_version, format_*)
resources/views/layouts/app.blade.php      sidebar + logo + menu
resources/views/upload-center.blade.php    halaman Dashboard
resources/views/pages/                     rekap-file, recap-customer, activity
public/.htaccess                  rewrite Apache + tolak berkas titik
public/assets/{css/app.css,css/layout.css,css/roboto.css,js/app.js,js/recap.js,img/logo.png,vendor/bootstrap/,vendor/fonts/roboto/}
storage/app/uploads/              file tersimpan (ID acak + ekstensi asli)
storage/logs/upload_log.txt       log operasional
database/migrations/              7 tabel skema produksi (lihat 'Skema database')
tools/lib/db.php                  helper koneksi + pembuatan database untuk skrip setup
```

### Halaman (sidebar)

Tampilan memakai sidebar dengan logo **Sistem Manajemen Transaksi Marketplace**, font
**Roboto** (`assets/css/roboto.css` + berkas `.woff2` di `assets/vendor/fonts/roboto/`,
tanpa request ke internet):

| Menu sidebar | URL | Isi |
| --- | --- | --- |
| Dashboard | `/` | Upload file (marketplace, periode, pengunggah), hasil parsing, riwayat, rekap per periode, log |
| Upload File | `/#uploadPanel` | Langsung ke form upload di Dashboard; link dari rekap mengisi periode & marketplace otomatis |
| Hasil Parsing | `/#resultPanel` | Langsung ke panel hasil upload di Dashboard |
| Rekap per File | `/rekap-file` (tab Semua / Bertamed / Saimed) | Halaman **Rekap per File (Periodik Bulanan)**: 4 kartu statistik (Total Transaksi, Success, Gagal, Total File), Daftar Periode Upload 12 kartu bulan (angka / "Belum Upload", panah tahun), tombol **Upload File Periode Baru**, panel rekap periode terpilih (daftar file + **Unduh Rekap (Excel)**; bila kosong tampil "Belum ada file yang diupload" + **Upload File Sekarang**) |
| Rekap per Customer | `/rekap-customer` (tab Semua / Bertamed / Saimed) | Rekap per nilai kolom `CS` (customer service): jumlah baris + opsional jumlah nominal |
| Log Aktivitas | `/log-aktivitas` | Log TXT + jejak audit `upload_events` |

Halaman Rekap per File memilih periode lewat query string, jadi tetap jalan tanpa
JavaScript: `?period=YYYY-MM`, `?year=YYYY`, `?marketplace=bertamed|saimed`, `?q=teks`
(cari nama file/pengunggah). Bila `period` tidak disebut, dipilih bulan terakhir yang
punya file pada tahun itu. Data kartu statistik berasal dari database (`uploads`):
Total Transaksi = jumlah `total_rows`, Success = `success_rows` (+%), Gagal = `failed_rows`
(+%), Total File = jumlah file pada periode & marketplace terpilih.
Tombol **Unduh Rekap (Excel)** mengunduh `/rekap-file/export?period=YYYY-MM[&marketplace=]`
sebagai `.xls` (tabel HTML yang dibuka Excel/LibreOffice, berisi ringkasan + daftar file).

URL lama per marketplace tetap ada: `/rekap-file/bertamed` = `/rekap-file?marketplace=bertamed`,
`/rekap-customer/saimed` = `/rekap-customer?marketplace=saimed`.

**Marketplace** dipilih saat upload (`<select>` di Dashboard) — nilainya disimpan di
`uploads.marketplace` (`bertamed` / `saimed`, daftar di `config/upload_center.php` → `marketplaces`).
Dua marketplace **boleh** punya laporan untuk bulan yang sama; peringatan `PERIOD_DUPLICATE`
hanya muncul bila file berbeda memakai periode sama **dalam marketplace yang sama**.

**Rekap Data Per Customer / CS** mengelompokkan data menurut nilai kolom `CS` di file
(nama kolom diatur lewat `UPLOAD_CS_COLUMN`, default `cs`), menghitung jumlah baris dan —
bila kolom nominal diisi — jumlah nominalnya. Kolom `CS` dan kolom nominal dicocokkan
setelah dinormalisasi (huruf kecil, spasi dirapatkan).

Aset baru: `public/assets/img/logo.png` (logo asli apa adanya — ikon + tulisan "Sistem Manajemen Transaksi Marketplace", dipakai utuh di sidebar), `favicon.png`/`favicon.ico`,
`public/assets/css/layout.css` (sidebar, topbar, kartu & panel halaman rekap), `public/assets/css/roboto.css`
(font Roboto lokal), `public/assets/js/recap.js` (pencarian file, tombol "Lihat hasil", halaman rekap customer & log aktivitas).

### Endpoint

| Metode | URL | Fungsi |
| --- | --- | --- |
| GET | `/` | Dashboard Upload Center |
| GET | `/rekap-file?period=&year=&marketplace=&q=` | Halaman Rekap per File (server-side) |
| GET | `/rekap-file/export?period=YYYY-MM&marketplace=` | Unduh rekap satu periode (.xls) |
| GET | `/api/health` | Status PhpSpreadsheet/ekstensi + koneksi database |
| GET | `/api/logs` | 200 baris log terakhir |
| GET | `/api/download` | Unduh log lengkap (txt) |
| GET | `/api/results?id=&attempt=&kind=&page=` | Detail hasil parsing (pagination 250) |
| GET | `/api/uploads?period=YYYY-MM&marketplace=&limit=` | Riwayat upload tersimpan (opsional filter periode & marketplace) |
| GET | `/api/summary?column=&year=&marketplace=` | Rekap SUM satu kolom per periode laporan |
| GET | `/api/customer?category=cs&value=&year=&marketplace=` | Rekap per CS: jumlah baris (+ jumlah nominal bila `value` diisi) |
| GET | `/api/columns?marketplace=&year=` | Daftar nama kolom (saran isian form rekap) |
| GET | `/api/events?limit=` | Kejadian terakhir dari audit trail `upload_events` |
| POST | `/api/reject` | Catat file yang ditolak browser |
| POST | `/api/upload` | Upload + parsing, respons NDJSON |

Pola lama tetap bekerja untuk kompatibilitas: `/?action=health`, `/?action=logs`,
`/?action=download`, `/?action=results`, `/?action=reject`, `/?action=uploads`,
`/?action=summary`, `/?action=customer`, `/?action=columns`, `/?action=events` dan `POST /api.php`.

## Deployment

**Apache.** Set `DocumentRoot` ke folder `public/`. File `public/.htaccess` sudah berisi
rewrite ke `index.php`, penolakan berkas titik (`.env`, `.git`) dan header `nosniff`:

```apache
<VirtualHost *:80>
    ServerName upload.example.com
    DocumentRoot /var/www/upload-center/public
    <Directory /var/www/upload-center/public>
        AllowOverride All
        Require all granted
    </Directory>
    LimitRequestBody 117440512
</VirtualHost>
```

**Nginx.** Root ke `public/`, teruskan PHP ke PHP-FPM:

```nginx
server {
    listen 80;
    server_name upload.example.com;
    root /var/www/upload-center/public;
    index index.php;
    client_max_body_size 110m;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_read_timeout 600;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
```

Sebelum production set `APP_ENV=production`, `APP_DEBUG=false`, `APP_KEY` hasil
`php artisan key:generate`, `SESSION_SECURE_COOKIE=true` (HTTPS), dan jalankan
`php artisan optimize` (config + route cache). Folder `storage/`, `bootstrap/cache/`
harus writable oleh user PHP-FPM/Apache.

## Alur upload & parsing

1. File divalidasi di browser (ekstensi + 100 MB) lalu dikirim satu per satu.
2. Server menyimpan file dengan ID acak dan mengirim event `stored`.
3. Parsing berjalan sinkron; setiap 50 row dikirim event `progress`, dan `done`
   berisi ringkasan (`status`, `total`, `success`, `failed`, `attempt`).
4. Detail setiap row ditulis ke `success.jsonl` / `failed.jsonl`; ringkasan ke `summary.json`.
5. Retry memakai ID yang sama: file yang sudah ada dibandingkan ukuran + SHA-256 sehingga
   tidak terjadi salinan ganda, dan hasil parsing yang selesai dipakai ulang.

Validasi bersifat struktural: header tidak kosong/duplikat, row kosong, jumlah kolom tidak
cocok (`COLUMN_MISMATCH`), dan cell error Excel. Business rule/mandatory field belum
ditentukan. Isi sel selalu ditampilkan sebagai teks (bukan HTML), formula tidak dievaluasi.
Tidak ada background queue atau checkpoint.

## Keamanan

- CSRF Laravel aktif untuk semua POST; endpoint hanya menerima data upload.
- Header `X-Frame-Options`, `Content-Security-Policy`, `X-Content-Type-Options`,
  `Referrer-Policy` dan `Permissions-Policy` dipasang middleware `SecurityHeaders`.
- ID upload divalidasi (`^[a-f0-9]{32}$`), nama file di-`basename`, ekstensi diizinkan dibatasi.
- Nama file di log di-encode JSON agar tidak merusak format baris.
- Rate limit `throttle:60,1` pada endpoint upload.

**Sebelum production:** tambahkan autentikasi/otorisasi (termasuk untuk log dan hasil
parsing), HTTPS (`SESSION_SECURE_COOKIE=true`), `APP_DEBUG=false`, pemantauan disk,
retensi/rotasi log, malware scanning, dan worker/queue jika file sangat besar. Validasi saat
ini hanya ekstensi/ukuran/struktur, bukan jaminan file aman. Log adalah catatan operasional,
bukan audit trail immutable. Hasil parsing berisi data asli sehingga wajib dilindungi.

## Pengujian

```sh
php artisan test          # atau: vendor/bin/phpunit
```

Hasil yang sudah diverifikasi di lingkungan pengembangan:

- `vendor/bin/phpunit` (PHPUnit 11.5.58, PHP 8.2/8.4) — **16 test, 39 assertion, OK**.
  Mencakup dashboard + token CSRF, `/api/health`, action tak dikenal, pagination hasil
  parsing (dengan `ResultStore`), validasi payload reject, log, dan unduh log.
- Uji end-to-end lewat kernel HTTP (20 skenario) — dashboard, CSRF, upload CSV
  (`PARTIAL` 1 sukses / 2 gagal dengan `EMPTY_ROW` + `COLUMN_MISMATCH`), halaman hasil,
  retry tanpa duplikasi file, penolakan `.exe`, `.txt` → `SKIPPED`, log, unduh, reject,
  POST tanpa token → 419, serta XLSX nyata yang ditulis dan dibaca ulang PhpSpreadsheet
  (2 row `SUCCESS`) — semuanya lulus.

Uji manual yang tetap disarankan di mesin Anda: upload XLSX > 7.000 row (progress
NDJSON), retry file yang sama, dan file > 100 MB (harus ditolak rapi).

## Skrip bantu

| Perintah | Fungsi |
| --- | --- |
| `composer setup` | Salin `.env` bila belum ada, buat `APP_KEY`, bersihkan cache config. |
| `composer test` | Bersihkan cache lalu jalankan `php artisan test`. |
| `serve.bat` / `php serve.php` | Persiapan lengkap + jalankan server (`serve.bat 8080` untuk port lain). |
| `php tools/bootstrap-app.php` | Buat `.env` + `APP_KEY` + folder `storage/` tanpa Composer. |
| `php tools/setup.php` | Diagnosa + Composer (unduh otomatis bila perlu) + `composer install` + buat database + migrate. |
| `php tools/check-env.php` | Diagnosa saja: versi PHP, ekstensi, izin folder, batas upload, status koneksi database. |
| `php artisan migrate` | Membuat/memperbarui 7 tabel skema produksi (`report_periods`, `uploads`, `upload_attempts`, `upload_columns`, `upload_rows`, `upload_row_values`, `upload_events`). |
| `setup.bat` (Windows) | Pembungkus tipis untuk `php tools/setup.php`. |

## Catatan repositori

- `storage/logs/upload_log.txt` **tidak** lagi dilacak git (isinya data operasional).
  File dibuat otomatis saat upload pertama; `.gitignore` di folder itu hanya mengizinkan
  `.gitignore`.
- `vendor/` tidak dilacak git (`.gitignore`). Setelah clone, jalankan `composer install`
  agar seluruh dependensi terpasang sesuai `composer.lock`. Jangan mengedit isi `vendor/`
  secara manual.

## Lisensi & aset

Bootstrap 5.3.3 disajikan lokal dari `public/assets/vendor/bootstrap/` (MIT, lisensi
disertakan). PhpSpreadsheet dipasang lewat Composer (MIT).
