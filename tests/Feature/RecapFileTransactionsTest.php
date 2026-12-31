<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\User;
use App\Services\Import\ImportService;
use Tests\TestCase;

/**
 * Halaman tujuan tombol "Details Rekap File" (/rekap-file/transaksi):
 * daftar transaksi per periode sesuai desain (15 kolom, filter
 * Kategori Transaksi + Metode Pengiriman + Metode Pembayaran,
 * DataTables pageLength 25).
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
            'Daftar Transaksi', '<th>No.</th>', 'No. Pesanan', 'No. Resi', 'Opsi Pengiriman', 'Waktu Pesanan Dibuat',
            'Metode Pembayaran', 'Nama Produk', 'Nomor Referensi SKU', 'Nama Variasi',
            'Harga Setelah Diskon', 'Jumlah', 'Subtotal Pesanan', 'Username (Pembeli)',
            'Kota/Kabupaten', 'Provinsi', 'Waktu Pesanan Selesai',
            'Semua Status', 'Semua Pengiriman', 'Semua Pembayaran',
            'id="tbl-detail-rekap"',
            // Filter bar bergaya kartu putih sejajar (grid 3 kolom, di latar abu).
            'filter-card-row', 'class="f-card"',
        ] as $x) {
            $this->assertStringContainsString($x, $html);
        }
        // Kartu statistik memakai kelas cols-5 (bukan inline style 5 kolom
        // yang menimpa media query mobile), header ikon+judul satu grup.
        $this->assertStringContainsString('class="stat-grid cols-5"', $html);
        $this->assertStringNotContainsString('grid-template-columns:repeat(5', $html);
        $this->assertStringContainsString('class="page-head-main"', $html);
        // Cari, File & Baris sudah dihapus dari baris filter.
        $this->assertStringNotContainsString('id="dt-q"', $html);
        $this->assertStringNotContainsString('id="dt-file"', $html);
        $this->assertStringNotContainsString('id="dt-length"', $html);
        // Urutan kartu: Kategori Transaksi -> Metode Pengiriman -> Metode Pembayaran.
        $iKategori = (int) strpos($html, 'Kategori Transaksi');
        $iKirim = (int) strpos($html, 'Metode Pengiriman');
        $iBayar = (int) strpos($html, 'Metode Pembayaran');
        $this->assertLessThan($iKirim, $iKategori, 'Kategori Transaksi harus paling kiri');
        $this->assertLessThan($iBayar, $iKirim, 'Metode Pengiriman harus sebelum Metode Pembayaran');
        $resp->assertSee('data-dt-page-length="25"', false); // default 25 baris sesuai desain
        $resp->assertSee('data-dt-scroll-x="1"', false); // scroll horizontal per halaman ini
        $this->assertStringContainsString('>A1</td>', $html);            // transaksi tampil
        $this->assertStringContainsString('RESI-A1', $html);             // no. resi
        $this->assertStringContainsString('Produk A', $html);            // nama produk
    }

    public function test_filter_metode_pengiriman_dan_pembayaran(): void
    {
        // A1: Reguler/COD (default), A2: J&T Express/Transfer Bank.
        app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [
                $this->orderRow('A1'),
                $this->orderRow('A2', [2 => 'J&T Express', 4 => 'Transfer Bank', 11 => 'siti_r']),
            ], 'Order.all.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );

        // Filter metode pengiriman (level order).
        $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10&shipping=J%26T%20Express')
            ->assertOk()->assertSee('A2')->assertDontSee('>A1</td>');

        // Filter metode pembayaran (level order).
        $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10&payment=Transfer%20Bank')
            ->assertOk()->assertSee('A2')->assertDontSee('>A1</td>');

        // Opsi metode muncul di dropdown (escaped utk &).
        $html = $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10')->assertOk()->getContent();
        $this->assertStringContainsString('J&amp;T Express', $html);
        $this->assertStringContainsString('Transfer Bank', $html);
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

    public function test_tombol_details_dinonaktif_bila_belum_ada_file(): void
    {
        // Periode belum ada file yang diupload → tombol "Details Rekap File"
        // tampil sebagai <button disabled>, bukan link aktif.
        $rekap = $this->get('/rekap-file?shop=bertamed&year=2026&month=10')->assertOk()->getContent();
        $this->assertStringContainsString('Details Rekap File', $rekap);
        $this->assertDoesNotMatchRegularExpression(
            '/<a\b[^>]*rekap-file\/transaksi/',
            $rekap,
            'Belum ada file → link Details Rekap File tidak boleh aktif',
        );
        $this->assertMatchesRegularExpression(
            '/<button[^>]*disabled[^>]*>[\s\S]{0,600}?Details Rekap File\s*<\/button>/',
            $rekap,
            'Tombol Details Rekap File harus disabled saat belum ada file',
        );

        // Setelah file diupload pada periode itu → tombol kembali jadi link.
        $this->uploadOrder();
        $rekap = $this->get('/rekap-file?shop=bertamed&year=2026&month=10')->assertOk()->getContent();
        $this->assertMatchesRegularExpression(
            '/<a\b[^>]*href="[^"]*rekap-file\/transaksi[^"]*"[^>]*>/',
            $rekap,
            'Sudah ada file → Details Rekap File harus berupa link',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<button[^>]*disabled[^>]*>[\s\S]{0,600}?Details Rekap File\s*<\/button>/',
            $rekap,
        );
    }

    public function test_tabel_detail_kosong_tanpa_nowrap_agar_tidak_berantakan(): void
    {
        // CSS dikunci: white-space nowrap untuk tabel scroll-x hanya dipasang
        // setelah init DataTables (kelas .dataTable). Saat data kosong init
        // dilewati, sel harus boleh wrap — jika nowrap dipasang sejak awal,
        // 15 kolom meluber keluar panel dan halaman bisa digeser horizontal.
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('table.table-mkt.dataTable[data-dt-scroll-x] th', $css);
        $this->assertStringNotContainsString('table.table-mkt[data-dt-scroll-x] th', $css);

        // Halaman detail tanpa data tetap menampilkan baris empty colspan 16 (No. + 15 kolom lama).
        $html = $this->get('/rekap-file/transaksi?shop=bertamed&year=2026&month=10')
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/<tr class="empty-row"><td colspan="16">/', $html);
        $this->assertStringContainsString('Tidak ada transaksi yang cocok dengan filter/pencarian.', $html);
    }
}
