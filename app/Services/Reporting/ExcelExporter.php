<?php

namespace App\Services\Reporting;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Export laporan ke file .xlsx asli (PhpSpreadsheet).
 * Data berupa daftar "sheet": ['title' => ..., 'heading' => [baris judul],
 * 'headers' => [...], 'rows' => [[...], ...], 'widths' => [..], 'totals' => ?[...]].
 */
class ExcelExporter
{
    /**
     * @param  array<int, array{title:string, heading?: array<int,string>, headers: array<int,string>, rows: array<int, array<int, mixed>>, widths?: array<int,int>, totals?: array<int, mixed>|null}>  $sheets
     */
    public function build(array $sheets): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);
        $spreadsheet->getProperties()->setCreator('Marketplace Sales Management System')->setTitle('Laporan');

        foreach (array_values($sheets) as $i => $sheetData) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', (string) $sheetData['title']) ?: 'Sheet'.($i + 1), 0, 31));

            $row = 1;
            foreach ((array) ($sheetData['heading'] ?? []) as $line) {
                $sheet->setCellValue('A'.$row, $line);
                $sheet->getStyle('A'.$row)->getFont()->setBold($row === 1)->setSize($row === 1 ? 14 : 10);
                $row++;
            }
            if (($sheetData['heading'] ?? []) !== []) {
                $row++;
            }

            $headerRow = $row;
            foreach ($sheetData['headers'] as $c => $label) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($c + 1).$row, $label);
            }
            $lastCol = Coordinate::stringFromColumnIndex(count($sheetData['headers']));
            $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('0D83FD');
            $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            $row++;

            foreach ($sheetData['rows'] as $dataRow) {
                foreach (array_values($dataRow) as $c => $value) {
                    $col = Coordinate::stringFromColumnIndex($c + 1);
                    $sheet->setCellValue($col.$row, $value);
                    if (is_int($value) || is_float($value)) {
                        $sheet->getStyle($col.$row)->getNumberFormat()->setFormatCode(is_float($value) && floor($value) != $value ? '#,##0.00' : '#,##0');
                    }
                }
                $row++;
            }

            if (! empty($sheetData['totals'])) {
                foreach (array_values($sheetData['totals']) as $c => $value) {
                    $col = Coordinate::stringFromColumnIndex($c + 1);
                    $sheet->setCellValue($col.$row, $value);
                    if (is_int($value) || is_float($value)) {
                        $sheet->getStyle($col.$row)->getNumberFormat()->setFormatCode('#,##0');
                    }
                }
                $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFont()->setBold(true);
                $sheet->getStyle('A'.$row.':'.$lastCol.$row)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EAF3FF');
                $row++;
            }

            $sheet->getStyle('A'.$headerRow.':'.$lastCol.($row - 1))->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('D5DDEA');

            foreach ((array) ($sheetData['widths'] ?? []) as $c => $width) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c + 1))->setWidth((float) $width);
            }
            if (($sheetData['widths'] ?? []) === []) {
                for ($c = 1; $c <= count($sheetData['headers']); $c++) {
                    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($c))->setAutoSize(true);
                }
            }
            $sheet->freezePane('A'.($headerRow + 1));
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /** @return string isi file xlsx biner */
    public function toBinary(array $sheets): string
    {
        $spreadsheet = $this->build($sheets);
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
        (new Xlsx($spreadsheet))->save($tmp);
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        $spreadsheet->disconnectWorksheets();

        return $bytes;
    }

    /** Respons download Laravel untuk file xlsx. */
    public function download(array $sheets, string $filename): \Symfony\Component\HttpFoundation\Response
    {
        $binary = $this->toBinary($sheets);

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'no-store',
        ]);
    }

    /** CSV (dipakai untuk laporan error import). */
    public function csv(array $headers, array $rows, string $filename): \Symfony\Component\HttpFoundation\Response
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF"); // BOM agar Excel membaca UTF-8
        fputcsv($handle, $headers);
        foreach ($rows as $r) {
            fputcsv($handle, array_values($r));
        }
        rewind($handle);
        $content = (string) stream_get_contents($handle);
        fclose($handle);

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
