<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Helper global Marketplace Sales Management System
|--------------------------------------------------------------------------
*/

if (! function_exists('h')) {
    /** Escape teks untuk HTML. */
    function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (! function_exists('format_angka')) {
    /** Angka bulat dengan pemisah ribuan Indonesia: 1.562 */
    function format_angka(int|float|null $number): string
    {
        return number_format((float) ($number ?? 0), 0, ',', '.');
    }
}

if (! function_exists('format_desimal')) {
    /** Angka desimal Indonesia: 1.562,50 */
    function format_desimal(int|float|null $number, int $decimals = 2): string
    {
        return number_format((float) ($number ?? 0), $decimals, ',', '.');
    }
}

if (! function_exists('format_rupiah')) {
    /** Rupiah tanpa desimal: Rp 1.562.000 */
    function format_rupiah(int|float|null $number): string
    {
        return 'Rp '.number_format(round((float) ($number ?? 0)), 0, ',', '.');
    }
}

if (! function_exists('format_persen')) {
    /** Persentase gaya Indonesia: 88,8% */
    function format_persen(int|float|null $value, int $decimals = 1): string
    {
        return number_format((float) ($value ?? 0), $decimals, ',', '.').'%';
    }
}

if (! function_exists('format_bytes')) {
    /** Ukuran file: 1,25 MB */
    function format_bytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1, ',', '.').' KB';
        }

        return number_format($bytes / 1048576, 2, ',', '.').' MB';
    }
}

if (! function_exists('asset_version')) {
    /** Cache-busting berbasis isi file aset publik. */
    function asset_version(string $relative): string
    {
        $path = public_path($relative);

        return is_readable($path) ? substr(hash_file('sha256', $path), 0, 12) : '1';
    }
}

if (! function_exists('mkt_config')) {
    function mkt_config(string $key, mixed $default = null): mixed
    {
        return config('marketplace.'.$key, $default);
    }
}

if (! function_exists('period_label_id')) {
    /** November 2026 */
    function period_label_id(int $year, int $month): string
    {
        static $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        return ($months[$month] ?? $month).' '.$year;
    }
}

if (! function_exists('month_label_id')) {
    /** Oktober — label bulan tanpa tahun (dropdown Bulan di filter bar). */
    function month_label_id(int $month): string
    {
        static $months = [1 => 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

        return $months[$month] ?? (string) $month;
    }
}

if (! function_exists('period_label_short')) {
    /** Nov 2026 */
    function period_label_short(int $year, int $month): string
    {
        static $months = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

        return ($months[$month] ?? $month).' '.$year;
    }
}
