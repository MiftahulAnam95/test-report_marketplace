<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Status kesiapan PhpSpreadsheet dan ekstensi PHP yang dibutuhkan.
 *
 * Dipakai oleh dashboard (endpoint /api/health) dan oleh parser sebelum
 * membaca XLSX. CSV tetap dapat diproses tanpa PhpSpreadsheet.
 */
final class ExcelStatus
{
    /** Ekstensi yang diwajibkan PhpSpreadsheet untuk membaca XLSX. */
    private const REQUIRED_EXTENSIONS = [
        'ctype', 'dom', 'fileinfo', 'filter', 'gd', 'iconv', 'libxml',
        'mbstring', 'simplexml', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib',
    ];

    /**
     * @return array{ready: bool, php: string, installed: bool, missing: list<string>, message: string}
     */
    public function check(): array
    {
        $missing = array_values(array_filter(
            self::REQUIRED_EXTENSIONS,
            static fn (string $extension): bool => ! extension_loaded($extension),
        ));

        $installed = class_exists(\PhpOffice\PhpSpreadsheet\Reader\Xlsx::class);
        $problems = [];

        if (PHP_VERSION_ID < 80200) {
            $problems[] = 'PHP 8.2+ diperlukan';
        }
        if ($missing !== []) {
            $problems[] = 'Aktifkan ekstensi: '.implode(', ', $missing);
        }
        if (! $installed) {
            $problems[] = 'Jalankan composer install di root proyek';
        }

        return [
            'ready' => $problems === [],
            'php' => PHP_VERSION,
            'installed' => $installed,
            'missing' => $missing,
            'message' => $problems === []
                ? 'PhpSpreadsheet siap membaca XLSX.'
                : implode('. ', $problems).'.',
        ];
    }

    public function ready(): bool
    {
        return $this->check()['ready'];
    }
}
