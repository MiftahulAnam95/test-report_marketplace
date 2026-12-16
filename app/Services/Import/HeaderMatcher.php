<?php

namespace App\Services\Import;

/**
 * Pencocokan header file Shopee dengan daftar kolom kanonik (config marketplace.headers).
 */
class HeaderMatcher
{
    /** Normalisasi nama kolom: huruf kecil, hanya huruf/angka, spasi tunggal. */
    public static function normalize(string $value): string
    {
        $value = strtolower(trim($value));
        $value = str_replace(['&', '/', '\\', '-', '_', '.', ',', '(', ')', ':', '%'], ' ', $value);
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value) ?? '';

        return trim(preg_replace('/\s+/', ' ', $value) ?? '');
    }

    /**
     * @return array{required: array<int,string>, optional: array<int,string>, alias: array<string, array<int,string>>}
     */
    public static function spec(string $fileType): array
    {
        $spec = (array) config('marketplace.headers.'.$fileType, []);

        return [
            'required' => array_values((array) ($spec['required'] ?? [])),
            'optional' => array_values((array) ($spec['optional'] ?? [])),
            'alias' => (array) ($spec['alias'] ?? []),
        ];
    }

    /**
     * Cocokkan satu baris header (array index 0..n) dengan spesifikasi jenis file.
     *
     * @param  array<int, mixed>  $headerRow
     * @return array{map: array<string,int>, missing: array<int,string>, found: array<int,string>, extras: array<int,string>}
     */
    public static function match(string $fileType, array $headerRow): array
    {
        $spec = self::spec($fileType);
        $normalized = [];
        foreach ($headerRow as $index => $label) {
            $key = self::normalize((string) $label);
            if ($key !== '' && ! isset($normalized[$key])) {
                $normalized[$key] = (int) $index;
            }
        }

        $map = [];
        $missing = [];
        $found = [];

        $columns = array_merge($spec['required'], $spec['optional']);
        foreach ($columns as $canonical) {
            $candidates = array_merge([$canonical], (array) ($spec['alias'][$canonical] ?? []));
            $hit = null;
            foreach ($candidates as $candidate) {
                $key = self::normalize($candidate);
                if (isset($normalized[$key])) {
                    $hit = $normalized[$key];
                    break;
                }
            }
            if ($hit === null) {
                if (in_array($canonical, $spec['required'], true)) {
                    $missing[] = $canonical;
                }
            } else {
                $map[$canonical] = $hit;
                $found[] = $canonical;
            }
        }

        $usedIndices = array_flip($map);
        $extras = [];
        foreach ($normalized as $key => $index) {
            if (! isset($usedIndices[$index])) {
                $extras[] = $key;
            }
        }

        return ['map' => $map, 'missing' => $missing, 'found' => $found, 'extras' => $extras];
    }

    /** Berapa banyak kolom wajib yang cocok (untuk memilih baris header terbaik). */
    public static function score(string $fileType, array $headerRow): int
    {
        $result = self::match($fileType, $headerRow);

        return count($result['found']);
    }

    /** Semua kolom wajib ada? */
    public static function isValid(string $fileType, array $headerRow): bool
    {
        return self::match($fileType, $headerRow)['missing'] === [];
    }
}
