<?php

namespace App\Imports;

use App\Services\Import\HeaderMatcher;
use App\Services\Import\RowInvalidException;
use App\Services\Import\ValueNormalizer;

/**
 * Dasar parser file laporan Shopee. Tiap jenis file punya parser sendiri
 * karena struktur kolomnya berbeda (lihat config marketplace.headers).
 */
abstract class BaseImportParser
{
    abstract public function fileType(): string;

    /**
     * Baca baris mentah (0-based) + peta kolom (nama kanonik → indeks) menjadi
     * array ternormalisasi. Melempar RowInvalidException untuk nilai rusak.
     *
     * @param  array<int, mixed>  $raw
     * @param  array<string, int>  $map
     * @return array<string, mixed>
     */
    abstract public function parse(array $raw, array $map): array;

    /** @param array<int,mixed> $raw @param array<string,int> $map */
    protected function cell(array $raw, array $map, string $canonical): mixed
    {
        if (! array_key_exists($canonical, $map)) {
            return null;
        }

        return $raw[$map[$canonical]] ?? null;
    }

    protected function reqText(array $raw, array $map, string $canonical): string
    {
        $value = ValueNormalizer::text($this->cell($raw, $map, $canonical));
        if ($value === null) {
            throw new RowInvalidException('WAJIB_ISI', "Kolom {$canonical} kosong.", $canonical, null);
        }

        return $value;
    }

    protected function optText(array $raw, array $map, string $canonical): ?string
    {
        return ValueNormalizer::text($this->cell($raw, $map, $canonical));
    }

    protected function reqDateTime(array $raw, array $map, string $canonical): string
    {
        $value = ValueNormalizer::dateTime($this->cell($raw, $map, $canonical), $canonical);
        if ($value === null) {
            throw new RowInvalidException('WAJIB_ISI', "Kolom {$canonical} kosong.", $canonical, null);
        }

        return $value;
    }

    protected function optDateTime(array $raw, array $map, string $canonical): ?string
    {
        return ValueNormalizer::dateTime($this->cell($raw, $map, $canonical), $canonical);
    }

    protected function reqDecimal(array $raw, array $map, string $canonical): string
    {
        $value = ValueNormalizer::decimal($this->cell($raw, $map, $canonical), $canonical, false);
        if ($value === null) {
            throw new RowInvalidException('WAJIB_ISI', "Kolom {$canonical} kosong.", $canonical, null);
        }

        return $value;
    }

    protected function optDecimal(array $raw, array $map, string $canonical): ?string
    {
        return ValueNormalizer::decimal($this->cell($raw, $map, $canonical), $canonical, true);
    }

    /** Deteksi header dari beberapa baris awal; kembalikan [index, map] atau null. */
    public static function findHeaderRow(string $fileType, array $rows): ?array
    {
        $limit = (int) config('marketplace.import.header_scan_rows', 10);
        $best = null;
        foreach ($rows as $i => $row) {
            if ($i >= $limit) {
                break;
            }
            if (! is_array($row) || $row === []) {
                continue;
            }
            $match = HeaderMatcher::match($fileType, $row);
            if ($match['missing'] === []) {
                return ['index' => $i, 'map' => $match['map'], 'found' => $match['found'], 'extras' => $match['extras']];
            }
            if ($best === null || count($match['found']) > count($best['found'])) {
                $best = ['index' => $i, 'map' => $match['map'], 'found' => $match['found'], 'extras' => $match['extras'], 'missing' => $match['missing']];
            }
        }

        return null;
    }

    /** Apakah baris benar-benar kosong? */
    public function isEmptyRow(array $raw): bool
    {
        foreach ($raw as $v) {
            if ($v !== null && trim((string) $v) !== '') {
                return false;
            }
        }

        return true;
    }
}
