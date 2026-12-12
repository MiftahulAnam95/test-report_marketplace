# Upload Center — Laravel 12

Fitur Upload Center dipindahkan ke **Laravel 12** mengikuti struktur dan konvensi
proyek [`saimed-digital-link-hub`](https://github.com/MiftahulAnam95/saimed-digital-link-hub):
`bootstrap/app.php` bergaya Laravel 12, `routes/web.php` dengan dispatch `?page=`/`?action=`,
helper di `app/Support`, logika di `app/Services`, dan view Blade/`resources/views`.

Semua perilaku V5 dipertahankan: upload 100 MB, parsing XLSX/CSV per row, progress
NDJSON real-time, tabel hasil lengkap (Berhasil/Gagal), log TXT dan halaman health
PhpSpreadsheet — **tanpa database**.

## Kebutuhan

- PHP **8.2+** dan Composer 2.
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
php artisan serve            # http://127.0.0.1:8000
```

`composer.lock` memuat 83 paket produksi + 33 paket dev (versi terkunci, termasuk
PhpSpreadsheet 5.12.0 dan `phpunit/phpunit` 11.5.58). Folder `vendor/` **tidak** disertakan
di repositori (lihat `.gitignore`); `composer install` wajib dijalankan sekali sebelum
aplikasi bisa boot, karena perintah itu yang membuat autoloader dan `vendor/bin/*`.

### Windows / XAMPP

Cara tercepat: buka Command Prompt di folder proyek, lalu

```bat
setup.bat
php artisan serve
```

`setup.bat` memeriksa PHP 8.2+ dan Composer, menjalankan `composer install`, menyalin
`.env.example` → `.env`, serta membuat `APP_KEY`. Padanan manualnya:

```bat
composer install
copy .env.example .env
php artisan key:generate
php artisan serve
```

Kesalahan umum:

| Pesan | Penyebab & solusi |
| --- | --- |
| `require(...\vendor/autoload.php): Failed to open stream` | `vendor/` belum dibuat. Jalankan **`composer install`** di folder proyek (folder `vendor/` memang tidak disertakan di repo). |
| `'composer' is not recognized` | Composer tidak ikut XAMPP. Unduh Composer-Setup.exe dari getcomposer.org, lalu buka ulang Command Prompt. |
| `'php' is not recognized` | Tambahkan `C:\xampp\php` ke PATH, atau jalankan `C:\xampp\php\php.exe artisan serve`. |
| `Class "ZipArchive" not found` (saat baca XLSX) | Aktifkan `extension=zip` (juga `fileinfo`, `gd`, `mbstring`, `openssl`) di `C:\xampp\php\php.ini`, lalu restart. Cek dengan `php -m`. |
| `No application encryption key` | `.env` belum ada / `APP_KEY` kosong: `copy .env.example .env` lalu `php artisan key:generate`. |
| Halaman tampil tanpa CSS/JS | Buka lewat `http://127.0.0.1:8000`, bukan `file://` atau `C:\xampp\htdocs\...` langsung. |
| `php -v` menampilkan PHP < 8.2 | XAMPP lama. Perbarui XAMPP (PHP 8.2+) karena Laravel 12 membutuhkannya. |
| `package:discover` gagal setelah `composer install` | Jalankan `composer install --no-scripts` lalu `php artisan package:discover`. |

Jangan menaruh proyek di `C:\xampp\htdocs` lalu membuka `http://localhost/test-report_marketplace/public`
sambil mengandalkan `.htaccess` bila `mod_rewrite` belum aktif; jalur paling aman untuk
pengembangan adalah `php artisan serve`. Untuk Apache produksi, arahkan DocumentRoot ke
`public/` dan aktifkan `.htaccess`/`mod_rewrite` (file `public/.htaccess` sudah disertakan).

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

Aplikasi **tidak memakai database**. Sesi file diperlukan untuk token CSRF:
`SESSION_DRIVER=file`, `SESSION_ENCRYPT=true`, `CACHE_STORE=file`, `QUEUE_CONNECTION=sync`.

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
  ResultStore.php                 results/<id>/<attempt>/{success,failed}.jsonl + summary.json
  UploadLog.php                   log TXT (200 baris terakhir di UI, unduh lengkap)
  ExcelStatus.php                 kesiapan PhpSpreadsheet dan ekstensi PHP
app/Support/helpers.php           helper view (h, asset_version, format_*)
resources/views/upload-center.blade.php
public/.htaccess                  rewrite Apache + tolak berkas titik
public/assets/{css/app.css,js/app.js,vendor/bootstrap/}
storage/app/uploads/              file tersimpan (ID acak + ekstensi asli)
storage/app/results/              detail hasil parsing
storage/logs/upload_log.txt       log operasional
```

### Endpoint

| Metode | URL | Fungsi |
| --- | --- | --- |
| GET | `/` | Dashboard Upload Center |
| GET | `/api/health` | Status PhpSpreadsheet/ekstensi |
| GET | `/api/logs` | 200 baris log terakhir |
| GET | `/api/download` | Unduh log lengkap (txt) |
| GET | `/api/results?id=&attempt=&kind=&page=` | Detail hasil parsing (pagination 250) |
| POST | `/api/reject` | Catat file yang ditolak browser |
| POST | `/api/upload` | Upload + parsing, respons NDJSON |

Pola lama tetap bekerja untuk kompatibilitas: `/?action=health`, `/?action=logs`,
`/?action=download`, `/?action=results`, `/?action=reject` dan `POST /api.php`.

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
| `setup.bat` (Windows) | Pemeriksaan PHP/Composer + `composer install` + `.env` + `APP_KEY`. |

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
