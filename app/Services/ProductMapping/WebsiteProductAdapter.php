<?php

namespace App\Services\ProductMapping;

/**
 * Kontrak adapter master produk website perusahaan.
 *
 * Struktur database website BELUM tersedia, jadi implementasi default tidak
 * mengakses tabel apa pun. Setelah struktur resmi diberikan, buat implementasi
 * baru (mis. DatabaseWebsiteProductAdapter) lalu daftarkan di
 * config marketplace.website_products.adapter.
 */
interface WebsiteProductAdapter
{
    /**
     * Cari produk website berdasarkan kata kunci. Mengembalikan daftar
     * ['id' => mixed, 'label' => string, 'sku' => ?string].
     *
     * @return array<int, array{id: mixed, label: string, sku: ?string}>
     */
    public function search(string $keyword, int $limit = 25): array;

    /** Apakah integrasi ke master produk website sudah aktif? */
    public function isAvailable(): bool;

    /** Keterangan singkat status integrasi untuk ditampilkan di UI. */
    public function statusMessage(): string;
}
