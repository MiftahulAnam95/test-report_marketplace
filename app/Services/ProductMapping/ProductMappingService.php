<?php

namespace App\Services\ProductMapping;

use App\Models\ProductMarketplaceMapping;
use Illuminate\Support\Facades\DB;

class ProductMappingService
{
    /**
     * Cache kunci produk yang sudah diketahui ada di database untuk satu batch
     * import (lihat preload()). Null = tidak ada batch aktif (mode normal).
     *
     * @var array<string, true>|null  "accountId|product_key" => true
     */
    private ?array $knownKeys = null;

    /** @var array<int, array{marketplace_account_id:int, product_key:string, product_name:string, sku:?string, variation:?string, status:string, created_at:mixed, updated_at:mixed}> */
    private array $pendingInsert = [];

    /** Catat produk dari hasil import sebagai kandidat mapping (status pending bila baru). */
    public function discover(int $accountId, ?string $productName, ?string $sku, ?string $variation): void
    {
        $name = trim((string) $productName);
        if ($name === '') {
            return;
        }
        $key = ProductKey::make($name, $sku, $variation);
        $composite = $accountId.'|'.$key;

        // Batch aktif (import): kunci sudah dipindai saat preload — tidak perlu query per baris.
        if ($this->knownKeys !== null) {
            if (isset($this->knownKeys[$composite])) {
                return;
            }
            $this->knownKeys[$composite] = true;
            $now = now();
            $this->pendingInsert[] = [
                'marketplace_account_id' => $accountId,
                'product_key' => $key,
                'product_name' => mb_substr($name, 0, 255),
                'sku' => $sku !== null ? mb_substr($sku, 0, 150) : null,
                'variation' => $variation !== null ? mb_substr($variation, 0, 191) : null,
                'status' => ProductMarketplaceMapping::STATUS_PENDING,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            return;
        }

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

    /**
     * Mulai batch import: pindai sekali produk unik pada chunk (satu query
     * whereIn) lalu kumpulkan produk baru untuk insert massal di endBatch().
     * Mengurangi ribuan query insertOrIgnore menjadi beberapa query per chunk.
     *
     * @param  array<int, array{name:?string, sku:?string, variation:?string}>  $products
     */
    public function beginBatch(int $accountId, array $products): void
    {
        $this->knownKeys = [];
        $this->pendingInsert = [];

        $unique = [];
        foreach ($products as $prod) {
            $name = trim((string) ($prod['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $key = ProductKey::make($name, $prod['sku'] ?? null, $prod['variation'] ?? null);
            $unique[$key] ??= [
                'name' => $name, 'sku' => $prod['sku'] ?? null, 'variation' => $prod['variation'] ?? null,
            ];
        }
        if ($unique === []) {
            return;
        }

        $existing = DB::table('product_marketplace_mappings')
            ->where('marketplace_account_id', $accountId)
            ->whereIn('product_key', array_keys($unique))
            ->pluck('product_key')
            ->all();
        foreach ($existing as $key) {
            $this->knownKeys[$accountId.'|'.$key] = true;
        }

        $now = now();
        foreach ($unique as $key => $prod) {
            if (isset($this->knownKeys[$accountId.'|'.$key])) {
                continue;
            }
            $this->pendingInsert[] = [
                'marketplace_account_id' => $accountId,
                'product_key' => $key,
                'product_name' => mb_substr($prod['name'], 0, 255),
                'sku' => $prod['sku'] !== null ? mb_substr((string) $prod['sku'], 0, 150) : null,
                'variation' => $prod['variation'] !== null ? mb_substr((string) $prod['variation'], 0, 191) : null,
                'status' => ProductMarketplaceMapping::STATUS_PENDING,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }

    /** Selesaikan batch: tulis semua produk baru dalam beberapa insert massal. */
    public function endBatch(): void
    {
        if ($this->pendingInsert !== []) {
            foreach (array_chunk($this->pendingInsert, 200) as $batch) {
                DB::table('product_marketplace_mappings')->insertOrIgnore($batch);
            }
        }
        $this->pendingInsert = [];
        $this->knownKeys = null;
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
