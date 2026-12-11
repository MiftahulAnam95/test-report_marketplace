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

Windows/XAMPP: pastikan `php -v` menampilkan PHP 8.2+ dan `composer` tersedia, aktifkan
ekstensi di `php.ini` (lihat `php --ini`), jalankan perintah di atas dari folder proyek, lalu
buka `http://127.0.0.1:8000`. Apache: arahkan DocumentRoot ke `public/` dan aktifkan
`.htaccess`/`mod_rewrite` (`public/.htaccess` sudah disertakan).

Batas upload PHP (`php.ini`/`php -d`) perlu disesuaikan agar sama dengan batas aplikasi:

```sh
php -d upload_max_filesize=100M -d post_max_size=110M -d max_execution_time=600 -d memory_limit=512M artisan serve
```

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
php artisan test
```

Test mencakup validasi ID upload, dashboard, health, hasil parsing (dengan `ResultStore`),
log, unduh log, dan payload reject. Uji end-to-end manual yang disarankan: upload CSV dengan
row kosong/kolom kurang, upload XLSX > 7.000 row, retry file yang sama, dan file > 100 MB.

## Lisensi & aset

Bootstrap 5.3.3 disajikan lokal dari `public/assets/vendor/bootstrap/` (MIT, lisensi
disertakan). PhpSpreadsheet dipasang lewat Composer (MIT).
