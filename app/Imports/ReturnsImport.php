<?php

namespace App\Imports;

/**
 * Parser Return / Refund → sales_returns + sales_return_items.
 * Return tidak mengubah status transaksi utama.
 */
class ReturnsImport extends BaseImportParser
{
    public function fileType(): string
    {
        return 'return';
    }

    public function parse(array $raw, array $map): array
    {
        $qty = $this->optDecimal($raw, $map, 'Jumlah Produk Dikembalikan');
        if ($qty !== null && (float) $qty < 0) {
            throw new \App\Services\Import\RowInvalidException('JUMLAH_TIDAK_VALID', 'Jumlah produk dikembalikan tidak boleh negatif.', 'Jumlah Produk Dikembalikan', $qty);
        }

        return [
            'return_no' => $this->reqText($raw, $map, 'No. Pengembalian'),
            'order_no' => $this->reqText($raw, $map, 'No. Pesanan'),
            'order_created_at' => $this->reqDateTime($raw, $map, 'Tanggal Pesanan Dibuat'),
            'product_name' => $this->reqText($raw, $map, 'Nama Produk'),
            'variation' => $this->optText($raw, $map, 'Variasi'),
            'quantity' => $qty ?? '0.00',
            'status' => $this->optText($raw, $map, 'Status Pembatalan/Pengembalian'),
            'return_type' => $this->optText($raw, $map, 'Tipe Pengembalian'),
            'reason' => $this->optText($raw, $map, 'Alasan Pengembalian'),
            'refund_total' => $this->optDecimal($raw, $map, 'Total Pengembalian Dana') ?? '0.00',
            'refund_completed_at' => $this->optDateTime($raw, $map, 'Waktu Pengembalian Dana Selesai'),
            'item_return_status' => $this->optText($raw, $map, 'Status Pengembalian Barang'),
        ];
    }
}
