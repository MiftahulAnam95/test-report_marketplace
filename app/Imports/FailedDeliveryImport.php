<?php

namespace App\Imports;

/**
 * Parser Failed Delivery. Melengkapi pesanan berdasarkan No. Pesanan; tidak
 * dianggap cancel.
 */
class FailedDeliveryImport extends BaseImportParser
{
    public function fileType(): string
    {
        return 'failed_delivery';
    }

    public function parse(array $raw, array $map): array
    {
        return [
            'order_no' => $this->reqText($raw, $map, 'No. Pesanan'),
            'order_status' => $this->reqText($raw, $map, 'Status Pesanan'),
            'tracking_no' => $this->optText($raw, $map, 'No. Resi'),
            'shipping_option' => $this->optText($raw, $map, 'Opsi Pengiriman'),
            'order_created_at' => $this->reqDateTime($raw, $map, 'Waktu Pesanan Dibuat'),
            'product_name' => $this->optText($raw, $map, 'Nama Produk'),
            'variation' => $this->optText($raw, $map, 'Nama Variasi'),
            'quantity' => $this->optDecimal($raw, $map, 'Jumlah') ?? '0.00',
            'compensation_amount' => $this->optDecimal($raw, $map, 'Jumlah Kompensasi') ?? '0.00',
            'failed_delivery_status' => $this->optText($raw, $map, 'Status Pengiriman Gagal'),
        ];
    }
}
