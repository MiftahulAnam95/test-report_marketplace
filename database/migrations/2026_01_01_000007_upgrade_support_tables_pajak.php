<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Upgrade database lama: 000006 sudah terekam SEBELUM tabel/kolom pajak
 * ditambahkan ke dalamnya, sehingga `php artisan migrate` biasa tidak pernah
 * membuatnya. Gejala: upload file gagal massal dengan
 * "Base table ... tax_configurations doesn't exist".
 *
 * Migrasi ini menjalankan ulang up() 000006 yang kini idempoten
 * (guard per tabel + per kolom) sehingga hanya bagian yang belum ada
 * yang dibuat. Aman untuk database baru (tidak ada yang diulang).
 */
return new class extends Migration
{
    public function up(): void
    {
        $migration = require __DIR__.'/2026_01_01_000006_create_support_tables.php';
        $migration->up();
    }

    public function down(): void
    {
        // Tabel dimiliki 000006 — tidak dihapus agar rollback tetap aman.
    }
};
