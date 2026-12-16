<?php

namespace App\Services\Import;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Normalisasi nilai sel Excel/CSV: tanggal, angka (format Indonesia & US), teks.
 */
class ValueNormalizer
{
    /** Teks bersih; null bila kosong. */
    public static function text(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }
        $text = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');
        $text = str_replace(["\u{00A0}", "\u{200B}"], ' ', $text);

        return $text === '' ? null : trim($text);
    }

    /**
     * Tanggal → 'Y-m-d H:i:s' atau null. Melempar RowInvalidException bila
     * teks tidak bisa dipahami (bukan kosong).
     */
    public static function dateTime(mixed $value, string $column): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->format('Y-m-d H:i:s');
        }
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
            // Serial tanggal Excel (1900 date system): 1 = 1900-01-01.
            if ($number >= 1 && $number <= 80000) {
                return self::excelSerialToDate($number);
            }
            // Format YYYYMMDD
            if (is_int($value) && $value >= 19000101 && $value <= 21991231) {
                $str = (string) $value;
                $dt = CarbonImmutable::createFromFormat('Ymd', $str);
                if ($dt !== false) {
                    return $dt->format('Y-m-d 00:00:00');
                }
            }
            throw new RowInvalidException('TANGGAL_TIDAK_VALID', "Kolom {$column}: nilai tanggal tidak dikenali.", $column, (string) $value);
        }

        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (is_numeric($text) && str_contains($text, '.') === false && (float) $text >= 1 && (float) $text <= 80000) {
            // Serial Excel dalam bentuk teks (mis. "46266.345").
            return self::excelSerialToDate((float) $text);
        }

        // Nama bulan Indonesia (Mei, Agu, Okt, Des, ...) → Inggris agar bisa diparse.
        $text = self::normalizeIndonesianMonths($text);

        $formats = [
            'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d', 'Y/m/d H:i:s', 'Y/m/d H:i', 'Y/m/d',
            'd/m/Y H:i:s', 'd/m/Y H:i', 'd/m/Y', 'd-m-Y H:i:s', 'd-m-Y H:i', 'd-m-Y',
            'd.m.Y H:i:s', 'd.m.Y H:i', 'd.m.Y',
            'd M Y H:i', 'd M Y', 'd F Y H:i', 'd F Y', 'M d, Y H:i', 'M d, Y', 'F d, Y',
            'Y-m-d\TH:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s.u',
        ];
        foreach ($formats as $format) {
            try {
                $dt = CarbonImmutable::createFromFormat('!'.$format, $text);
            } catch (\Throwable) {
                $dt = false;
            }
            if ($dt instanceof CarbonImmutable) {
                $errors = CarbonImmutable::getLastErrors();
                if ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) {
                    return $dt->format('Y-m-d H:i:s');
                }
            }
        }
        // Coba parser bebas (mis. "1 Okt 2026 08.15").
        try {
            $dt = CarbonImmutable::parse($text);
            if ($dt->year >= 1990 && $dt->year <= 2200) {
                return $dt->format('Y-m-d H:i:s');
            }
        } catch (\Throwable) {
        }

        throw new RowInvalidException('TANGGAL_TIDAK_VALID', "Kolom {$column}: format tanggal tidak dikenali (\"{$text}\").", $column, $text);
    }

    /** Ganti nama bulan Indonesia menjadi Inggris (hanya kata utuh). */
    private static function normalizeIndonesianMonths(string $text): string
    {
        static $map = [
            'januari' => 'January', 'februari' => 'February', 'maret' => 'March', 'april' => 'April',
            'mei' => 'May', 'juni' => 'June', 'juli' => 'July', 'agustus' => 'August',
            'september' => 'September', 'oktober' => 'October', 'november' => 'November', 'desember' => 'December',
            'agu' => 'Aug', 'agt' => 'Aug', 'okt' => 'Oct', 'des' => 'Dec',
        ];
        $result = preg_replace_callback('/\b[\p{L}]+\b/u', static function (array $m) use ($map): string {
            $lower = mb_strtolower($m[0]);

            return $map[$lower] ?? $m[0];
        }, $text);

        return $result ?? $text;
    }

    private static function excelSerialToDate(float $serial): string
    {
        // Excel: hari 1 = 1900-01-01, tetapi ada bug tahun kabisat 1900 (serial 60 = 1900-02-29 palsu).
        $days = (int) floor($serial);
        $seconds = (int) round(($serial - $days) * 86400);
        if ($days >= 61) {
            $base = CarbonImmutable::create(1899, 12, 30, 0, 0, 0)->addDays($days);
        } else {
            $base = CarbonImmutable::create(1899, 12, 31, 0, 0, 0)->addDays($days);
        }

        return $base->addSeconds($seconds)->format('Y-m-d H:i:s');
    }

    /**
     * Angka desimal (string format Indonesia/US maupun numerik) → string desimal '12345.67'.
     */
    public static function decimal(mixed $value, string $column, bool $nullable = false): ?string
    {
        if ($value === null) {
            return $nullable ? null : '0.00';
        }
        if (is_int($value) || is_float($value)) {
            return number_format((float) $value, 2, '.', '');
        }

        $text = trim((string) $value);
        if ($text === '') {
            return $nullable ? null : '0.00';
        }
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $text, $m) === 1) {
            $negative = true;
            $text = $m[1];
        }
        $text = preg_replace('/[^0-9,.\-]/', '', $text) ?? '';
        if ($text === '' || $text === '-' || $text === '.' || $text === ',') {
            if ($nullable) {
                return null;
            }
            throw new RowInvalidException('ANGKA_TIDAK_VALID', "Kolom {$column}: nilai bukan angka.", $column, (string) $value);
        }
        if (str_starts_with($text, '-')) {
            $negative = ! $negative;
            $text = substr($text, 1);
        }

        $hasComma = str_contains($text, ',');
        $hasDot = str_contains($text, '.');

        if ($hasComma && $hasDot) {
            if (strrpos($text, ',') > strrpos($text, '.')) {
                // 1.234.567,89 (Indonesia)
                $text = str_replace('.', '', $text);
                $text = str_replace(',', '.', $text);
            } else {
                // 1,234,567.89 (US)
                $text = str_replace(',', '', $text);
            }
        } elseif ($hasComma) {
            $parts = explode(',', $text);
            if (count($parts) > 2 || (strlen(end($parts)) === 3 && strpos($text, ',') !== false && preg_match('/^\d{1,3}(,\d{3})+$/', $text) === 1)) {
                // 1,234,567 → ribuan US
                $text = str_replace(',', '', $text);
            } else {
                // 1234,56 → desimal Indonesia
                $text = str_replace(',', '.', $text);
            }
        } elseif ($hasDot) {
            if (preg_match('/^\d{1,3}(\.\d{3})+$/', $text) === 1) {
                // 1.234.567 → ribuan Indonesia
                $text = str_replace('.', '', $text);
            }
        }

        if (! is_numeric($text)) {
            if ($nullable) {
                return null;
            }
            throw new RowInvalidException('ANGKA_TIDAK_VALID', "Kolom {$column}: nilai bukan angka (\"".self::text($value).'").', $column, (string) $value);
        }

        $number = (float) $text;
        if ($negative) {
            $number = -abs($number);
        }

        return number_format($number, 2, '.', '');
    }

    public static function integer(mixed $value, string $column, bool $nullable = false): ?int
    {
        $decimal = self::decimal($value, $column, $nullable);

        return $decimal === null ? null : (int) round((float) $decimal);
    }
}
