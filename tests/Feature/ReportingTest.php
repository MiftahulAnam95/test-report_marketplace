<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Import\ImportService;
use App\Services\Reporting\CustomerReportService;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Services\Reporting\SalesReportService;
use Tests\TestCase;

class ReportingTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');

        $svc = app(ImportService::class);
        $store = fn ($upload, $type) => $svc->store($upload, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => $type,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->admin);

        $store($this->makeXlsx($this->orderAllHeaders(), [
            ['A1', 'R1', 'Reguler', '2026-10-01 08:00:00', 'COD', 'Produk A', 'SKU-A', 'M', '50.000', '1', '50.000', 'budi', 'Bekasi', 'Jabar', '2026-10-05 10:00:00'],
            ['A1', 'R1', 'Reguler', '2026-10-01 08:00:00', 'COD', 'Produk B', 'SKU-B', 'L', '30.000', '2', '60.000', 'budi', 'Bekasi', 'Jabar', '2026-10-05 10:00:00'],
            ['A2', 'R2', 'Reguler', '2026-10-02 08:00:00', 'COD', 'Produk A', 'SKU-A', 'M', '50.000', '1', '50.000', 'siti', 'Depok', 'Jabar', '2026-10-06 10:00:00'],
            ['A3', 'R3', 'Reguler', '2026-10-03 08:00:00', 'COD', 'Produk C', 'SKU-C', '', '40.000', '1', '40.000', 'andi', 'Jakarta', 'DKI', ''],
            ['A4', 'R4', 'Reguler', '2026-11-02 08:00:00', 'COD', 'Produk D', 'SKU-D', '', '20.000', '1', '20.000', 'budi', 'Bekasi', 'Jabar', '2026-11-05 10:00:00'],
        ], 'Order.all.Okt.xlsx'), 'order_all');

        $store($this->makeXlsx($this->cancelHeaders(), [
            ['A2', 'Batal', 'Pembeli batal', '2026-10-02 08:00:00', 'Produk A', 'M', '1', '50.000', '50.000'],
        ], 'Cancel.Okt.xlsx'), 'cancel');

        $store($this->makeXlsx($this->failedDeliveryHeaders(), [
            ['A3', 'Gagal Kirim', 'R3', 'Reguler', '2026-10-03 08:00:00', 'Produk C', '', '1', '12.500'],
        ], 'Failed.Okt.xlsx'), 'failed_delivery');

        $store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:00:00', 'Produk A', 'M', '1', 'Dana dikembalikan', 'Return Barang', 'Rusak', '25.000', '2026-11-02 10:00:00', 'Diterima'],
        ], 'Return.Okt.xlsx'), 'return');
    }

    public function test_ringkasan_bulanan_sesuai_status_internal(): void
    {
        $sum = app(SalesReportService::class)->summary(new ReportFilter(null, null, 2026, 10, null, null));

        // Oktober: A1 completed 110, A2 cancelled 50, A3 failed_delivery 40; A4 di November.
        $this->assertSame(3, $sum['orders']);
        $this->assertSame(1, $sum['completed']);
        $this->assertSame(1, $sum['cancelled']);
        $this->assertSame(1, $sum['failed_delivery']);
        $this->assertSame(0, $sum['processing']);
        $this->assertSame(110.0, $sum['omzet']);
        $this->assertSame(1, $sum['returns']);
        $this->assertSame(25.0, $sum['refund']);
        $this->assertEqualsWithDelta(33.3, $sum['success_pct'], 0.01);
        // Produk terjual = jumlah qty item pesanan (1 + 2 + 1 + 1).
        $this->assertSame(5.0, $sum['items']);
    }

    public function test_filter_toko_dan_rentang_tanggal(): void
    {
        $svc = app(SalesReportService::class);

        $oct = $svc->summary(new ReportFilter(null, null, 2026, 10, null, null));
        $this->assertSame(3, $oct['orders']);

        $nov = $svc->summary(new ReportFilter(null, null, 2026, 11, null, null));
        $this->assertSame(1, $nov['orders']);
        $this->assertSame('completed', SalesOrder::where('marketplace_order_no', 'A4')->value('status'));

        // Tahun penuh: 4 pesanan.
        $year = $svc->summary(new ReportFilter(null, null, 2026, null, null, null));
        $this->assertSame(4, $year['orders']);

        // Rentang tanggal kustom 1–10 Oktober.
        $custom = $svc->summary(new ReportFilter(null, null, null, null, '2026-10-01', '2026-10-02'));
        $this->assertSame(2, $custom['orders']);

        // Filter toko yang tidak punya data → nol.
        $other = \App\Models\Shop::create(['code' => 'siamed', 'name' => 'Saimed', 'is_active' => true]);
        $none = $svc->summary(new ReportFilter($other->id, 'siamed', 2026, 10, null, null));
        $this->assertSame(0, $none['orders']);
        $this->assertSame(0.0, $none['omzet']);
    }

    public function test_tren_bulanan_status_produk_customer_dan_ekspor_data(): void
    {
        $svc = app(SalesReportService::class);
        $filter = new ReportFilter(null, null, 2026, 10, null, null);

        $trend = $svc->monthlyTrend($filter);
        $this->assertCount(12, $trend);
        $this->assertSame(3, $trend[10]['orders']);
        $this->assertSame(1, $trend[10]['completed']);
        $this->assertSame(110.0, $trend[10]['omzet']);
        $this->assertSame(1, $trend[11]['orders']);
        $this->assertSame(0, $trend[1]['orders']);

        $status = $svc->statusBreakdown($filter);
        $this->assertSame(['completed' => 1, 'cancelled' => 1, 'failed_delivery' => 1, 'processing' => 0, 'unknown' => 0], $status);

        // Produk terlaris hanya dihitung dari pesanan completed (A1: Produk B 60, Produk A 50).
        $products = $svc->topProducts($filter);
        $this->assertCount(2, $products);
        $this->assertSame('Produk B', $products[0]['product_name']);
        $this->assertSame(60.0, (float) $products[0]['subtotal']);
        $this->assertSame('Produk A', $products[1]['product_name']);
        $this->assertSame(50.0, (float) $products[1]['subtotal']);

        $customers = $svc->topCustomers($filter);
        $this->assertSame('budi', $customers[0]['buyer_username']);
        $this->assertSame(110.0, (float) $customers[0]['subtotal']);

        $exceptions = $svc->exceptionTrend($filter);
        $this->assertSame(1, $exceptions[10]['cancelled']);
        $this->assertSame(1, $exceptions[10]['failed_delivery']);
        $this->assertSame(1, $exceptions[10]['returns']);
        $this->assertSame(25.0, $exceptions[10]['refund']);

        $byShop = $svc->salesByShop($filter);
        $this->assertSame('Bertamed', $byShop[0]['shop_name']);
        $this->assertSame(3, $byShop[0]['orders']);
    }

    public function test_rekap_per_customer_pagination_sorting_dan_detail(): void
    {
        $svc = app(CustomerReportService::class);
        $filter = new ReportFilter(null, null, 2026, 10, null, null);

        $page = $svc->paginate($filter, ['sort' => 'subtotal', 'dir' => 'desc'], 1, 2);
        $this->assertSame(3, $page['total']);
        $this->assertCount(2, $page['rows']);
        $this->assertSame('budi', $page['rows'][0]['buyer_username']);
        $this->assertSame(1, $page['rows'][0]['orders']);
        $this->assertSame(110.0, $page['rows'][0]['subtotal']);
        $this->assertSame(3.0, $page['rows'][0]['items']);
        $this->assertSame(1, $page['rows'][0]['completed']);
        $this->assertSame(1, $page['rows'][0]['returns']);
        $this->assertSame(25.0, $page['rows'][0]['refund']);
        $this->assertSame('2026-10-01 08:00:00', $page['rows'][0]['last_order']);

        $second = $svc->paginate($filter, ['sort' => 'subtotal', 'dir' => 'desc'], 2, 2);
        $this->assertCount(1, $second['rows']);
        $this->assertSame(2, $second['last_page']);

        // Sort naik berdasarkan username.
        $asc = $svc->paginate($filter, ['sort' => 'username', 'dir' => 'asc'], 1, 10);
        $this->assertSame(['andi', 'budi', 'siti'], array_column($asc['rows'], 'buyer_username'));

        // Pencarian.
        $search = $svc->paginate($filter, ['search' => 'sit'], 1, 10);
        $this->assertSame(1, $search['total']);
        $this->assertSame('siti', $search['rows'][0]['buyer_username']);

        // Detail satu customer.
        $detail = $svc->detail($filter, 'budi', 10);
        $this->assertCount(1, $detail);
        $this->assertSame('A1', $detail[0]->marketplace_order_no);
    }

    public function test_rekap_per_file_ringkasan_12_bulan_dan_daftar_file(): void
    {
        $svc = app(FileRecapService::class);
        $overview = $svc->yearOverview(2026, null);

        $this->assertCount(12, $overview['months']);
        $this->assertTrue($overview['months'][10]['has_data']);
        $this->assertFalse($overview['months'][1]['has_data']);
        $this->assertSame(3, $overview['months'][10]['orders']);
        $this->assertSame(1, $overview['months'][10]['completed']);
        $this->assertSame(1, $overview['months'][10]['cancelled']);
        $this->assertSame(1, $overview['months'][10]['failed_delivery']);
        $this->assertSame(1, $overview['months'][10]['returns']);
        $this->assertSame(4, $overview['months'][10]['files']);
        $this->assertSame(4, $overview['totals']['orders']);
        $this->assertSame(4, $overview['totals']['files']);

        // monthFiles mengembalikan Collection (satu bulan maksimal berisi beberapa file).
        $files = $svc->monthFiles(2026, 10, null);
        $this->assertSame(4, $files->count());
        $this->assertSame(0, $svc->monthFiles(2026, 1, null)->count());
        // November punya 1 pesanan (A4) → bulan terakhir ber-data = 11.
        $this->assertSame(11, $svc->latestMonthWithData(2026, null));
        $this->assertSame(2026, $svc->availableYears(null)[0]);
    }

    public function test_halaman_rekap_customer_dan_file_tampil_dengan_data(): void
    {
        $this->actingAs($this->admin)->get('/rekap-customer?year=2026&month=10&sort=subtotal&dir=desc')
            ->assertOk()->assertSee('budi')->assertSee('siti')->assertSee('andi')
            ->assertSee('<th>No.</th>', false); // kolom nomor urut

        // Halaman detail (halaman terpisah — panel inline lama sudah dihapus).
        $this->actingAs($this->admin)->get('/rekap-customer/detail?year=2026&month=10&customer=budi')
            ->assertOk()->assertSee('A1');

        // Link lama ?customer= di halaman index otomatis dialihkan ke halaman detail.
        $this->actingAs($this->admin)->get('/rekap-customer?year=2026&month=10&customer=budi')
            ->assertRedirect(route('recap.customer.detail', ['customer' => 'budi', 'year' => 2026, 'month' => 10]));

        $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10')
            ->assertOk()->assertSee('Oktober 2026');

        $this->actingAs($this->admin)->get('/rekap-file/export?year=2026&month=10')->assertOk();
        $this->actingAs($this->admin)->get('/rekap-customer/export?year=2026&month=10')->assertOk();
    }

    public function test_tombol_detail_customer_membuka_halaman_baru(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-customer?year=2026&month=10')
            ->assertOk()
            ->getContent();

        // Tombol "Detail" di tabel Daftar Customer menautkan ke halaman terpisah
        // (/rekap-customer/detail), bukan anchor #detail-customer di bawah tabel.
        $this->assertMatchesRegularExpression(
            '/<a[^>]*href="[^"]*\/rekap-customer\/detail\?[^"]*customer=budi[^"]*"[^>]*>/',
            $html,
            'Tombol Detail harus menautkan ke halaman /rekap-customer/detail',
        );
        $this->assertStringNotContainsString('id="detail-customer"', $html, 'Panel inline di bawah tabel sudah dihapus');
        $this->assertStringNotContainsString('#detail-customer', $html);
        $this->assertStringNotContainsString('Tutup Detail', $html);

        // Halaman barunya menampilkan judul, tautan kembali, dan daftar pesanan.
        $detail = $this->actingAs($this->admin)->get('/rekap-customer/detail?year=2026&month=10&customer=budi')
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Detail Transaksi: budi', $detail);
        $this->assertStringContainsString('Kembali ke Rekap Per Customer', $detail);
        $this->assertStringContainsString('A1', $detail);
        // Header panel: hanya "Daftar Pesanan" — tanpa nama customer, tanpa hint klik Buka.
        $this->assertStringContainsString('<h2 class="panel-title">Daftar Pesanan</h2>', $detail);
        $this->assertStringNotContainsString('Daftar Pesanan: budi', $detail);
        $this->assertStringNotContainsString('Klik <strong>Buka</strong>', $detail);
        // Kolom No. (urut baris) di tabel detail + header AKSI untuk tombol Buka.
        $this->assertStringContainsString('<th>No.</th>', $detail);
        $this->assertStringContainsString('<td>1</td>', $detail);
        $this->assertStringContainsString('<th>AKSI</th>', $detail);
        // Alignment: No., Toko, Status, Qty, Aksi rata tengah (th & td) via CSS scoped.
        $this->assertStringContainsString('class="table-mkt table-detail-customer"', $detail);
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('.table-mkt.table-detail-customer td:nth-child(6)', $css);
        $this->assertStringContainsString('.table-mkt.table-detail-customer td:nth-child(9) { text-align: center; }', $css);
        $this->assertMatchesRegularExpression('/href="[^"]*\/rekap-customer\?[^"]*year=2026/', $detail, 'Tautan kembali membawa filter');
    }

    public function test_filter_rekap_customer_memakai_selectize_berplaceholder(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-customer?year=2026&month=10')->assertOk()->getContent();

        // Tiga dropdown filter (Provinsi/Pengiriman/Pembayaran) ter-init Selectize
        // (bisa search — ketik langsung di dalam field) + placeholder masing-masing.
        $placeholders = [
            'f-province' => 'Pilih provinsi...',
            'f-shipping' => 'Pilih metode pengiriman...',
            'f-payment' => 'Pilih metode pembayaran...',
        ];
        foreach ($placeholders as $id => $ph) {
            $this->assertMatchesRegularExpression(
                '/<select[^>]*id="'.$id.'"[^>]*data-selectize/',
                $html,
                'Select '.$id.' harus punya atribut data-selectize',
            );
            $this->assertStringContainsString(
                'data-placeholder="'.$ph.'"',
                $html,
                'Select '.$id.' harus punya placeholder "'.$ph.'"',
            );
        }
        $this->assertSame(3, substr_count($html, 'data-selectize'), 'Hanya 3 select filter-bar yang di-selectize-kan');
        $this->assertStringNotContainsString('data-select2', $html, 'Select2 sudah diganti total oleh Selectize');
        $this->assertStringNotContainsString('id="f-period"', $html, 'Select periode gabungan sudah diganti date-range');
        $this->assertStringNotContainsString('id="f-month"', $html, 'Select Bulan sudah diganti date-range preset');
        $this->assertStringNotContainsString('id="f-year"', $html, 'Select Tahun sudah diganti date-range preset');
        $this->assertStringNotContainsString('id="f-shop"', $html, 'Dropdown Toko dihapus dari page-head (pemilihan toko lewat sidebar)');

        // Komponen date-range preset (desain filter tanggal): tombol label +
        // panel preset + From/To + Reset. URL memakai parameter lama
        // ?year=&month= → label periode "Oktober 2026".
        $this->assertStringContainsString('id="dateRange"', $html, 'Komponen date-range ada di filter bar');
        $this->assertStringContainsString('id="dateRangeLabel">Oktober 2026</span>', $html, 'Label dari parameter lama year/month');
        foreach (['today' => 'Hari ini', 'week' => 'Minggu ini', 'month' => 'Bulan ini', 'lastMonth' => 'Bulan Kemarin', 'year' => 'Tahun ini', 'lastYear' => 'Tahun Lalu', 'custom' => 'Pilih Tanggal'] as $preset => $text) {
            $this->assertStringContainsString('data-preset="'.$preset.'"', $html, 'Preset '.$preset.' ada');
            $this->assertStringContainsString('>'.$text.'</button>', $html, 'Teks preset "'.$text.'" ada');
        }
        $this->assertStringContainsString('id="f-from" name="from"', $html, 'Input From ada');
        $this->assertStringContainsString('id="f-to" name="to"', $html, 'Input To ada');
        // Kedua input wajib memakai data-auto-submit — satu-satunya selector yang
        // dicocokkan hook auto-submit (delegasi document + listener langsung);
        // tanpa ini preset/date-range tidak pernah tersubmit otomatis.
        $this->assertMatchesRegularExpression('/<input[^>]*id="f-from"[^>]*data-auto-submit/', $html, 'Input From punya data-auto-submit');
        $this->assertMatchesRegularExpression('/<input[^>]*id="f-to"[^>]*data-auto-submit/', $html, 'Input To punya data-auto-submit');
        $this->assertStringContainsString('class="dr-reset">Reset</button>', $html, 'Tombol Reset ada');

        // Aset Selectize dimuat layout (CSS bootstrap5 + JS) dan Select2 dilepas.
        $this->assertStringContainsString('assets/vendor/selectize/css/selectize.bootstrap5.css', $html);
        $this->assertStringContainsString('assets/vendor/selectize/js/selectize.min.js', $html);
        $this->assertStringNotContainsString('vendor/select2', $html, 'Layout tidak lagi memuat Select2');

        // Binding di app.js: helper selectize (placeholder dari data-placeholder,
        // allowEmptyOption supaya opsi value="" tetap jadi nilai awal) + auto-submit
        // berbasis DELEGASI di document — selectize.init() memanggil $input.replaceWith()
        // yang menghapus handler jQuery langsung di select via cleanData.
        $js = (string) file_get_contents(public_path('assets/js/app.js'));
        $this->assertStringContainsString("jQuery('[data-selectize]').each", $js);
        $this->assertStringContainsString('.selectize(', $js);
        $this->assertStringContainsString("jQuery(document).on('change', '[data-auto-submit]'", $js);
        // Preset date-range mengisi from/to lalu memicu change via jQuery →
        // delegasi di atas menangkapnya (input harus punya data-auto-submit).
        $this->assertStringContainsString("jQuery(drFrom).trigger('change')", $js, 'Preset memicu change pada input From');
        $this->assertStringContainsString('$input.replaceWith()', $js, 'Komentar dokumentasi penyebab bug');
        $this->assertStringNotContainsString('select2', $js, 'app.js bebas referensi select2');

        $this->assertFileExists(public_path('assets/vendor/selectize/js/selectize.min.js'));
        $this->assertFileExists(public_path('assets/vendor/selectize/css/selectize.bootstrap5.css'));
    }

    public function test_rekap_customer_default_rentang_minggu_ini(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-customer')->assertOk()->getContent();

        // Tanpa parameter → default "Minggu ini" (Senin–Minggu) dihitung server
        // dan dirender ke input from/to + atribut data-week-* untuk tombol Reset.
        $monday = new \DateTimeImmutable('monday this week');
        $sunday = $monday->modify('+6 days');
        $from = $monday->format('Y-m-d');
        $to = $sunday->format('Y-m-d');
        $this->assertStringContainsString('name="from" value="'.$from.'"', $html, 'Input from default Senin minggu berjalan');
        $this->assertStringContainsString('name="to" value="'.$to.'"', $html, 'Input to default Minggu minggu berjalan');
        $this->assertStringContainsString('id="dateRangeLabel">Minggu ini</span>', $html, 'Label default "Minggu ini"');
        $this->assertStringContainsString('data-week-from="'.$from.'"', $html, 'data-week-from untuk Reset');
        $this->assertStringContainsString('data-week-to="'.$to.'"', $html, 'data-week-to untuk Reset');
    }
}
