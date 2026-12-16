<?php

namespace App\Services\ProductMapping;

use App\Models\ProductMarketplaceMapping;
use Illuminate\Support\Facades\DB;

class ProductMappingService
{
    /** Catat produk dari hasil import sebagai kandidat mapping (status pending bila baru). */
    public function discover(int $accountId, ?string $productName, ?string $sku, ?string $variation): void
    {
        $name = trim((string) $productName);
        if ($name === '') {
            return;
        }
        $key = ProductKey::make($name, $sku, $variation);
        $now = now();

        DB::table('product_marketplace_mappings')->insertOrIgnore([
            'marketplace_account_id' => $accountId,
            'product_key' => $key,
            'product_name' => mb_substr($name, 0, 255),
            'sku' => $sku !== null ? mb_substr($sku, 0, 150) : null,
            'variation' => $variation !== null ? mb_substr($variation, 0, 191) : null,
            'status' => ProductMarketplaceMapping::STATUS_PENDING,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function adapter(): WebsiteProductAdapter
    {
        $class = (string) config('marketplace.website_products.adapter', NullWebsiteProductAdapter::class);
        if (! class_exists($class)) {
            return new NullWebsiteProductAdapter();
        }
        $instance = app($class);

        return $instance instanceof WebsiteProductAdapter ? $instance : new NullWebsiteProductAdapter();
    }

    public function mappingFor(int $accountId, ?string $productName, ?string $sku, ?string $variation): ?ProductMarketplaceMapping
    {
        if (trim((string) $productName) === '') {
            return null;
        }

        return ProductMarketplaceMapping::query()
            ->where('marketplace_account_id', $accountId)
            ->where('product_key', ProductKey::make($productName, $sku, $variation))
            ->first();
    }
}
