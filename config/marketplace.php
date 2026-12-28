<?php

/*
|--------------------------------------------------------------------------
| Konfigurasi Marketplace Sales Management System
|--------------------------------------------------------------------------
|
| Semua nilai yang menyangkut aturan bisnis, struktur file Shopee, dan
| parameter import dikumpulkan di sini agar mudah disesuaikan tanpa
| menyentuh kode. Kolom file Shopee di bawah mengikuti daftar kolom pada
| spesifikasi; nama kolom dapat diberi alias karena penulisan header
| ekspor Shopee dapat berbeda sedikit antar versi laporan.
|
*/

return [

    'brand_name' => (string) env('APP_BRAND_NAME', 'Marketplace Sales Management System'),

    'marketplace' => [
        'key' => 'shopee',
        'label' => 'Shopee',
    ],

    /*
    | Autentikasi.
    | - mode 'none' : login dinonaktifkan sementara; setiap request memakai
    |   pengguna lokal sementara (Super Admin, tidak disimpan ke database)
    |   lewat middleware UseLocalUser. Role, tabel users, dan middleware
    |   EnsureRole tetap tersedia untuk SSO nanti.
    | - mode 'sso'  : login lokal mati; pengguna harus datang dari SSO
    |   (implementasi SSO menyusul). Bila mode 'sso' dipakai sebelum SSO
    |   terpasang, halaman internal akan mengembalikan 401/403.
    */
    'auth' => [
        'mode' => (string) env('AUTH_MODE', 'none'),
        'local_user_name' => 'Miftahul Anam',
        'local_user_email' => 'tanpa-login@localhost',
    ],

    /*
    | Toko yang dikelola. Seeder membuat/memperbarui baris shops sesuai daftar ini.
    */
    'shops' => [
        'bertamed' => ['code' => 'bertamed', 'name' => 'Bertamed'],
        // Kode tetap 'siamed' (slug lama di URL & data lama); nama tampilan: Saimed.
        'siamed' => ['code' => 'siamed', 'name' => 'Saimed'],
    ],

    /*
    | Akun marketplace per toko. Tahap pertama: satu akun Shopee per toko.
    | account_key dipakai untuk membedakan dua akun Shopee dalam satu toko.
    */
    'accounts' => [
        'bertamed' => ['shopee' => ['label' => 'Bertamed — Shopee', 'account_key' => 'bertamed-shopee']],
        'siamed' => ['shopee' => ['label' => 'Saimed — Shopee', 'account_key' => 'siamed-shopee']],
    ],

    /*
    | Jenis file laporan Shopee.
    | - parser : kelas parser (app/Imports)
    | - prefix : awalan nama file standar
    */
    'file_types' => [
        'order_all' => [
            'label' => 'Order.all (File Utama)',
            'short' => 'Order All',
            'prefix' => 'order_all',
            'parser' => App\Imports\OrdersImport::class,
        ],
        'cancel' => [
            'label' => 'Cancel Order',
            'short' => 'Cancel',
            'prefix' => 'order_cancelled',
            'parser' => App\Imports\CancelledImport::class,
        ],
        'failed_delivery' => [
            'label' => 'Failed Delivery',
            'short' => 'Failed Delivery',
            'prefix' => 'order_failed_delivery',
            'parser' => App\Imports\FailedDeliveryImport::class,
        ],
        'return' => [
            'label' => 'Return / Refund',
            'short' => 'Return',
            'prefix' => 'order_return',
            'parser' => App\Imports\ReturnsImport::class,
        ],
    ],

    /*
    | Definitif header tiap jenis file.
    | required : wajib ada (dicocokkan longgar: huruf kecil, spasi dirapatkan)
    | optional : dipakai bila ada; bila tidak ada, kolomnya NULL
    | alias    : pemetaan header kanonik → kemungkinan penulisan lain di file
    |
    | CATATAN: daftar kolom berasal dari spesifikasi. Bila file ekspor Shopee
    | Anda memakai penulisan lain, tambahkan alias di sini — tidak perlu ubah kode.
    */
    'headers' => [
        'order_all' => [
            'required' => [
                'No. Pesanan', 'No. Resi', 'Opsi Pengiriman', 'Waktu Pesanan Dibuat',
                'Metode Pembayaran', 'Nama Produk', 'Nomor Referensi SKU', 'Nama Variasi',
                'Harga Setelah Diskon', 'Jumlah', 'Subtotal Pesanan', 'Username (Pembeli)',
                'Kota/Kabupaten', 'Provinsi', 'Waktu Pesanan Selesai',
            ],
            'optional' => [],
            'alias' => [],
        ],
        'cancel' => [
            'required' => [
                'No. Pesanan', 'Status Pesanan', 'Alasan Pembatalan', 'Waktu Pesanan Dibuat',
                'Nama Produk', 'Nama Variasi', 'Jumlah', 'Harga Setelah Diskon', 'Subtotal Pesanan',
            ],
            'optional' => ['Status Pembatalan/Pengembalian'],
            'alias' => [
                'Alasan Pembatalan' => ['Alasan Pembatalan Pesanan', 'Cancel Reason', 'Alasan'],
                'Status Pembatalan/Pengembalian' => ['Status Pembatalan / Pengembalian', 'Status Pembatalan'],
            ],
        ],
        'failed_delivery' => [
            'required' => [
                'No. Pesanan', 'Status Pesanan', 'No. Resi', 'Opsi Pengiriman',
                'Waktu Pesanan Dibuat', 'Nama Produk', 'Nama Variasi', 'Jumlah',
            ],
            'optional' => ['Jumlah Kompensasi', 'Status Pengiriman Gagal', 'Alasan Gagal Kirim'],
            'alias' => [
                'Jumlah Kompensasi' => ['Kompensasi', 'Jumlah Kompensasi Pengiriman'],
                'Status Pengiriman Gagal' => ['Status Pengiriman', 'Status Gagal Kirim', 'Alasan Gagal Kirim'],
            ],
        ],
        'return' => [
            'required' => [
                'No. Pengembalian', 'No. Pesanan', 'Tanggal Pesanan Dibuat', 'Nama Produk',
                'Jumlah Produk Dikembalikan', 'Status Pembatalan/Pengembalian', 'Tipe Pengembalian',
                'Alasan Pengembalian', 'Total Pengembalian Dana',
            ],
            'optional' => [
                'Variasi', 'Waktu Pengembalian Dana Selesai', 'Status Pengembalian Barang',
            ],
            'alias' => [
                'Tanggal Pesanan Dibuat' => ['Waktu Pesanan Dibuat', 'Tanggal Pesanan'],
                'Variasi' => ['Nama Variasi', 'Variasi Produk'],
                'Jumlah Produk Dikembalikan' => ['Jumlah', 'Jumlah Barang Dikembalikan'],
                'Waktu Pengembalian Dana Selesai' => ['Waktu Dana Dikembalikan', 'Tanggal Pengembalian Dana Selesai'],
            ],
        ],
    ],

    /*
    | Import: batas file, chunk, dan antrean.
    */
    'import' => [
        'disk' => 'local',                   // storage/app/private; path periode/active/history tetap sama bila diganti s3 (MinIO/S3)
        'max_file_bytes' => (int) env('IMPORT_MAX_BYTES', 100 * 1024 * 1024),
        'allowed_extensions' => ['xlsx', 'xls', 'csv'],
        'chunk_size' => (int) env('IMPORT_CHUNK_SIZE', 500),
        'workers' => (int) env('IMPORT_WORKERS', 3),
        'header_scan_rows' => 10,            // header dicari di N baris pertama
        'max_rows' => (int) env('IMPORT_MAX_ROWS', 250000),
    ],

    /*
    | Aturan status transaksi.
    | Prioritas konflik antar file (angka lebih besar menang):
    | cancelled > failed_delivery > completed > processing > unknown
    | Return TIDAK mengubah status transaksi utama.
    */
    'status_priority' => [
        'unknown' => 0,
        'processing' => 1,
        'completed' => 2,
        'failed_delivery' => 3,
        'cancelled' => 4,
    ],

    'status_labels' => [
        'completed' => 'Completed',
        'cancelled' => 'Cancelled',
        'failed_delivery' => 'Failed Delivery',
        'processing' => 'Processing',
        'unknown' => 'Unknown',
    ],

    /*
    | Mapping produk ke master produk website perusahaan.
    | Struktur tabel master produk website BELUM diberikan → adapter default
    | tidak mengakses tabel apa pun (hanya website_product_id yang disimpan).
    */
    'website_products' => [
        'adapter' => App\Services\ProductMapping\NullWebsiteProductAdapter::class,
        // Diisi setelah struktur database website tersedia:
        // 'connection' => 'website',
        // 'table' => 'products',
        // 'id_column' => 'id',
        // 'name_column' => 'name',
        // 'sku_column' => 'sku',
    ],

    /*
    | Fondasi laporan pajak.
    | Tarif TIDAK ditetapkan di sini secara final; nilai aktif dibaca dari
    | tabel tax_configurations (diatur lewat halaman Laporan Pajak/Pengaturan)
    | setelah aturan akuntansi perusahaan dikonfirmasi.
    */
    'tax' => [
        'default_rate' => 0.0,
        'nullable_rate_note' => 'Tarif pajak belum diatur. Isi setelah aturan akuntansi dikonfirmasi.',
    ],

    'paths' => [
        'imports' => 'imports',
        'logs' => 'logs/activity.log',
    ],

];
