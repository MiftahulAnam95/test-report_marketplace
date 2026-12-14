<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Helper global Upload Center
|--------------------------------------------------------------------------
|
| Beberapa helper kecil dipakai oleh view dan service. Semua fungsi
| memeriksa keberadaannya agar tidak bentrok dengan helper Laravel.
|
*/

if (! function_exists('uc_config')) {
    /** Nilai konfigurasi Upload Center dengan tipe yang sudah dinormalisasi. */
    function uc_config(string $key, mixed $default = null): mixed
    {
        return config('upload_center.'.$key, $default);
    }
}

if (! function_exists('h')) {
    /** Escape teks untuk konteks HTML (atribut maupun isi elemen). */
    function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (! function_exists('format_bytes')) {
    /** Ukuran file dalam format manusiawi, misalnya "1,25 MB". */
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

if (! function_exists('format_angka')) {
    /** Angka dengan pemisah ribuan gaya Indonesia. */
    function format_angka(int|float|null $number): string
    {
        return number_format((float) ($number ?? 0), 0, ',', '.');
    }
}

if (! function_exists('asset_version')) {
    /** Versi cache-busting berbasis isi file aset publik. */
    function asset_version(string $relative): string
    {
        $path = public_path($relative);

        return is_readable($path) ? substr(hash_file('sha256', $path), 0, 12) : '1';
    }
}

if (! function_exists('upload_center_path')) {
    /**
     * Path absolut folder kerja Upload Center.
     *
     * Detail hasil parsing kini di MySQL; 'results' hanya dipakai untuk
     * kompatibilitas berkas lama dan toolbox diagnostik.
     */
    function upload_center_path(string $key): string
    {
        return match ($key) {
            'uploads' => storage_path('app/'.uc_config('paths.uploads', 'uploads')),
            'results' => storage_path('app/'.uc_config('paths.results', 'results')),
            'log' => storage_path('logs/upload_log.txt'),
            default => storage_path('app/'.$key),
        };
    }
}
