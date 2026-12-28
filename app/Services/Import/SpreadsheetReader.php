<?php

namespace App\Services\Import;

use PhpOffice\PhpSpreadsheet\Reader\Html as HtmlReader;
use PhpOffice\PhpSpreadsheet\Reader\Xls as XlsReader;
use PhpOffice\PhpSpreadsheet\Reader\Xml as XmlReader;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Pembaca file laporan (xlsx, xls, csv) menjadi baris-baris array nilai mentah.
 * Tidak tahu apa-apa soal aturan bisnis — hanya membaca tabel.
 *
 * Fase 3: XLSX dibaca secara streaming (ZipArchive + XMLReader) alih-alih
 * memuat seluruh workbook ke memori lewat PhpSpreadsheet. PhpSpreadsheet
 * tetap dipakai untuk xls/html/xml/ods dan sebagai fallback bila struktur
 * XLSX di luar dugaan (gagal sebelum baris pertama terlanjur dibaca).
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
     * @param  int|null  $limit  batasi jumlah baris yang dihasilkan (validasi header)
     * @return \Generator<int, array<int, mixed>>
     */
    public function rows(?int $limit = null): \Generator
    {
        if (! is_file($this->absolutePath)) {
            throw new RuntimeException('File tidak ditemukan: '.basename($this->absolutePath));
        }

        // Deteksi format dari ISI file, bukan ekstensi: file ekspor (mis. return)
        // sering berupa XLSX/CSV/HTML yang namanya .xls — paksa pembaca Xls lalu
        // gagal dengan pesan "not recognised as an OLE file".
        $format = $this->detectFormat();

        if ($format === 'csv') {
            yield from $this->csvRows($limit);

            return;
        }

        if ($format === 'xlsx') {
            yield from $this->xlsxRows($limit);

            return;
        }

        yield from $this->spreadsheetRows($format, $limit);
    }

    /**
     * Sniff format dari magic bytes / awal isi file.
     *
     * @return 'xlsx'|'xls'|'html'|'xml'|'csv'
     */
    private function detectFormat(): string
    {
        $head = (string) @file_get_contents($this->absolutePath, false, null, 0, 4096);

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
    private function csvRows(?int $limit): \Generator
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
            $yielded = 0;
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
                $yielded++;
                if ($limit !== null && $yielded >= $limit) {
                    return;
                }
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

    // ------------------------------------------------------------- XLSX streaming

    /**
     * Streaming XLSX dengan fallback: bila parser streaming gagal SEBELUM
     * baris pertama dihasilkan, lanjutkan dengan PhpSpreadsheet agar file
     * aneh tetap bisa diproses. Kegagalan di tengah jalan dilempar apa adanya
     * (lebih baik gagal jelas daripada baris terduplikasi).
     *
     * @return \Generator<int, array<int, mixed>>
     */
    private function xlsxRows(?int $limit): \Generator
    {
        $yielded = 0;
        try {
            foreach ($this->streamXlsxRows() as $i => $row) {
                yield $i => $row;
                $yielded++;
                if ($limit !== null && $yielded >= $limit) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            if ($yielded > 0) {
                throw $e;
            }
            yield from $this->spreadsheetRows('xlsx', $limit);
        }
    }

    /** @return \Generator<int, array<int, mixed>> */
    private function streamXlsxRows(): \Generator
    {
        if (! class_exists(\ZipArchive::class)) {
            throw new RuntimeException('Ext-zip tidak tersedia untuk membaca XLSX secara streaming.');
        }

        $zip = new \ZipArchive();
        if ($zip->open($this->absolutePath) !== true) {
            throw new RuntimeException('File XLSX tidak bisa dibuka sebagai arsip ZIP.');
        }

        $tmpFiles = [];
        try {
            $sheetEntry = $this->xlsxFirstSheetEntry($zip, $tmpFiles);
            $sharedStrings = $this->xlsxSharedStrings($zip, $tmpFiles);
            $sheetPath = $this->extractZipEntry($zip, $sheetEntry, $tmpFiles);

            yield from $this->parseWorksheetXml($sheetPath, $sharedStrings);
        } finally {
            $zip->close();
            foreach ($tmpFiles as $tmp) {
                @unlink($tmp);
            }
        }
    }

    /** @param array<int,string> $tmpFiles diisi jejak file temp untuk dibersihkan pemanggil */
    private function extractZipEntry(\ZipArchive $zip, string $entry, array &$tmpFiles): string
    {
        if ($zip->statName($entry) === false) {
            throw new RuntimeException('Bagian XLSX tidak ditemukan: '.$entry);
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mkt_xlsx_');
        if ($tmp === false) {
            throw new RuntimeException('Tidak bisa membuat file temp untuk membaca XLSX.');
        }
        $tmpFiles[] = $tmp;

        $in = $zip->getStream($entry);
        $out = fopen($tmp, 'wb');
        if ($in === false || $out === false) {
            throw new RuntimeException('Tidak bisa mengekstrak bagian XLSX: '.$entry);
        }
        try {
            stream_copy_to_stream($in, $out);
        } finally {
            fclose($in);
            fclose($out);
        }

        return $tmp;
    }

    private function xmlReaderFor(string $path): \XMLReader
    {
        $xr = new \XMLReader();
        $flags = LIBXML_NONET | (defined('LIBXML_COMPACT') ? LIBXML_COMPACT : 0);
        if (! $xr->open($path, null, $flags)) {
            throw new RuntimeException('XML XLSX tidak bisa dibuka.');
        }

        return $xr;
    }

    /** @param array<int,string> $tmpFiles */
    private function xlsxFirstSheetEntry(\ZipArchive $zip, array &$tmpFiles): string
    {
        $workbookPath = $this->extractZipEntry($zip, 'xl/workbook.xml', $tmpFiles);
        $firstSheetId = null;
        $xr = $this->xmlReaderFor($workbookPath);
        try {
            while ($xr->read()) {
                if ($xr->nodeType === \XMLReader::ELEMENT && $xr->localName === 'sheet') {
                    $firstSheetId = $xr->getAttributeNS('id', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships')
                        ?? $xr->getAttribute('r:id')
                        ?? $xr->getAttribute('id');
                    break;
                }
            }
        } finally {
            $xr->close();
        }

        $relsPath = $this->extractZipEntry($zip, 'xl/_rels/workbook.xml.rels', $tmpFiles);
        $targets = [];
        $firstWorksheetTarget = null;
        $xr = $this->xmlReaderFor($relsPath);
        try {
            while ($xr->read()) {
                if ($xr->nodeType === \XMLReader::ELEMENT && $xr->localName === 'Relationship') {
                    $id = $xr->getAttribute('Id');
                    $target = (string) $xr->getAttribute('Target');
                    $type = (string) $xr->getAttribute('Type');
                    if ($id !== null && $id !== '') {
                        $targets[$id] = $target;
                    }
                    if ($firstWorksheetTarget === null && str_ends_with($type, '/worksheet')) {
                        $firstWorksheetTarget = $target;
                    }
                }
            }
        } finally {
            $xr->close();
        }

        $target = ($firstSheetId !== null && isset($targets[$firstSheetId]))
            ? $targets[$firstSheetId]
            : ($firstWorksheetTarget ?? 'worksheets/sheet1.xml');

        $target = rawurldecode(ltrim($target, '/'));
        if (! str_starts_with($target, 'xl/')) {
            $target = 'xl/'.$target;
        }

        return $target;
    }

    /**
     * @param  array<int,string>  $tmpFiles
     * @return array<int, string>
     */
    private function xlsxSharedStrings(\ZipArchive $zip, array &$tmpFiles): array
    {
        if ($zip->statName('xl/sharedStrings.xml') === false) {
            return [];
        }

        $path = $this->extractZipEntry($zip, 'xl/sharedStrings.xml', $tmpFiles);
        $strings = [];
        $xr = $this->xmlReaderFor($path);
        try {
            $current = '';
            $inSi = false;
            $phoneticDepth = 0;
            while ($xr->read()) {
                if ($xr->nodeType === \XMLReader::ELEMENT) {
                    if ($xr->localName === 'rPh') {
                        $phoneticDepth++;
                    } elseif ($xr->localName === 't' && $inSi && $phoneticDepth === 0) {
                        $current .= $xr->readString();
                    } elseif ($xr->localName === 'si') {
                        $inSi = true;
                        $current = '';
                        if ($xr->isEmptyElement) {
                            $strings[] = '';
                            $inSi = false;
                        }
                    }
                } elseif ($xr->nodeType === \XMLReader::END_ELEMENT) {
                    if ($xr->localName === 'rPh') {
                        $phoneticDepth = max(0, $phoneticDepth - 1);
                    } elseif ($xr->localName === 'si' && $inSi) {
                        $strings[] = $current;
                        $inSi = false;
                    }
                }
            }
        } finally {
            $xr->close();
        }

        return $strings;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return \Generator<int, array<int, mixed>>
     */
    private function parseWorksheetXml(string $path, array $sharedStrings): \Generator
    {
        $xr = $this->xmlReaderFor($path);
        try {
            $expectedRow = 1;
            while ($xr->read()) {
                if ($xr->nodeType !== \XMLReader::ELEMENT || $xr->localName !== 'row') {
                    continue;
                }

                $rowAttr = $xr->getAttribute('r');
                $rowNum = $rowAttr !== null && $rowAttr !== '' ? (int) $rowAttr : $expectedRow;

                // Baris kosong yang tidak ditulis Excel sama sekali tetap
                // di-yield sebagai [] agar nomor baris sama seperti pembaca lama.
                while ($expectedRow < $rowNum) {
                    yield $expectedRow - 1 => [];
                    $expectedRow++;
                }

                if ($xr->isEmptyElement) {
                    yield $rowNum - 1 => [];
                    $expectedRow = $rowNum + 1;

                    continue;
                }

                $cells = [];
                $nextCol = 1;
                while ($xr->read()) {
                    if ($xr->nodeType === \XMLReader::END_ELEMENT && $xr->localName === 'row') {
                        break;
                    }
                    if ($xr->nodeType !== \XMLReader::ELEMENT || $xr->localName !== 'c') {
                        continue;
                    }

                    $col = $this->columnIndexFromRef($xr->getAttribute('r')) ?? $nextCol;
                    $nextCol = $col + 1;
                    $type = $xr->getAttribute('t');
                    $valueText = null;
                    $inlineText = '';

                    if (! $xr->isEmptyElement) {
                        $inInline = false;
                        while ($xr->read()) {
                            if ($xr->nodeType === \XMLReader::END_ELEMENT && $xr->localName === 'c') {
                                break;
                            }
                            if ($xr->nodeType !== \XMLReader::ELEMENT) {
                                continue;
                            }
                            if ($xr->localName === 'v') {
                                $valueText = $xr->readString();
                            } elseif ($xr->localName === 'is') {
                                $inInline = true;
                            } elseif ($xr->localName === 't' && $inInline) {
                                $inlineText .= $xr->readString();
                            }
                        }
                    }

                    if ($col <= 100) {
                        $cells[$col - 1] = $this->xlsxCellValue($type, $valueText, $inlineText, $sharedStrings);
                    }
                }

                if ($cells === []) {
                    yield $rowNum - 1 => [];

                    $expectedRow = $rowNum + 1;

                    continue;
                }

                $row = [];
                $maxCol = max(array_keys($cells));
                for ($c = 0; $c <= $maxCol; $c++) {
                    $row[] = $cells[$c] ?? null;
                }
                // Pangkas kolom kosong di belakang (sama seperti pembaca lama).
                while ($row !== [] && (end($row) === null || end($row) === '')) {
                    array_pop($row);
                }

                yield $rowNum - 1 => $row;
                $expectedRow = $rowNum + 1;
            }
        } finally {
            $xr->close();
        }
    }

    private function columnIndexFromRef(?string $ref): ?int
    {
        if ($ref === null || $ref === '') {
            return null;
        }
        $letters = '';
        $len = strlen($ref);
        for ($i = 0; $i < $len; $i++) {
            $ch = $ref[$i];
            if (($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z')) {
                $letters .= $ch;
            } else {
                break;
            }
        }
        if ($letters === '') {
            return null;
        }
        $col = 0;
        foreach (str_split(strtoupper($letters)) as $ch) {
            $col = $col * 26 + (ord($ch) - 64);
        }

        return $col;
    }

    /**
     * Nilai mentah sel worksheet. Angka dibiarkan sebagai string persis dari
     * XML (presisi penuh; ValueNormalizer memang menangani string numerik,
     * termasuk serial tanggal Excel).
     *
     * @param  array<int, string>  $sharedStrings
     */
    private function xlsxCellValue(?string $type, ?string $valueText, string $inlineText, array $sharedStrings): mixed
    {
        return match ($type) {
            's' => $valueText !== null && isset($sharedStrings[(int) $valueText]) ? $sharedStrings[(int) $valueText] : null,
            'inlineStr' => $inlineText,
            'b' => $valueText === null ? null : ($valueText === '1' || strtolower($valueText) === 'true'),
            default => $valueText, // str | e | d | n | tanpa tipe = angka/teks apa adanya
        };
    }

    // ------------------------------------------------- PhpSpreadsheet (legacy)

    /** @return \Generator<int, array<int, mixed>> */
    private function spreadsheetRows(string $format, ?int $limit): \Generator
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
            $yielded = 0;
            foreach ($this->sheetRows($sheet) as $i => $row) {
                yield $i => $row;
                $yielded++;
                if ($limit !== null && $yielded >= $limit) {
                    return;
                }
            }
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
