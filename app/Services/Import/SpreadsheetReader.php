<?php

namespace App\Services\Import;

use PhpOffice\PhpSpreadsheet\Reader\Html as HtmlReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Reader\Xml as XmlReader;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Pembaca file laporan (xlsx, xls, csv) menjadi baris-baris array nilai mentah.
 * Tidak tahu apa-apa soal aturan bisnis — hanya membaca tabel.
 */
class SpreadsheetReader
{
    public function __construct(private readonly string $absolutePath) {}

    public static function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    /**
     * Iterasi semua baris sebagai array 0-based (kolom A = 0), hanya nilai.
     *
     * @return \Generator<int, array<int, mixed>>
     */
    public function rows(): \Generator
    {
        if (! is_file($this->absolutePath)) {
            throw new RuntimeException('File tidak ditemukan: '.basename($this->absolutePath));
        }

        // Deteksi format dari ISI file, bukan ekstensi: file ekspor (mis. return)
        // sering berupa XLSX/CSV/HTML yang namanya .xls — paksa pembaca Xls lalu
        // gagal dengan pesan "not recognised as an OLE file".
        $format = $this->detectFormat();

        if ($format === 'csv') {
            yield from $this->csvRows();

            return;
        }

        yield from $this->spreadsheetRows($format);
    }

    /**
     * Sniff format dari magic bytes / awal isi file.
     *
     * @return 'xlsx'|'xls'|'html'|'xml'|'csv'
     */
    private function detectFormat(): string
    {
        $head = (string) @file_get_contents($this->absolutePath, false, null, 0, 4096);
        if ($head === '') {
            return 'csv';
        }

        // ZIP (xlsx/ods) — PK\x03\x04 normal, PK\x05\x06 kosong, PK\x07\x08 spanned.
        if (str_starts_with($head, "PK\x03\x04") || str_starts_with($head, "PK\x05\x06") || str_starts_with($head, "PK\x07\x08")) {
            return 'xlsx';
        }
        // OLE2 compound file (xls lawas).
        if (str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return 'xls';
        }

        $probe = str_replace("\xEF\xBB\xBF", '', $head); // buang BOM UTF-8
        $low = strtolower(ltrim($probe));
        $first1k = substr($low, 0, 1024);
        if (str_starts_with($low, '<!doctype html') || str_starts_with($low, '<html') || str_contains($first1k, '<table')) {
            return 'html';
        }
        if (str_starts_with($low, '<?xml')) {
            // SpreadsheetML 2003; XML lain (template, dsb.) perlakukan sebagai teks.
            return str_contains($low, 'spreadsheetml') ? 'xml' : 'csv';
        }

        // Termasuk CSV/teks yang ekstensinya .xls/.xlsx.
        return 'csv';
    }

    /** @return \Generator<int, array<int, mixed>> */
    private function csvRows(): \Generator
    {
        $handle = fopen($this->absolutePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException('File CSV tidak bisa dibuka.');
        }
        try {
            $first = fgets($handle);
            if ($first === false) {
                return;
            }
            rewind($handle);
            // Buang BOM UTF-8.
            $contentStart = $first;
            if (str_starts_with($contentStart, "\xEF\xBB\xBF")) {
                fseek($handle, 3);
            }
            $delimiter = $this->detectDelimiter($first);
            $rowIndex = 0;
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== false) {
                if ($row === [null]) {
                    $rowIndex++;
                    continue;
                }
                $row = array_map(static function ($v) {
                    if (is_string($v)) {
                        // Konversi ke UTF-8 bila file memakai Windows-1252.
                        if (! mb_check_encoding($v, 'UTF-8')) {
                            $v = mb_convert_encoding($v, 'UTF-8', 'Windows-1252');
                        }
                    }

                    return $v;
                }, $row);
                yield $rowIndex => $row;
                $rowIndex++;
            }
        } finally {
            fclose($handle);
        }
    }

    private function detectDelimiter(string $line): string
    {
        $candidates = [',', ';', "\t", '|'];
        $best = ',';
        $bestCount = 0;
        foreach ($candidates as $c) {
            $count = substr_count($line, $c);
            if ($count > $bestCount) {
                $bestCount = $count;
                $best = $c;
            }
        }

        return $best;
    }

    /** @return \Generator<int, array<int, mixed>> */
    private function spreadsheetRows(string $format): \Generator
    {
        if (! class_exists(IOFactory::class)) {
            throw new RuntimeException('PhpSpreadsheet belum terpasang. Jalankan composer install.');
        }
        $reader = match ($format) {
            'xlsx' => new XlsxReader(),
            'xls' => new XlsReader(),
            'html' => new HtmlReader(),
            'xml' => new XmlReader(),
            default => IOFactory::createReaderForFile($this->absolutePath),
        };
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($this->absolutePath);

        try {
            $sheet = $spreadsheet->getSheet(0);
            yield from $this->sheetRows($sheet);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /** @return \Generator<int, array<int, mixed>> */
    private function sheetRows(Worksheet $sheet): \Generator
    {
        $highestRow = $sheet->getHighestDataRow();
        $highestCol = min($sheet->getHighestDataColumn() === '' ? 1 : \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn()), 100);
        for ($r = 1; $r <= $highestRow; $r++) {
            $row = [];
            for ($c = 1; $c <= $highestCol; $c++) {
                $row[] = $sheet->getCell([$c, $r])->getValue();
            }
            // Pangkas kolom kosong di belakang.
            while ($row !== [] && (end($row) === null || end($row) === '')) {
                array_pop($row);
            }
            yield $r - 1 => $row;
        }
    }
}
