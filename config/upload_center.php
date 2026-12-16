<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Batas Upload Center
    |--------------------------------------------------------------------------
    |
    | Semua batas di bawah dapat diubah lewat .env. Nilai default mengikuti
    | spesifikasi V5: 100 MB per file, ekstensi yang sama dengan UI, dan
    | pembatasan parsing agar memory server tetap aman.
    |
    */

    'max_file_bytes' => (int) env('UPLOAD_MAX_BYTES', 100 * 1024 * 1024),

    'max_request_kilobytes' => (int) env('UPLOAD_MAX_REQUEST_KB', 110 * 1024),

    // Harus sama dengan daftar di resources/views/partials/upload-form.php.
    'extensions' => [
        'xlsx', 'xls', 'csv', 'txt', 'pdf', 'docx', 'doc', 'zip', 'png', 'jpg', 'jpeg', 'webp', 'json',
    ],

    'parse_extensions' => ['xlsx', 'csv'],

    'row_limit' => (int) env('UPLOAD_ROW_LIMIT', 250000),

    'column_limit' => (int) env('UPLOAD_COLUMN_LIMIT', 1024),

    'cell_limit' => (int) env('UPLOAD_CELL_LIMIT', 500000),

    'xlsx_uncompressed_limit' => (int) env('UPLOAD_XLSX_UNCOMPRESSED_LIMIT', 128 * 1024 * 1024),

    'result_page_size' => (int) env('UPLOAD_RESULT_PAGE_SIZE', 250),

    'log_tail_lines' => (int) env('UPLOAD_LOG_TAIL_LINES', 200),

    // Proyeksi nilai sel (upload_row_values) untuk data yang bisa di-SUM /
    // GROUP BY. Di atas batas ini hanya arsip JSON yang ditulis.
    'value_projection_row_limit' => (int) env('UPLOAD_VALUE_PROJECTION_ROW_LIMIT', 50000),

    // Locale angka untuk parsing sel teks: 'id' (1.234,56) atau 'us' (1,234.56).
    'number_locale' => (string) env('UPLOAD_NUMBER_LOCALE', 'id'),

    // Nama sistem pada judul halaman & sidebar.
    'brand_name' => (string) env('APP_BRAND_NAME', 'Sistem Manajemen Transaksi Marketplace'),

    // Marketplace / sumber data laporan. Kunci disimpan di uploads.marketplace,
    // label dipakai di sidebar & rekap.
    'marketplaces' => [
        'bertamed' => ['label' => 'Bertamed'],
        'saimed' => ['label' => 'Saimed'],
    ],

    // Nama kolom (dinormalisasi) yang berisi nama CS untuk "Rekap Data Per Customer".
    'cs_column' => (string) env('UPLOAD_CS_COLUMN', 'cs'),

    // Folder relatif terhadap storage_path('app'). Detail hasil parsing
    // disimpan di MySQL; 'results' hanya untuk berkas lama/diagnostik.
    'paths' => [
        'uploads' => 'uploads',
        'results' => 'results',
        'log' => 'uploads/../logs/upload_log.txt',
    ],

];
