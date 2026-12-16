<?php

namespace App\Services\Import;

/**
 * Sidik baris stabil berbasis identitas item + nomor kemunculan.
 * Identitas = No. Pesanan + Nama Produk + SKU + Variasi (tanpa harga/jumlah
 * agar koreksi nilai pada upload ulang memperbarui item yang sama, bukan
 * membuat duplikat). Baris yang benar-benar identik dalam satu file mendapat
 * nomor kemunculan berbeda sehingga tidak saling menimpa.
 */
class Fingerprint
{
    /** @param array<int, mixed> $parts */
    public static function hash(string $fileType, array $parts): string
    {
        $norm = array_map(static function ($v): string {
            if ($v === null) {
                return '';
            }
            if (is_numeric($v)) {
                return number_format((float) $v, 2, '.', '');
            }

            return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $v)) ?? '');
        }, $parts);

        return sha1($fileType.'|'.implode('|', $norm));
    }

    /** @param array<string, mixed> $row */
    public static function forRow(string $fileType, array $row): string
    {
        // Identitas baris = kunci yang tidak berubah saat koreksi nilai (harga,
        // jumlah, subtotal). Nilai-nilai itu adalah atribut item yang diperbarui
        // saat upload ulang; baris identik dibedakan oleh nomor kemunculan.
        return match ($fileType) {
            'order_all' => self::hash($fileType, [
                $row['order_no'] ?? '', $row['product_name'] ?? '', $row['sku'] ?? '', $row['variation'] ?? '',
            ]),
            'cancel' => self::hash($fileType, [
                $row['order_no'] ?? '', $row['product_name'] ?? '', $row['variation'] ?? '',
            ]),
            'failed_delivery' => self::hash($fileType, [
                $row['order_no'] ?? '', $row['product_name'] ?? '', $row['variation'] ?? '',
            ]),
            'return' => self::hash($fileType, [
                $row['return_no'] ?? '', $row['order_no'] ?? '', $row['product_name'] ?? '', $row['variation'] ?? '',
            ]),
            default => self::hash($fileType, [json_encode($row)]),
        };
    }

    public static function lineKey(string $fingerprint, int $occurrence): string
    {
        return $fingerprint.'-'.str_pad((string) $occurrence, 4, '0', STR_PAD_LEFT);
    }
}
