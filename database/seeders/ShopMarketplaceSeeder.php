<?php

namespace Database\Seeders;

use App\Models\MarketplaceAccount;
use App\Models\Shop;
use Illuminate\Database\Seeder;

/**
 * Membuat toko (Bertamed, Saimed) dan akun marketplace Shopee dari config marketplace.shop.
 * Idempoten: aman dijalankan berulang.
 */
class ShopMarketplaceSeeder extends Seeder
{
    public function run(): void
    {
        $platform = (string) config('marketplace.marketplace.key', 'shopee');

        foreach ((array) config('marketplace.shops', []) as $code => $shopMeta) {
            $shop = Shop::updateOrCreate(
                ['code' => $code],
                ['name' => (string) ($shopMeta['name'] ?? ucfirst((string) $code)), 'is_active' => true],
            );

            $accounts = (array) config('marketplace.accounts.'.$code.'.'.$platform, []);
            if ($accounts === []) {
                $accounts = [['label' => $shop->name.' — '.ucfirst($platform), 'account_key' => $code.'-'.$platform]];
            } elseif (isset($accounts['label'])) {
                // Satu akun ditulis langsung sebagai array asosiatif.
                $accounts = [$accounts];
            }
            foreach ($accounts as $account) {
                MarketplaceAccount::updateOrCreate(
                    ['shop_id' => $shop->id, 'marketplace' => $platform, 'account_key' => (string) $account['account_key']],
                    ['label' => (string) $account['label'], 'is_active' => true],
                );
            }
        }
    }
}
