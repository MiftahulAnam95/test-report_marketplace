<?php

namespace App\Services\ProductMapping;

class ProductKey
{
    /** Kunci produk stabil dari nama, SKU, dan variasi (case-insensitive). */
    public static function make(?string $productName, ?string $sku, ?string $variation): string
    {
        $norm = static fn (?string $v): string => trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $v)) ?? '');

        return sha1($norm($productName).'|'.$norm($sku).'|'.$norm($variation));
    }
}
