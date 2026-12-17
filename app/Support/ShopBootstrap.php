<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\MarketplaceAccount;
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
 * Bila toko aktif sudah ada, tidak ada baris baru yang dibuat; sebagai gantinya
 * nama toko & label akun disinkronkan dari config (mis. rename Siamed -> Saimed)
 * lewat UPDATE yang hanya menyentuh baris yang berbeda dari config.
 */
class ShopBootstrap
{
    public static function ensure(): void
    {
        try {
            if (! Shop::query()->where('is_active', true)->exists()) {
                app(ShopMarketplaceSeeder::class)->run();

                return;
            }

            // Sinkron nama toko & label akun marketplace dari config tanpa
            // membuat baris baru (UPDATE saja bila berbeda — idempoten).
            foreach ((array) config('marketplace.shops', []) as $code => $meta) {
                $name = (string) ($meta['name'] ?? '');
                if ($name !== '') {
                    Shop::query()->where('code', $code)->where('name', '!=', $name)->update(['name' => $name]);
                }
                foreach ((array) config('marketplace.accounts.'.$code, []) as $platformAccounts) {
                    $list = isset($platformAccounts['label']) ? [$platformAccounts] : (array) $platformAccounts;
                    foreach ($list as $acc) {
                        $key = (string) ($acc['account_key'] ?? '');
                        $label = (string) ($acc['label'] ?? '');
                        if ($key !== '' && $label !== '') {
                            MarketplaceAccount::query()->where('account_key', $key)->where('label', '!=', $label)->update(['label' => $label]);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Database belum siap (mis. tabel belum dimigrasi) — halaman tetap
            // dirender; form Upload menampilkan peringatan bila daftar toko kosong.
            Log::warning('shop_bootstrap_failed', ['error' => $e->getMessage()]);
        }
    }
}
