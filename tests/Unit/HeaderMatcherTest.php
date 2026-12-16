<?php

namespace Tests\Unit;

use App\Imports\BaseImportParser;
use App\Services\Import\HeaderMatcher;
use Tests\TestCase;

class HeaderMatcherTest extends TestCase
{
    public function test_order_all_15_kolom_resmi_cocok_sempurna(): void
    {
        $match = HeaderMatcher::match('order_all', $this->orderAllHeaders());

        $this->assertSame([], $match['missing']);
        $this->assertCount(15, $match['map']);
        $this->assertSame([], $match['extras']);
        $this->assertSame(3, $match['map']['Waktu Pesanan Dibuat']);
        $this->assertSame(10, $match['map']['Subtotal Pesanan']);
    }

    public function test_header_tidak_peka_huruf_besar_spasi_dan_tanda_baca(): void
    {
        $headers = array_map(static fn ($h) => '  '.strtoupper(str_replace('.', '', $h)).' ', $this->orderAllHeaders());
        $match = HeaderMatcher::match('order_all', $headers);

        $this->assertSame([], $match['missing']);
        $this->assertCount(15, $match['map']);
    }

    public function test_kolom_wajib_hilang_terdeteksi(): void
    {
        $headers = array_values(array_filter($this->orderAllHeaders(), static fn ($h) => ! in_array($h, ['Nama Produk', 'Subtotal Pesanan'], true)));

        $match = HeaderMatcher::match('order_all', $headers);

        $this->assertEqualsCanonicalizing(['Nama Produk', 'Subtotal Pesanan'], $match['missing']);
        $this->assertFalse(HeaderMatcher::isValid('order_all', $headers));
    }

    public function test_kolom_tambahan_dicatat_sebagai_extras_tanpa_menggagalkan(): void
    {
        $headers = array_merge($this->orderAllHeaders(), ['Catatan Internal']);
        $match = HeaderMatcher::match('order_all', $headers);

        $this->assertSame([], $match['missing']);
        $this->assertSame(['catatan internal'], $match['extras']);
    }

    public function test_alias_mendukung_penulisan_lain(): void
    {
        $headers = ['No. Pesanan', 'Status Pesanan', 'Cancel Reason', 'Waktu Pesanan Dibuat', 'Nama Produk', 'Nama Variasi', 'Jumlah', 'Harga Setelah Diskon', 'Subtotal Pesanan'];
        $match = HeaderMatcher::match('cancel', $headers);

        $this->assertSame([], $match['missing']);
        $this->assertArrayHasKey('Alasan Pembatalan', $match['map']);
    }

    public function test_header_di_baris_judul_ditemukan_dalam_10_baris(): void
    {
        $rows = [
            ['Laporan Order Shopee'],
            ['Toko: Bertamed'],
            [],
            $this->orderAllHeaders(),
            ['2410010001', 'RESI', 'Reguler', '2026-10-01 08:00:00', 'COD', 'Produk', 'SKU', '', '10.000', '1', '10.000', 'budi', 'Bekasi', 'Jabar', ''],
        ];
        $header = BaseImportParser::findHeaderRow('order_all', $rows);

        $this->assertNotNull($header);
        $this->assertSame(3, $header['index']);
    }

    public function test_header_tidak_ditemukan_mengembalikan_null(): void
    {
        $this->assertNull(BaseImportParser::findHeaderRow('order_all', [['a', 'b'], ['c', 'd']]));
    }
}
