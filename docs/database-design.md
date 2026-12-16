# Desain Database Upload Center (Produksi)

Basis: laporan bulanan XLSX/CSV, maksimal yang pernah terlihat ±7.000 row per laporan,
±10–30 kolom per file. Database: MySQL/MariaDB (XAMPP) `test_report_marketplace`.

## Bentuk data

```
report_periods 1 ──── n uploads 1 ──── n upload_attempts
                        │
                        ├──── n upload_columns
                        ├──── n upload_rows 1 ──── n upload_row_values
                        └──── n upload_events
```

- `upload_columns` dan `upload_rows`/`upload_row_values` ditautkan lewat `upload_id` (+ `attempt`),
  bukan FK ke `upload_attempts`, karena `attempt` bersifat percobaan parsing dan detail
  dipertahankan per attempt.
- Semua FK `CASCADE` dari `uploads` → anak, sehingga menghapus satu upload membersihkan
  seluruh turunannya (dipakai `ResultStore::forgetUpload()`).
- `upload_events` tanpa FK (audit trail tetap ada walau upload sudah dihapus).

## Tabel

### `report_periods`
| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | BIGINT UNSIGNED PK | |
| year | SMALLINT UNSIGNED | 2000–2100 (divalidasi aplikasi) |
| month | TINYINT UNSIGNED | 1–12 |
| label | VARCHAR(32) | "November 2026" |
| timestamps | | |

`UNIQUE(year, month)` — satu periode per bulan, dibuat otomatis saat upload pertama
bulan tersebut.

### `uploads`
| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | BIGINT UNSIGNED PK | |
| upload_id | CHAR(32) UNIQUE | ID hex dari browser (dipakai retry) |
| period_id | BIGINT NULL → report_periods | `nullOnDelete` |
| marketplace | VARCHAR(32) NULL | `bertamed` / `saimed` (config `marketplaces`) |
| original_name | VARCHAR(255) | nama file asli |
| extension | VARCHAR(16) | |
| size_bytes | BIGINT UNSIGNED | |
| checksum_sha256 | CHAR(64) NULL | |
| storage_path | VARCHAR(255) NULL | relatif terhadap root proyek |
| uploaded_by | VARCHAR(100) NULL | nama pengunggah (tanpa login) |
| status | VARCHAR(16) | STORED/SUCCESS/PARTIAL/FAILED/EMPTY/SKIPPED |
| latest_attempt | CHAR(16) NULL | attempt terakhir |
| total_rows / success_rows / failed_rows | INT UNSIGNED | ringkasan attempt terakhir |
| reason | TEXT NULL | |
| archived_at | TIMESTAMP NULL | penanda arsip (retensi) |
| created_at/updated_at | | |

Index: `created_at`, `status`, `(period_id, status)`, `(marketplace, created_at)`, `(uploaded_by, created_at)`.

Migrasi `2026_01_02_000001_add_marketplace_to_uploads` menambahkan kolom `marketplace` pada
database yang sudah menjalankan skema produksi (tanpa perlu `migrate:fresh`).

### `upload_attempts`
`upload_id` CHAR(32) → `uploads.upload_id` CASCADE, `attempt` CHAR(16), `status`,
`total`, `expected`, `success`, `failed`, `complete`, `reason`,
`started_at`, `finished_at`, `duration_ms`, timestamps.
`UNIQUE(upload_id, attempt)`, `INDEX(status, created_at)`.

### `upload_columns`
`upload_id`, `attempt`, `sheet`, `position`, `name`, `normalized_name`, `inferred_type`
(`integer`/`decimal`/`date`/`boolean`/`text`/NULL), timestamps.
`UNIQUE(upload_id, attempt, sheet, position)`, `INDEX(upload_id, attempt, normalized_name)`.

`normalized_name` = nama kolom huruf kecil, spasi dirapatkan → kunci rekap lintas file
("Total Penjualan" di laporan November & Desember punya `normalized_name` sama).

### `upload_rows`
`upload_pk` → `uploads.id` CASCADE, `upload_id`, `attempt`, `kind` (`success`/`failed`),
`row_number`, `sheet`, `reason_code` (mis. `EMPTY_ROW`, `COLUMN_MISMATCH`), `reason`
(teks panjang), `headers` JSON, `values` JSON, `created_at`.

Index:
- `upload_rows_page_index (upload_id, attempt, kind, row_number)` → pagination `/api/results`.
- `upload_rows_reason_index (upload_id, attempt, kind, reason_code)` → rekap alasan gagal.
- `upload_pk` → untuk cascade/join.

`headers` + `values` JSON adalah **arsip apa adanya**; halaman detail hasil membacanya
sehingga kontrak `/api/results` tidak berubah.

### `upload_row_values`
| Kolom | Tipe | Keterangan |
| --- | --- | --- |
| id | BIGINT UNSIGNED PK | |
| row_id | BIGINT UNSIGNED → upload_rows CASCADE | |
| column_id | BIGINT UNSIGNED → upload_columns CASCADE | |
| upload_id / attempt | CHAR(32)/CHAR(16) | denormalisasi untuk query & filter |
| value_text | TEXT NULL | isi sel sebagai teks (di-trim) |
| value_num | DECIMAL(24,6) NULL | angka; "1.234,56" → 1234.560000 |
| value_date | DATE NULL | 2026-11-30 / 30/11/2026 |

Index: `(row_id)`, `(column_id)`, `(upload_id, attempt, column_id, value_num)`.

Hanya row `success` yang diproyeksikan, dan hanya sampai
`UPLOAD_VALUE_PROJECTION_ROW_LIMIT` (default 50.000 row per upload). Satu sel kosong
tidak menghasilkan baris. Sel teks yang bukan angka/tanggal tetap punya `value_text`
(`value_num`/`value_date` NULL).

### `upload_events`
`upload_id` NULL, `attempt` NULL, `level` (INFO/WARN/ERROR), `event`
(`PARSE_STARTED`, `PARSE_SUMMARY`, `PARSE_SKIPPED`, `PERIOD_DUPLICATE`, …),
`message`, `context` JSON, `created_at`.
Index: `(upload_id, created_at)`, `(event, created_at)`.

## Volume & performa

| Skenario | upload_rows | upload_row_values |
| --- | --- | --- |
| 1 laporan (7.000 row × 20 kolom) | 7.000 | ±140.000 |
| 12 laporan (1 tahun) | 84.000 | ±1.680.000 |
| 5 tahun | 420.000 | ±8.400.000 |

- Tulis: batch 500 row per `INSERT` multi-row (`RowBuffer`), nilai sel batch 1.000 baris;
  batch dipecah otomatis bila melewati ±4 MB agar aman terhadap `max_allowed_packet` (16 MB).
  Estimasi tambahan waktu tulis: 2–4 detik per laporan 7.000 row di mesin lokal.
- Baca: pagination `/api/results` tetap `ORDER BY row_number LIMIT/OFFSET` dengan index
  halaman; rekap memakai index `(upload_id, attempt, column_id, value_num)`.
- Tanpa partisi tabel — di skala jutaan baris InnoDB masih nyaman.

## Retensi & arsip
- `uploads.archived_at` menandai laporan yang diarsipkan; file fisik di
  `storage/app/uploads/<upload_id>.<ext>` bisa dipindah/dihapus terpisah kapan saja.
- Hapus satu upload → FK CASCADE membersihkan attempt/kolom/row/nilai.
- `upload_events` tidak ikut terhapus (tanpa FK) sebagai jejak audit.

## Upgrade dari skema testing

Skema lama (3 tabel: `uploads`/`upload_attempts`/`upload_rows` tanpa
`period_id`/`upload_columns`/`upload_row_values`/`upload_events`) memakai nama file migrasi
yang sama, sehingga tidak di-upgrade bertahap melainkan dibangun ulang:

- `tools/setup.php` dan `serve.php` mendeteksi skema lama (`db_schema_state() === 'legacy'`)
  lalu menjalankan `php artisan migrate:fresh --force`.
- `/api/health` menampilkan pesan bila database masih berskema lama.
- Database yang terhapus (mis. di phpMyAdmin) dibuat ulang oleh `setup.bat` / `php tools/setup.php`.
