<?php

declare(strict_types=1);

namespace App\Services;

use Generator;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Validasi struktural baris CSV/XLSX.
 *
 * Aturan yang dipertahankan dari versi PHP murni:
 *  - baris pertama setiap sheet/CSV adalah header;
 *  - header tidak boleh kosong, duplikat, atau melebihi batas kolom;
 *  - baris kosong, jumlah kolom tidak cocok, dan cell error Excel dicatat gagal;
 *  - batas row/kolom/cell diberlakukan agar memory server aman.
 *
 * Semua nilai sel ditampilkan sebagai teks dan tidak dievaluasi sebagai HTML.
 */
final class RowParser
{
    private int $rowLimit;

    private int $columnLimit;

    private int $cellLimit;

    private int $xlsxByteLimit;

    public function __construct(
        private readonly ExcelStatus $excelStatus,
    ) {
        $this->rowLimit = (int) uc_config('row_limit', 250000);
        $this->columnLimit = (int) uc_config('column_limit', 1024);
        $this->cellLimit = (int) uc_config('cell_limit', 500000);
        $this->xlsxByteLimit = (int) uc_config('xlsx_uncompressed_limit', 128 * 1024 * 1024);
    }

    /**
     * @return list<array{0:int,1:list<mixed>,2:list<int>}>|Generator
     */
    public function csvRows(string $path): Generator
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('CSV tidak bisa dibaca.');
        }

        try {
            $bom = (string) fread($handle, 3);
            $offset = $bom === "\xEF\xBB\xBF" ? 3 : 0;

            // Delimiter dipilih dari jumlah kolom terbanyak pada record pertama.
            $delimiter = ',';
            $maxColumns = 0;
            foreach ([',', ';', "\t"] as $candidate) {
                fseek($handle, $offset);
                $fields = fgetcsv($handle, 0, $candidate, '"', '');
                $count = is_array($fields) ? count($fields) : 0;
                if ($count > $maxColumns) {
                    $maxColumns = $count;
                    $delimiter = $candidate;
                }
            }

            fseek($handle, $offset);
            $row = 0;
            while (($fields = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $errors = [];
                foreach ($fields as $index => $cell) {
                    if (is_string($cell) && ! preg_match('//u', $cell)) {
                        $errors[] = 'INVALID_UTF8@'.($index + 1);
                    }
                }
                yield [++$row, $fields, $errors];
            }

            if (! feof($handle)) {
                throw new RuntimeException('CSV berhenti sebelum EOF.');
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Membaca XLSX lewat PhpSpreadsheet dan meneruskan setiap row ke callback.
     *
     * @param  callable(string,array{0:int,1:list<mixed>,2:list<int>}):void  $emit
     * @param  callable(int):void  $setTotal
     */
    public function parseExcel(string $path, callable $emit, callable $setTotal): void
    {
        $status = $this->excelStatus->check();
        if (! $status['ready']) {
            throw new RuntimeException($status['message']);
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('XLSX tidak valid.');
        }

        try {
            $uncompressed = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false) {
                    throw new RuntimeException('ZIP tidak dapat dibaca.');
                }
                $uncompressed += (int) $stat['size'];
                if ($uncompressed > $this->xlsxByteLimit) {
                    throw new RuntimeException('Batas dekompresi XLSX 128 MiB terlampaui.');
                }
            }
        } finally {
            $zip->close();
        }

        $reader = new Xlsx;
        $reader->setReadDataOnly(true);

        $cells = 0;
        foreach ($reader->listWorksheetInfo($path) as $sheet) {
            $cells += (int) $sheet['totalRows'] * (int) $sheet['totalColumns'];
            if ((int) $sheet['totalRows'] > $this->rowLimit
                || (int) $sheet['totalColumns'] > $this->columnLimit
                || $cells > $this->cellLimit) {
                throw new RuntimeException('Batas 500.000 posisi cell workbook / row / kolom terlampaui.');
            }
        }

        $book = $reader->load($path);

        try {
            $total = 0;
            foreach ($book->getWorksheetIterator() as $worksheet) {
                $total += max(0, $worksheet->getHighestDataRow() - 1);
            }
            $setTotal($total);

            foreach ($book->getWorksheetIterator() as $worksheet) {
                $height = $worksheet->getHighestDataRow();
                $width = Coordinate::columnIndexFromString($worksheet->getHighestDataColumn());
                if ($height > $this->rowLimit || $width > $this->columnLimit || $height * $width > $this->cellLimit) {
                    throw new RuntimeException('Dimensi sheet melebihi batas.');
                }

                $rows = (static function () use ($worksheet, $height, $width): Generator {
                    for ($row = 1; $row <= $height; $row++) {
                        $values = [];
                        $errors = [];
                        for ($column = 1; $column <= $width; $column++) {
                            $address = Coordinate::stringFromColumnIndex($column).$row;
                            if (! $worksheet->cellExists($address)) {
                                $values[] = null;

                                continue;
                            }
                            $cell = $worksheet->getCell($address);
                            $values[] = $cell->getValue();
                            if ($cell->getDataType() === DataType::TYPE_ERROR) {
                                $errors[] = $column;
                            }
                        }
                        yield [$row, $values, $errors];
                    }
                })();

                $this->parseRows($worksheet->getTitle(), $rows, true, $emit);
            }
        } finally {
            $book->disconnectWorksheets();
        }
    }

    /**
     * Validasi setiap row dan teruskan hasilnya ke callback.
     *
     * @param  iterable<int,array{0:int,1:list<mixed>,2:list<int>}>  $rows
     * @param  callable(string,string,int,string,list<string>,list<mixed>):void  $emit
     */
    public function parseRows(string $sheet, iterable $rows, bool $excel, callable $emit): void
    {
        $header = null;

        foreach ($rows as [$number, $values, $errors]) {
            if ($number > $this->rowLimit) {
                throw new RuntimeException('Batas row terlampaui.');
            }

            if ($header === null) {
                $header = $excel ? $this->trimCells($values) : $values;
                $names = array_map(static function ($value): string {
                    $text = trim((string) $value);

                    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
                }, $header);

                if ($header === []
                    || count($header) > $this->columnLimit
                    || in_array('', $names, true)
                    || count(array_unique($names)) !== count($names)
                    || $errors !== []) {
                    throw new RuntimeException('Header kosong, duplikat, terlalu lebar atau invalid pada sheet '.$sheet);
                }

                $emit('HEADER_OK', $sheet, $number, count($header).' kolom', $header, []);

                continue;
            }

            $columnCount = count($excel ? $this->trimCells($values) : $values);
            $expected = count($header);
            $reason = match (true) {
                count($values) > $this->columnLimit => 'COLUMN_LIMIT: terlalu banyak kolom',
                $this->isEmptyRow($values) => 'EMPTY_ROW: baris kosong',
                $excel ? $columnCount > $expected : $columnCount !== $expected => "COLUMN_MISMATCH: expected=$expected, actual=$columnCount",
                $errors !== [] => 'CELL_ERROR: '.implode(',', array_slice($errors, 0, 20)),
                default => '',
            };

            $emit(
                $reason !== '' ? 'ROW_FAILED' : 'ROW_SUCCESS',
                $sheet,
                $number,
                $reason !== '' ? $reason : 'Parsed & basic validation passed',
                $header,
                $values,
            );
        }

        if ($header === null) {
            throw new RuntimeException('Header tidak ditemukan pada '.$sheet);
        }
    }

    private function isEmptyRow(array $values): bool
    {
        return array_filter($values, fn ($value): bool => ! $this->isBlank($value)) === [];
    }

    private function isBlank(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private function trimCells(array $values): array
    {
        while ($values !== [] && $this->isBlank($values[count($values) - 1])) {
            array_pop($values);
        }

        return $values;
    }
}
