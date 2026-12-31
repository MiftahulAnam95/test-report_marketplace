<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\ImportStagingRow;
use App\Models\MarketplaceAccount;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Shop;
use App\Models\User;
use App\Services\Reporting\FileRecapService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Halaman Rekap Per File: urutan section sesuai desain
 * (Daftar Periode Upload → kartu statistik → Rekap File Periode)
 * dan favicon memakai logo sistem.
 */
class RecapFileLayoutAndFaviconTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
    }

    public function test_urutan_section_rekap_file_daftar_periode_lalu_kartu_statistik(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10')->assertOk()->getContent();

        $posDaftar = strpos($html, 'Daftar Periode Upload');
        $posKartu = strpos($html, '<div class="stat-grid cols-5"');
        $posRekap = strpos($html, 'Rekap File Periode:');

        $this->assertNotFalse($posDaftar, 'panel Daftar Periode Upload harus tampil');
        $this->assertNotFalse($posKartu, 'kartu statistik (stat-grid) harus tampil');
        $this->assertNotFalse($posRekap, 'panel Rekap File Periode harus tampil');
        // Desain terbaru: kartu statistik pindah ke BAWAH Daftar Periode Upload,
        // tepat di atas panel Rekap File Periode.
        $this->assertLessThan($posKartu, $posDaftar, 'Daftar Periode Upload harus sebelum kartu statistik');
        $this->assertLessThan($posRekap, $posKartu, 'kartu statistik harus sebelum Rekap File Periode');

        // Kartu tetap memuat 5 statistik utama.
        foreach (['Total Transaksi', 'Success', 'Cancel', 'Return', 'Failed'] as $label) {
            $this->assertStringContainsString('stat-label">' . $label . '<', $html);
        }
    }

    public function test_tabel_rekap_file_periode_sesuai_desain_dengan_statistik_dan_unduh(): void
    {
        $period = ImportPeriod::create([
            'shop_id' => Shop::first()->id,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'label' => 'Oktober 2026', 'year' => 2026, 'month' => 10,
        ]);
        $file = ImportFile::create([
            'import_period_id' => $period->id,
            'shop_id' => Shop::first()->id,
            'marketplace_account_id' => MarketplaceAccount::first()->id,
            'file_type' => 'order_all', 'original_name' => 'Order.asli.xlsx',
            'standard_name' => 'order_all_20261001_20261031.xlsx',
            'stored_path' => 'imports/order_all.xlsx', 'extension' => 'xlsx',
            'size_bytes' => 10, 'status' => 'completed', 'total_rows' => 10,
        ]);

        // Dua baris staging (pesanan sama) + pesanan + 2 item → statistik file.
        ImportStagingRow::create(['import_file_id' => $file->id, 'row_number' => 1, 'status' => 'applied', 'line_key' => 'k1', 'order_no' => 'ORD-1', 'normalized_json' => ['order_no' => 'ORD-1']]);
        ImportStagingRow::create(['import_file_id' => $file->id, 'row_number' => 2, 'status' => 'applied', 'line_key' => 'k2', 'order_no' => 'ORD-1', 'normalized_json' => ['order_no' => 'ORD-1']]);
        $order = SalesOrder::create([
            'shop_id' => Shop::first()->id,
            'marketplace_account_id' => MarketplaceAccount::first()->id,
            'marketplace_order_no' => 'ORD-1',
            'order_created_at' => '2026-10-05 08:00:00',
        ]);
        SalesOrderItem::create(['sales_order_id' => $order->id, 'product_name' => 'P1', 'price_after_discount' => '10000.00', 'quantity' => '1.00', 'subtotal' => '10000.00', 'source_line_key' => 'k1', 'last_import_file_id' => $file->id]);
        SalesOrderItem::create(['sales_order_id' => $order->id, 'product_name' => 'P2', 'price_after_discount' => '5000.00', 'quantity' => '1.00', 'subtotal' => '5000.00', 'source_line_key' => 'k2', 'last_import_file_id' => $file->id]);

        // Statistik per file: 1 pesanan, 2 item, Rp 15.000.
        $stats = app(FileRecapService::class)->fileStats(collect([$file]));
        $this->assertSame(1, $stats[$file->id]['orders']);
        $this->assertSame(2, $stats[$file->id]['items']);
        $this->assertSame(15000.0, $stats[$file->id]['amount']);

        $html = $this->actingAs($this->admin)->get('/rekap-file?shop=bertamed&year=2026&month=10')->assertOk()->getContent();

        // Kolom sesuai desain.
        foreach (['No.', 'Nama File', 'Jenis File', 'Tanggal Upload', 'Total Data', 'Total Pesanan', 'Total Item', 'Total Nilai', 'Status Parsing', 'Aksi'] as $th) {
            $this->assertStringContainsString('>'.$th.'</', $html);
        }
        $this->assertStringContainsString('order_all_20261001_20261031.xlsx', $html);
        $this->assertStringContainsString('>Order All<', $html);           // badge jenis file
        $this->assertStringContainsString('✓ Berhasil', $html);             // badge status parsing
        $this->assertStringContainsString('href="'.route('imports.show', $file).'"', $html);
        $this->assertStringContainsString('href="'.route('imports.download', $file).'"', $html);
        $this->assertStringContainsString('>Total</', $html);               // baris footer Total

        // Angka kartu bulan diberi label satuan "pesanan" supaya jelas
        // angka itu jumlah pesanan, bukan jumlah file/baris.
        $this->assertStringContainsString('>pesanan</span>', $html);
        $this->assertStringContainsString('Rp 15.000', $html);              // Total Nilai footer

        // Tabel lama (dikelompokkan per jenis file) tidak dipakai lagi.
        $this->assertStringNotContainsString('File Utama (Order.all)', $html);
        $this->assertStringNotContainsString('>Waktu Upload<', $html);

        // Unduh file asli berfungsi (Storage difake di TestCase).
        Storage::disk('local')->put('imports/order_all.xlsx', 'ISI-FILE');
        $this->get('/hasil-parsing/'.$file->id.'/download')->assertOk()->assertDownload('Order.asli.xlsx');
    }

    public function test_sidebar_tanpa_tab_upload_dan_tombol_upload_prefill(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file?shop=bertamed&year=2026&month=10')->assertOk()->getContent();

        // Tab "Upload File" tidak ada di sidebar — akses lewat tombol kontekstual.
        $this->assertStringNotContainsString('Upload File</span>', $html);

        // Tombol "Upload File" (dulu "Upload File Sekarang") membawa toko + periode bulan terpilih (Bertamed – Oktober 2026).
        $this->assertStringContainsString('Upload File</a>', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*\/upload\?[^"]*period_start=2026-10-01[^"]*period_end=2026-10-31[^"]*shop=bertamed/', $html);

        // Tombol "Details Rekap File" ada di sebelah kanan Upload File (placeholder — halaman tujuan menyusul).
        $this->assertStringContainsString('Details Rekap File', $html);

        // Halaman upload: toko + periode mulai/akhir otomatis terpilih dari query.
        $upload = $this->actingAs($this->admin)->get('/upload?shop=bertamed&period_start=2026-10-01&period_end=2026-10-31')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="bertamed"[^>]*selected/', $upload);
        $this->assertStringContainsString('id="period_start" name="period_start" value="2026-10-01"', $upload);
        $this->assertStringContainsString('id="period_end" name="period_end" value="2026-10-31"', $upload);
    }

    public function test_dropdown_pilih_toko_dihapus_dari_pojok_kanan_atas(): void
    {
        // Dropdown "pilih toko" di pojok kanan atas (samping dropdown marketplace) dihapus —
        // pilih toko lewat sidebar: "Rekap Data Bertamed/Saimed" atau induk "Rekap Data Per File" (Semua Toko).
        $html = $this->actingAs($this->admin)->get('/rekap-file?shop=bertamed&year=2026&month=10')
            ->assertOk()
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/<select[^>]*name="shop"/', $html, 'Dropdown pilih toko harus dihapus dari pojok kanan atas');
        $this->assertStringNotContainsString('aria-label="Filter toko"', $html);

        // Konteks toko tetap dikirim sebagai hidden saat form filter (ganti marketplace) disubmit,
        // supaya tidak ikut ter-reset ke "Semua Toko".
        $this->assertStringContainsString('<input type="hidden" name="shop" value="bertamed">', $html);

        // Dropdown marketplace tetap ada di posisi yang sama.
        $this->assertMatchesRegularExpression('/<select[^>]*name="marketplace"/', $html);
        $this->assertStringContainsString('aria-label="Filter marketplace"', $html);
    }

    public function test_daftar_periode_upload_carousel_5_kartu_dengan_tombol(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10')->assertOk()->getContent();

        // Tombol geser (‹ ›) di kiri/kanan track, prev mulai dalam keadaan disabled.
        $this->assertStringContainsString('type="button" id="monthsPrev"', $html);
        $this->assertStringContainsString('type="button" id="monthsNext"', $html);
        $this->assertMatchesRegularExpression('/id="monthsPrev"[^>]*disabled/', $html);
        $this->assertStringNotContainsString('id="monthsNext" disabled', $html);

        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        // Track horizontal scroll + kartu selebar 5 per layar (bukan grid 6/4/2).
        $this->assertMatchesRegularExpression('/\.months-track \{[^}]*overflow-x: auto/', $css);
        $this->assertMatchesRegularExpression('/\.months-track \.month-card \{[^}]*calc\(\(100% - 48px\) \/ 5\)/', $css);
        $this->assertStringContainsString('.months-track::-webkit-scrollbar', $css);
        $this->assertDoesNotMatchRegularExpression('/\.months-track \{[^}]*grid-template-columns/', $css);
        // flex-basis 0 agar track selalu muat di baris yang sama dengan tombol‹ ›
        // (bukan wrap: tombol jadi baris sendiri di atas/bawah kartu).
        $this->assertMatchesRegularExpression('/\.months-track \{[^}]*flex: 1 1 0/', $css);

        // Dropdown "Pilih Tahun Periode" di bawah teks panel: tahun sekarang ±3.
        $this->assertStringContainsString('Pilih Tahun Periode', $html);
        $this->assertStringContainsString('id="yearPeriod"', $html);
        $this->assertMatchesRegularExpression('/id="yearPeriod"[^>]*data-auto-submit/', $html);
        $yNow = (int) now()->year;
        $this->assertStringContainsString('value="' . ($yNow - 3) . '"', $html);
        $this->assertStringContainsString('value="' . ($yNow + 3) . '"', $html);
        $this->assertStringContainsString('value="' . $yNow . '" selected', $html);
        // Pilihan tahun (pill) lama dihapus dari bawah kartu.
        $this->assertStringNotContainsString('year-pill', $html);
        $this->assertStringNotContainsString('year-pills', $html);
        // Navigasi bulan tetap ada (prev/next month).
        $this->assertStringContainsString('months-nav', $html);

        // Logika geser ada di app.js (tanpa inline script — CSP).
        $js = (string) file_get_contents(public_path('assets/js/app.js'));
        $this->assertStringContainsString("getElementById('monthsPrev')", $js);
        $this->assertStringContainsString("getElementById('monthsNext')", $js);
        $this->assertStringContainsString('mTrack.scrollBy({ left: -mTrack.clientWidth', $js);
        $this->assertStringContainsString('mTrack.scrollBy({ left: mTrack.clientWidth', $js);
        // Auto-scroll ke kartu bulan terpilih saat halaman dibuka.
        $this->assertStringContainsString("querySelector('.month-card.is-active')", $js);
    }

    public function test_kartu_rekap_file_mobile(): void
    {
        $blade = (string) file_get_contents(resource_path('views/reports/recap-file.blade.php'));

        // Kartu statistik: kelas cols-5 (bukan inline style 5 kolom yang
        // menimpa media query mobile sehingga kartu terjepit di HP).
        $this->assertStringContainsString('class="stat-grid cols-5"', $blade);
        $this->assertStringNotContainsString('grid-template-columns:repeat(5', $blade);
        // Tabel rekap 10 kolom + kolom aksi nowrap: varian wide.
        $this->assertStringContainsString('table-wrap table-scroll-mobile wide', $blade);
        // Tombol aksi panel rekap jadi satu baris penuh di mobile.
        $this->assertStringContainsString('panel-actions recap-actions', $blade);

        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        // Carousel bulan: tombol ‹ › disembunyikan di mobile (swipe langsung),
        // kartu bulan & angka dipadatkan agar muat 2 per layar.
        $this->assertStringContainsString('.months-btn { display: none; }', $css);
        $this->assertStringContainsString('.month-num { font-size: 1.02rem; }', $css);
        $this->assertStringContainsString('.recap-actions { margin-left: 0; width: 100%; flex-direction: column; align-items: center; }', $css);
        $this->assertStringContainsString('#yearPeriodForm select { flex: 1 1 auto; min-width: 0; }', $css);
        // Dropdown marketplace tidak keluar layar & teksnya di tengah.
        $this->assertStringContainsString('.page-head-actions form select { flex: 0 1 auto; min-width: 0; max-width: 100%; min-height: 42px; text-align: center; }', $css);
        $this->assertStringContainsString('.page-head-actions { justify-content: center; }', $css);
        $this->assertStringContainsString('.recap-actions .btn { flex: none; min-width: 0; white-space: normal; padding: .62rem 1.35rem; font-size: .95rem; min-height: 44px; }', $css);
        // Judul panel Rekap File Periode di samping ikon (mobile).
        $this->assertStringContainsString('.panel-head .panel-head-text { flex: 1 1 0; min-width: 0; }', $css);
        $this->assertStringContainsString('class="panel-head-text"', $blade);
        // Kartu terakhir (Failed) selebar penuh di mobile: isinya dipusatkan.
        $this->assertStringContainsString('.stat-grid.cols-5 .stat-card:last-child { justify-content: center; }', $css);
        // Tabel Rekap File bisa digeser horizontal di mobile: layout auto
        // dipaksa menimpa lebar kolom inline DataTables + min-width per kolom.
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt.table-recap-file { table-layout: auto !important; min-width: 720px !important; }', $css);
        $this->assertStringContainsString('.table-recap-file th:nth-child(2), .table-recap-file td:nth-child(2) { min-width: 210px; overflow-wrap: break-word; }', $css);
        $this->assertStringContainsString('.table-recap-file td:nth-child(10) { white-space: normal; }', $css);
        // Kolom No. diperlebar di mobile; tombol kolom Aksi icon-only
        // (label teks diganti title/aria-label).
        $this->assertStringContainsString('.table-recap-file th:nth-child(1), .table-recap-file td:nth-child(1) { min-width: 64px; }', $css);
        $this->assertStringContainsString('.table-recap-file th:nth-child(5), .table-recap-file td:nth-child(5) { min-width: 48px; max-width: 52px; padding-left: 4px; padding-right: 4px; }', $css);
        $this->assertStringContainsString('.table-recap-file th:nth-child(8), .table-recap-file td:nth-child(8) { min-width: 136px; }', $css);
        // Tombol Aksi ditumpuk 2x2 agar kolom Aksi ramping (mobile 96px).
        $this->assertStringContainsString('.recap-action-buttons { display: inline-grid; grid-template-columns: repeat(2, 34px); gap: 4px; justify-content: center; vertical-align: middle; }', $css);
        $this->assertStringContainsString('.table-recap-file th:nth-child(10), .table-recap-file td:nth-child(10) { min-width: 96px; }', $css);
        $this->assertStringContainsString('class="recap-action-buttons"', $blade);
        $this->assertStringContainsString('aria-label="History upload file ini"', $blade);
        $this->assertStringContainsString('aria-label="Hapus seluruh periode ini dari rekap"', $blade);
        $this->assertStringNotContainsString('name="clock" /> History', $blade);
        $this->assertStringNotContainsString('name="eye" /> Detail</a>', $blade);
        $this->assertStringNotContainsString('name="trash" /> Hapus Periode', $blade);
    }

    public function test_favicon_memakai_logo_sistem(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file')->assertOk()->getContent();
        $this->assertStringContainsString('assets/img/favicon.png', $html);

        $path = public_path('assets/img/favicon.png');
        $this->assertFileExists($path);
        $bytes = (string) file_get_contents($path);
        $this->assertNotSame('', $bytes, 'favicon tidak boleh kosong');
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8), 'favicon harus berformat PNG');
        // Logo sistem (bukan ikon default lama yang hanya ~2 KB).
        $this->assertGreaterThan(5000, strlen($bytes), 'favicon harus berupa logo PNG yang sebenarnya');
    }

    public function test_tombol_history_per_file_menampilkan_riwayat_upload(): void
    {
        $shop = Shop::first();
        $period = ImportPeriod::create([
            'shop_id' => $shop->id,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'label' => 'Oktober 2026', 'year' => 2026, 'month' => 10,
        ]);
        $base = [
            'import_period_id' => $period->id,
            'shop_id' => $shop->id,
            'marketplace_account_id' => MarketplaceAccount::first()->id,
            'file_type' => 'order_all',
            'stored_path' => 'imports/order.xlsx',
            'extension' => 'xlsx',
            'size_bytes' => 10,
            'status' => 'completed',
            'total_rows' => 10,
        ];
        // Dua upload untuk identitas file yang sama (standard_name sama) + satu file lain.
        $first = ImportFile::create($base + ['original_name' => 'Order.pertama.xlsx', 'standard_name' => 'order_20261001_20261031.xlsx']);
        ImportFile::create($base + ['original_name' => 'Order.kedua.xlsx', 'standard_name' => 'order_20261001_20261031.xlsx']);
        ImportFile::create($base + ['original_name' => 'Cancel.lain.xlsx', 'standard_name' => 'cancel_20261001_20261031.xlsx', 'file_type' => 'cancel']);

        // Halaman rekap: tombol History ada di tiap baris dan menunjuk endpoint history.
        $html = $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10')->assertOk()->getContent();
        $this->assertStringContainsString('js-file-history', $html);
        $this->assertMatchesRegularExpression('/data-url="[^"]*rekap-file\/history\/'.$first->id.'"/', $html);

        // Endpoint history: kolom tabel disamakan dengan tabel Rekap File Periode.
        $hist = $this->actingAs($this->admin)->get('/rekap-file/history/'.$first->id)->assertOk()->getContent();
        foreach (['<th>No.</th>', '<th>Nama File</th>', '<th>Jenis File</th>', '<th>Tanggal Upload</th>',
            '<th class="num">Total Data</th>', '<th class="num">Total Pesanan</th>', '<th class="num">Total Item</th>',
            '<th class="num">Total Nilai</th>', '<th>Status Parsing</th>', '<th>Aksi</th>'] as $th) {
            $this->assertStringContainsString($th, $hist, 'kolom history harus sama dengan tabel rekap: '.$th);
        }
        // Isi: semua upload dengan standard_name + toko sama (termasuk dirinya sendiri);
        // file dengan identitas berbeda tidak ikut.
        $this->assertStringContainsString('Order.pertama.xlsx', $hist);
        $this->assertStringContainsString('Order.kedua.xlsx', $hist);
        $this->assertStringNotContainsString('Cancel.lain.xlsx', $hist);
        // Baris file yang diklik ditandai (table-active) sebagai konteks history.
        $this->assertMatchesRegularExpression('/<tr class="table-active">[\s\S]{0,200}Order\.pertama\.xlsx/', $hist);

        // Alignment: kolom Jenis File (3), Status Parsing (9), dan Aksi (10)
        // rata tengah (th & td) di tabel utama DAN tabel history — via CSS scoped.
        $this->assertStringContainsString('<table class="table-mkt table-recap-file">', $html);
        $this->assertStringContainsString('<table class="table-mkt table-recap-file">', $hist);
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('.table-mkt.table-recap-file th:nth-child(3),', $css);
        $this->assertStringContainsString('.table-mkt.table-recap-file td:nth-child(10) { text-align: center; }', $css);
    }
}
