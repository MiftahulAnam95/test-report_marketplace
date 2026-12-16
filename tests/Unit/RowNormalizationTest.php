<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\RowBuffer;
use Tests\TestCase;

/**
 * Normalisasi nilai sel untuk proyeksi upload_row_values.
 */
final class RowNormalizationTest extends TestCase
{
    public function test_integer_string_is_projected_as_number(): void
    {
        $cell = RowBuffer::normalize('30');

        $this->assertSame('30', $cell['text']);
        $this->assertSame('30', $cell['num']);
        $this->assertNull($cell['date']);
    }

    public function test_indonesian_thousands_separator(): void
    {
        $this->assertSame('1234', RowBuffer::normalize('1.234')['num']);
        $this->assertSame('1234567', RowBuffer::normalize('1.234.567')['num']);
        $this->assertSame('1234.56', RowBuffer::normalize('1.234,56')['num']);
        $this->assertSame('12.5', RowBuffer::normalize('12,5')['num']);
    }

    public function test_plain_decimal_is_kept(): void
    {
        $this->assertSame('12.5', RowBuffer::normalize('12.5')['num']);
        $this->assertSame('-0.25', RowBuffer::normalize('-0,25')['num']);
    }

    public function test_non_numeric_and_empty_values(): void
    {
        $this->assertNull(RowBuffer::normalize(null));
        $this->assertNull(RowBuffer::normalize('   '));
        $this->assertNull(RowBuffer::normalize('Budi')['num']);
        $this->assertSame('Budi', RowBuffer::normalize('Budi')['text']);
        $this->assertSame('true', RowBuffer::normalize(true)['text']);
    }

    public function test_dates_are_detected(): void
    {
        $this->assertSame('2026-11-30', RowBuffer::normalize('2026-11-30')['date']);
        $this->assertSame('2026-11-30', RowBuffer::normalize('30/11/2026')['date']);
        $this->assertSame('2026-11-05', RowBuffer::normalize('5-11-2026')['date']);
        $this->assertNull(RowBuffer::normalize('32/13/2026')['date']);
    }

    public function test_very_long_numbers_do_not_break_decimal_column(): void
    {
        $cell = RowBuffer::normalize(str_repeat('9', 30));

        $this->assertNull($cell['num']);
        $this->assertSame(str_repeat('9', 30), $cell['text']);
    }

    public function test_column_name_normalization(): void
    {
        $this->assertSame('total penjualan', RowBuffer::normalizeName('  Total   Penjualan '));
    }
}
