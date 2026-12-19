<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\User;
use App\Services\Import\ImportService;
use Tests\TestCase;

/**
 * Halaman tujuan tombol "Details Rekap File" (/rekap-file/transaksi):
 * daftar transaksi per periode sesuai desain (15 kolom, filter
 * Kategori Transaksi + File, DataTables pageLength 25).
 */
class RecapFileTransactionsTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    private function uploadOrder(): ImportFile
    {
        return app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [
                $this->orderRow('A1'),
                $this->orderRow('A2', [11 => 'siti_r']),
            ], 'Order.all.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
    }

    public function test_tombol_details_rekap_file_membuka_daftar_transaksi(): void
    {
        $this->uploadOrder();

        // Tombol di halaman rekap kini menautkan ke halaman detail.
        $rekap = $this->get('/rekap-file?shop=bertamed&year=2026&month=10')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/href="[^"]*\/rekap-file\/transaksi\?[^"]*shop=bertamed[^"]*year=2026[^"]*month=10/', $rekap);

        // Halaman Daftar Transaksi sesuai desain.
        $resp = $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10')->assertOk();
        $html = $resp->getContent();
        foreach ([
            // Header ala foto: back link + judul + subtitle periode.
            'Kembali ke Rekap Per File', 'Detail Rekap File',
            'Periode: 01 Oct 2026 – 31 Oct 2026', 'Total 1 File', 'Total 2 Transaksi',
            // Kartu statistik (sama dengan halaman Rekap Per File).
            'stat-grid', 'Total Transaksi', 'Success', 'Cancel', 'Return', 'Failed',
            'Pesanan selesai', 'Pesanan dibatalkan', 'Gagal kirim', 'Refund Rp',
            // Tabel daftar transaksi.
            'Daftar Transaksi', 'No. Pesanan', 'No. Resi', 'Opsi Pengiriman', 'Waktu Pesanan Dibuat',
            'Metode Pembayaran', 'Nama Produk', 'Nomor Referensi SKU', 'Nama Variasi',
            'Harga Setelah Diskon', 'Jumlah', 'Subtotal Pesanan', 'Username (Pembeli)',
            'Kota/Kabupaten', 'Provinsi', 'Waktu Pesanan Selesai',
            'Semua Status', 'Semua File',
            // Kontrol jumlah baris di kanan filter File.
            'id="dt-length"', 'data-dt-length="#tbl-detail-rekap"', 'id="tbl-detail-rekap"',
            'value="25" selected', '25 baris', '100 baris',
            // Filter bar bergaya kartu putih (satu kotak per kontrol).
            'filter-card-row', 'f-card f-card-grow', 'class="f-card"',
        ] as $x) {
            $this->assertStringContainsString($x, $html);
        }
        $resp->assertSee('data-dt-page-length="25"', false); // default 25 baris sesuai desain
        $resp->assertSee('data-dt-scroll-x="1"', false); // scroll horizontal per halaman ini
        $this->assertStringContainsString('>A1</td>', $html);            // transaksi tampil
        $this->assertStringContainsString('RESI-A1', $html);             // no. resi
        $this->assertStringContainsString('Produk A', $html);            // nama produk
        $this->assertStringContainsString('Order.all.xlsx', $html);      // opsi file di dropdown
    }

    public function test_filter_kategori_transaksi_dan_pencarian(): void
    {
        $this->uploadOrder();

        // Kategori tanpa data (A1/A2 completed) → empty state.
        $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10&status=cancelled')
            ->assertOk()
            ->assertSee('Tidak ada transaksi');

        // Pencarian username: budi_s hanya di A1 (A2 di-override jadi siti_r).
        $html = $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10&q=budi')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('>A1</td>', $html);
        $this->assertStringNotContainsString('>A2</td>', $html);
    }
}
