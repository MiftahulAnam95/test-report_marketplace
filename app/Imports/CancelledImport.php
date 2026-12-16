<?php

namespace App\Imports;

/**
 * Parser Cancel Order. Tidak membuat transaksi baru — hanya melengkapi pesanan
 * yang sudah ada berdasarkan No. Pesanan.
 */
class CancelledImport extends BaseImportParser
{
    public function fileType(): string
    {
        return 'cancel';
    }

    public function parse(array $raw, array $map): array
    {
        return [
            'order_no' => $this->reqText($raw, $map, 'No. Pesanan'),
            'order_status' => $this->reqText($raw, $map, 'Status Pesanan'),
            'cancel_reason' => $this->optText($raw, $map, 'Alasan Pembatalan'),
            'cancel_status' => $this->optText($raw, $map, 'Status Pembatalan/Pengembalian'),
            'order_created_at' => $this->reqDateTime($raw, $map, 'Waktu Pesanan Dibuat'),
            'product_name' => $this->optText($raw, $map, 'Nama Produk'),
            'variation' => $this->optText($raw, $map, 'Nama Variasi'),
            'quantity' => $this->optDecimal($raw, $map, 'Jumlah') ?? '0.00',
            'price_after_discount' => $this->optDecimal($raw, $map, 'Harga Setelah Diskon') ?? '0.00',
            'subtotal' => $this->optDecimal($raw, $map, 'Subtotal Pesanan') ?? '0.00',
        ];
    }
}
