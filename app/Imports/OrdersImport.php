<?php

namespace App\Imports;

/**
 * Parser Order.all — sumber transaksi utama (15 kolom).
 * Satu baris = satu item produk dalam pesanan; beberapa baris bisa punya No. Pesanan sama.
 */
class OrdersImport extends BaseImportParser
{
    public function fileType(): string
    {
        return 'order_all';
    }

    public function parse(array $raw, array $map): array
    {
        $qty = $this->reqDecimal($raw, $map, 'Jumlah');
        if ((float) $qty <= 0) {
            throw new \App\Services\Import\RowInvalidException('JUMLAH_TIDAK_VALID', 'Kolom Jumlah harus lebih dari 0.', 'Jumlah', $qty);
        }

        return [
            'order_no' => $this->reqText($raw, $map, 'No. Pesanan'),
            'tracking_no' => $this->optText($raw, $map, 'No. Resi'),
            'shipping_option' => $this->optText($raw, $map, 'Opsi Pengiriman'),
            'order_created_at' => $this->reqDateTime($raw, $map, 'Waktu Pesanan Dibuat'),
            'payment_method' => $this->optText($raw, $map, 'Metode Pembayaran'),
            'product_name' => $this->reqText($raw, $map, 'Nama Produk'),
            'sku' => $this->optText($raw, $map, 'Nomor Referensi SKU'),
            'variation' => $this->optText($raw, $map, 'Nama Variasi'),
            'price_after_discount' => $this->reqDecimal($raw, $map, 'Harga Setelah Diskon'),
            'quantity' => $qty,
            'subtotal' => $this->reqDecimal($raw, $map, 'Subtotal Pesanan'),
            'buyer_username' => $this->optText($raw, $map, 'Username (Pembeli)'),
            'city' => $this->optText($raw, $map, 'Kota/Kabupaten'),
            'province' => $this->optText($raw, $map, 'Provinsi'),
            'order_completed_at' => $this->optDateTime($raw, $map, 'Waktu Pesanan Selesai'),
        ];
    }
}
