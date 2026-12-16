<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Shop;
use Database\Seeders\ShopMarketplaceSeeder;
use Illuminate\Support\Facades\Log;

/**
 * Jaring pengaman data toko: bila belum ada toko aktif di tabel `shops`
 * (mis. database baru di-migrate tetapi `php artisan db:seed` belum pernah
 * dijalankan), toko & akun marketplace dari config (marketplace.shops/accounts)
 * dibuat otomatis lewat ShopMarketplaceSeeder yang idempoten (updateOrCreate).
 *
 * Tujuannya agar pilihan Toko di form Upload / filter tidak pernah kosong.
 * Bila toko aktif sudah ada, tidak ada yang ditulis (hanya satu query exists()).
 */
class ShopBootstrap
{
    public static function ensure(): void
    {
        try {
            if (Shop::query()->where('is_active', true)->exists()) {
                return;
            }
            app(ShopMarketplaceSeeder::class)->run();
        } catch (\Throwable $e) {
            // Database belum siap (mis. tabel belum dimigrasi) — halaman tetap
            // dirender; form Upload menampilkan peringatan bila daftar toko kosong.
            Log::warning('shop_bootstrap_failed', ['error' => $e->getMessage()]);
        }
    }
}
