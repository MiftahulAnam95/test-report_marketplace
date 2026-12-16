<?php

namespace App\Services\Import;

use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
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
        $ext = self::extension($this->absolutePath);
        if (! is_file($this->absolutePath)) {
            throw new RuntimeException('File tidak ditemukan: '.basename($this->absolutePath));
        }

        if ($ext === 'csv' || $ext === 'txt') {
            yield from $this->csvRows();

            return;
        }

        yield from $this->spreadsheetRows($ext);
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
    private function spreadsheetRows(string $ext): \Generator
    {
        if (! class_exists(IOFactory::class)) {
            throw new RuntimeException('PhpSpreadsheet belum terpasang. Jalankan composer install.');
        }
        $reader = match ($ext) {
            'xlsx' => new XlsxReader(),
            'xls' => new XlsReader(),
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
