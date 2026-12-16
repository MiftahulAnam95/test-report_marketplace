<?php

namespace Tests\Unit;

use App\Services\Import\RowInvalidException;
use App\Services\Import\ValueNormalizer;
use PHPUnit\Framework\TestCase;

class ValueNormalizerTest extends TestCase
{
    public function test_text_merapikan_spasi_dan_mengosongkan_null(): void
    {
        $this->assertSame('Produk A', ValueNormalizer::text('  Produk   A '));
        $this->assertNull(ValueNormalizer::text('   '));
        $this->assertNull(ValueNormalizer::text(null));
        $this->assertSame('0', ValueNormalizer::text(0));
    }

    public function test_decimal_menerima_format_indonesia_dan_us(): void
    {
        $this->assertSame('50000.00', ValueNormalizer::decimal('50.000', 'Harga', false));
        $this->assertSame('1500000.50', ValueNormalizer::decimal('1.500.000,50', 'Harga', false));
        $this->assertSame('1234.56', ValueNormalizer::decimal('1,234.56', 'Harga', false));
        $this->assertSame('12.50', ValueNormalizer::decimal('12,5', 'Harga', false));
        $this->assertSame('50.00', ValueNormalizer::decimal(50, 'Harga', false));
        $this->assertSame('0.00', ValueNormalizer::decimal('-0', 'Harga', false));
    }

    public function test_decimal_nullable_dan_melempar_untuk_teks_rusak(): void
    {
        $this->assertNull(ValueNormalizer::decimal('', 'Harga', true));
        $this->assertNull(ValueNormalizer::decimal(null, 'Harga', true));

        $this->expectException(RowInvalidException::class);
        ValueNormalizer::decimal('gratis', 'Harga', false);
    }

    public function test_decimal_kolom_wajib_kosong_dianggap_nol_seperti_kebiasaan_ekspor_shopee(): void
    {
        // Sel kosong pada kolom angka wajib tidak menggagalkan baris; nilainya 0.00
        // (aturan bisnis tambahan seperti Jumlah > 0 diperiksa parser masing-masing).
        $this->assertSame('0.00', ValueNormalizer::decimal('', 'Subtotal Pesanan', false));
        $this->assertSame('0.00', ValueNormalizer::decimal(null, 'Subtotal Pesanan', false));
    }

    public function test_dateTime_menerima_berbagai_format(): void
    {
        $this->assertSame('2026-10-01 08:15:00', ValueNormalizer::dateTime('2026-10-01 08:15:00', 'Waktu'));
        $this->assertSame('2026-10-01 08:15:00', ValueNormalizer::dateTime('2026/10/01 08:15', 'Waktu'));
        $this->assertSame('2026-10-01 10:30:00', ValueNormalizer::dateTime('01/10/2026 10:30', 'Waktu'));
        $this->assertSame('2026-10-01 00:00:00', ValueNormalizer::dateTime('1 Okt 2026', 'Waktu'));
        $this->assertSame('2026-10-01 08:15:00', ValueNormalizer::dateTime('01 Oktober 2026 08:15', 'Waktu'));
        $this->assertSame('2026-05-02 00:00:00', ValueNormalizer::dateTime('2 Mei 2026', 'Waktu'));
        $this->assertNull(ValueNormalizer::dateTime('', 'Waktu'));
        $this->assertNull(ValueNormalizer::dateTime(null, 'Waktu'));
    }

    public function test_dateTime_serial_excel(): void
    {
        // 46266 = 2026-09-01 (sistem tanggal Excel 1900)
        $this->assertSame('2026-09-01 00:00:00', ValueNormalizer::dateTime(46266, 'Waktu'));
        $this->assertSame('2026-09-01 12:00:00', ValueNormalizer::dateTime(46266.5, 'Waktu'));
    }

    public function test_dateTime_melempar_untuk_teks_tak_dikenal(): void
    {
        $this->expectException(RowInvalidException::class);
        ValueNormalizer::dateTime('bukan-tanggal', 'Waktu Pesanan Dibuat');
    }

    public function test_integer_dan_helper_publik(): void
    {
        $this->assertSame(3, ValueNormalizer::integer('3', 'Jumlah'));
        $this->assertNull(ValueNormalizer::integer('', 'Jumlah', true));
        $this->assertSame('Rp 1.500.000', format_rupiah(1500000));
        $this->assertSame('1.562', format_angka(1562));
        $this->assertSame('88,8%', format_persen(88.8));
        $this->assertSame('Oktober 2026', period_label_id(2026, 10));
        $this->assertSame('Okt 2026', period_label_short(2026, 10));
    }
}
