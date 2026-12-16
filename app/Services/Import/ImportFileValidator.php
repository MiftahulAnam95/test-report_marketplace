<?php

namespace App\Services\Import;

use Illuminate\Http\UploadedFile;

/**
 * Validasi file sebelum diproses: ekstensi, ukuran, hash, jenis file, header.
 */
class ImportFileValidator
{
    /**
     * Validasi ringan (sebelum file disimpan).
     *
     * @return array<int, string> daftar kesalahan (kosong = valid)
     */
    public function validateUpload(UploadedFile $upload): array
    {
        $errors = [];
        $ext = strtolower((string) $upload->getClientOriginalExtension());
        $allowed = (array) config('marketplace.import.allowed_extensions', ['xlsx', 'xls', 'csv']);
        if (! in_array($ext, $allowed, true)) {
            $errors[] = 'Ekstensi file .'.($ext ?: '?').' tidak didukung. Gunakan: '.implode(', ', $allowed).'.';
        }
        $max = (int) config('marketplace.import.max_file_bytes', 100 * 1024 * 1024);
        if ($upload->getSize() > $max) {
            $errors[] = 'Ukuran file melebihi batas '.format_bytes($max).'.';
        }
        if (! $upload->isValid()) {
            $errors[] = 'File gagal diunggah ke server (kode '.$upload->getError().').';
        }

        return $errors;
    }

    /**
     * Validasi isi file: cari baris header yang cocok dengan jenis file.
     *
     * @return array{ok: bool, header_index: ?int, map: array<string,int>, missing: array<int,string>, found: array<int,string>, extras: array<int,string>, message: ?string}
     */
    public function validateHeader(string $absolutePath, string $fileType): array
    {
        $reader = new SpreadsheetReader($absolutePath);
        $first = [];
        foreach ($reader->rows() as $i => $row) {
            $first[$i] = $row;
            if ($i + 1 >= 20) {
                break;
            }
        }

        $match = \App\Imports\BaseImportParser::findHeaderRow($fileType, $first);
        if ($match === null) {
            $spec = HeaderMatcher::spec($fileType);
            $best = null;
            foreach ($first as $row) {
                if (! is_array($row) || $row === []) {
                    continue;
                }
                $m = HeaderMatcher::match($fileType, $row);
                if ($best === null || count($m['found']) > count($best['found'])) {
                    $best = $m;
                }
            }
            $missingList = $best['missing'] ?? $spec['required'];
            $label = (string) config('marketplace.file_types.'.$fileType.'.label', $fileType);

            return [
                'ok' => false,
                'header_index' => null,
                'map' => [],
                'missing' => $missingList,
                'found' => $best['found'] ?? [],
                'extras' => [],
                'message' => "Header file tidak sesuai dengan jenis {$label}. Kolom wajib yang tidak ditemukan: ".implode(', ', $missingList).'.',
            ];
        }

        return [
            'ok' => true,
            'header_index' => $match['index'],
            'map' => $match['map'],
            'missing' => [],
            'found' => $match['found'],
            'extras' => $match['extras'],
            'message' => null,
        ];
    }
}
