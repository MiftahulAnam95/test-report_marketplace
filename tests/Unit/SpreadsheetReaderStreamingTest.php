<?php

namespace Tests\Unit;

use App\Services\Import\SpreadsheetReader;
use PHPUnit\Framework\TestCase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * Pembaca XLSX streaming (Fase 3) harus menghasilkan baris yang sama
 * dengan pembaca lama berbasis PhpSpreadsheet untuk file XLSX standar:
 * string bersama (shared strings), angka, serial tanggal, boolean,
 * baris kosong di tengah, dan sel jarang (sparse).
 */
class SpreadsheetReaderStreamingTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'mkt_reader_').'.xlsx';

        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        // Baris 1: header (shared string)
        $sheet->setCellValue([1, 1], 'Nama');
        $sheet->setCellValue([2, 1], 'Jumlah');
        $sheet->setCellValue([3, 1], 'Harga');
        // Baris 2: teks + angka bulat + desimal
        $sheet->setCellValue([1, 2], 'Produk A');
        $sheet->setCellValue([2, 2], 3);
        $sheet->setCellValue([3, 2], 12.5);
        // Baris 3: kosong (celah) — harus tetap ter-yield sebagai []
        // Baris 4: sparse — hanya kolom C terisi
        $sheet->setCellValue([3, 4], 'hanya C');
        // Baris 5: serial tanggal Excel numerik + boolean
        $sheet->setCellValue([1, 5], 46247.34375);
        $sheet->setCellValue([2, 5], true);

        (new XlsxWriter($ss))->save($this->path);
        $ss->disconnectWorksheets();
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    public function test_baris_dibaca_sama_seperti_format_umum(): void
    {
        $rows = [];
        foreach ((new SpreadsheetReader($this->path))->rows() as $i => $row) {
            $rows[$i] = $row;
        }

        $this->assertSame(['Nama', 'Jumlah', 'Harga'], $rows[0]);
        $this->assertSame(['Produk A', '3', '12.5'], $rows[1]);
        $this->assertSame([], $rows[2]);
        $this->assertSame([null, null, 'hanya C'], $rows[3]);
        // Tanggal dibaca sebagai serial Excel (string numerik) — ValueNormalizer
        // yang mengubahnya menjadi tanggal; boolean menjadi bool sejati.
        $this->assertTrue(is_numeric($rows[4][0]));
        $this->assertEqualsWithDelta(46247.34, (float) $rows[4][0], 0.01);
        $this->assertSame(true, $rows[4][1]);
        $this->assertCount(5, $rows);
    }

    public function test_limit_berhenti_di_jumlah_baris_diminta(): void
    {
        $rows = iterator_to_array((new SpreadsheetReader($this->path))->rows(2));

        $this->assertCount(2, $rows);
        $this->assertSame(['Nama', 'Jumlah', 'Harga'], $rows[0]);
    }

    public function test_string_rich_text_dan_karakter_khusus_utuh(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt_reader2_').'.xlsx';
        $ss = new Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setCellValue([1, 1], 'Pesan & <tag> "kutip" — aksara é');
        $sheet->setCellValue([2, 1], '  spasi dipertahankan  ');
        (new XlsxWriter($ss))->save($path);
        $ss->disconnectWorksheets();

        try {
            $rows = iterator_to_array((new SpreadsheetReader($path))->rows());
            $this->assertSame('Pesan & <tag> "kutip" — aksara é', $rows[0][0]);
            $this->assertSame('  spasi dipertahankan  ', $rows[0][1]);
        } finally {
            @unlink($path);
        }
    }
}
