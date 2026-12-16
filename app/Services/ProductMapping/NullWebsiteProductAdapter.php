<?php

namespace App\Services\ProductMapping;

/**
 * Adapter bawaan: master produk website belum terhubung.
 * Mapping manual tetap bisa disimpan sebagai website_product_id + label.
 */
class NullWebsiteProductAdapter implements WebsiteProductAdapter
{
    public function search(string $keyword, int $limit = 25): array
    {
        return [];
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function statusMessage(): string
    {
        return 'Master produk website belum terhubung. Simpan ID produk website secara manual; integrasi dapat diaktifkan setelah struktur database website tersedia.';
    }
}
