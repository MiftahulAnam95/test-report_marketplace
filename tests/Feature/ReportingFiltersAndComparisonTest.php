<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\MarketplaceAccount;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Shop;
use App\Models\User;
use App\Services\Import\ImportService;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Services\Reporting\SalesReportService;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * PHASE 9: filter marketplace, rentang tanggal (from/to), perbandingan periode,
 * ringkasan pembanding di dashboard, dan estimasi sisa waktu (ETA) progress.
 */
class ReportingFiltersAndComparisonTest extends TestCase
{
    private User $admin;

    private MarketplaceAccount $shopee;

    private MarketplaceAccount $tokopedia;

    protected function setUp(): void
    {
        parent::setUp();
        $seeded = $this->seedBertamed();
        $this->shopee = $seeded['account'];
        // Akun marketplace kedua pada toko yang sama → menguji filter marketplace.
        $this->tokopedia = MarketplaceAccount::create([
            'shop_id' => $seeded['shop']->id, 'marketplace' => 'tokopedia', 'account_key' => 'bertamed-tokopedia',
            'label' => 'Bertamed — Tokopedia', 'is_active' => true,
        ]);
        $this->admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');

        // Oktober 2026: 2 pesanan Shopee + 1 pesanan Tokopedia.
        // November 2026: 1 pesanan Shopee (pembanding bulanan).
        // Oktober 2025: 1 pesanan Shopee (pembanding tahunan untuk tren).
        $svc = app(ImportService::class);
        $store = fn ($upload, $type, array $extra = []) => $svc->store($upload, $extra + [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => $type,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->admin);

        $store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('S1', [3 => '2026-10-01 08:00:00', 10 => '100.000', 8 => '100.000', 11 => 'budi']),
            $this->orderRow('S2', [3 => '2026-10-02 08:00:00', 10 => '50.000', 8 => '50.000', 11 => 'siti']),
            $this->orderRow('S3', [3 => '2026-11-05 08:00:00', 10 => '40.000', 8 => '40.000', 11 => 'andi']),
        ], 'Order.Shopee.xlsx'), 'order_all');

        $store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('T1', [3 => '2026-10-03 08:00:00', 10 => '75.000', 8 => '75.000', 11 => 'dewi']),
        ], 'Order.Tokopedia.xlsx'), 'order_all', ['marketplace' => 'tokopedia']);

        $store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('LY1', [3 => '2025-10-10 08:00:00', 10 => '30.000', 8 => '30.000', 11 => 'eko']),
        ], 'Order.2025.xlsx'), 'order_all', ['period_start' => '2025-10-01', 'period_end' => '2025-10-31']);

        // Return utk S1 (Shopee) supaya filter marketplace juga menguji sales_returns.
        $store($this->makeXlsx($this->returnHeaders(), [
            ['RET-S1', 'S1', '2026-10-01 08:00:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Rusak', '20.000', '2026-10-20 10:00:00', 'Diterima'],
        ], 'Return.Okt.xlsx'), 'return');
    }

    public function test_ringkasan_dan_tren_terfilter_marketplace(): void
    {
        $svc = app(SalesReportService::class);

        // Semua marketplace Oktober 2026: S1, S2 (Shopee) + T1 (Tokopedia); S3 November tidak ikut.
        $all = $svc->summary(new ReportFilter(null, null, 2026, 10, null, null));
        $this->assertSame(3, $all['orders']);
        $this->assertSame(225.0, $all['omzet']);
        $this->assertSame(1, $all['returns']);
        $this->assertSame(20.0, $all['refund']);

        // Hanya Shopee: S1, S2 saja.
        $shopee = $svc->summary(new ReportFilter(null, null, 2026, 10, null, null, 'shopee'));
        $this->assertSame(2, $shopee['orders']);
        $this->assertSame(150.0, $shopee['omzet']);
        $this->assertSame(1, $shopee['returns']);
        $this->assertSame(20.0, $shopee['refund']);

        // Hanya Tokopedia: T1 saja, tanpa return.
        $tokped = $svc->summary(new ReportFilter(null, null, 2026, 10, null, null, 'tokopedia'));
        $this->assertSame(1, $tokped['orders']);
        $this->assertSame(75.0, $tokped['omzet']);
        $this->assertSame(0, $tokped['returns']);
        $this->assertSame(0.0, $tokped['refund']);

        // Marketplace tanpa akun → nol (bukan error).
        $none = $svc->summary(new ReportFilter(null, null, 2026, 10, null, null, 'lazada'));
        $this->assertSame(0, $none['orders']);

        // Tren bulanan + status + produk + customer + per toko ikut terfilter.
        $trend = $svc->monthlyTrend(new ReportFilter(null, null, 2026, 10, null, null, 'shopee'));
        $this->assertSame(2, $trend[10]['orders']);
        $this->assertSame(1, $trend[11]['orders']);

        $status = $svc->statusBreakdown(new ReportFilter(null, null, 2026, 10, null, null, 'tokopedia'));
        $this->assertSame(1, $status['completed']);
        $this->assertSame(0, $status['cancelled']);

        $products = $svc->topProducts(new ReportFilter(null, null, 2026, 10, null, null, 'tokopedia'));
        $this->assertCount(1, $products);
        $this->assertSame(75.0, $products[0]['subtotal']);

        $customers = $svc->topCustomers(new ReportFilter(null, null, 2026, 10, null, null, 'tokopedia'));
        $this->assertSame(['dewi'], array_column($customers, 'buyer_username'));

        $byShop = $svc->salesByShop(new ReportFilter(null, null, 2026, 10, null, null, 'tokopedia'));
        $this->assertSame(75.0, $byShop[0]['omzet']);
    }

    public function test_from_request_membersihkan_marketplace_tidak_dikenal(): void
    {
        $unknown = ReportFilter::fromRequest(Request::create('/?marketplace=lazada&year=2026&month=10'));
        $this->assertNull($unknown->marketplace);

        $valid = ReportFilter::fromRequest(Request::create('/?marketplace=tokopedia&year=2026&month=10'));
        $this->assertSame('tokopedia', $valid->marketplace);
        $this->assertSame('Tokopedia', $valid->marketplaceLabel());
        $this->assertStringContainsString('Tokopedia', $valid->label());

        $inject = ReportFilter::fromRequest(Request::create('/?marketplace='.urlencode("shopee' OR 1=1")));
        $this->assertNull($inject->marketplace);
    }

    public function test_default_dashboard_bulan_semua_bulan(): void
    {
        // Tanpa parameter: tahun = tahun terakhir berdata, bulan = null →
        // select Bulan menampilkan "Semua Bulan" (bukan bulan berjalan).
        $default = ReportFilter::fromRequest(Request::create('/'));
        $this->assertNull($default->month);
        $this->assertNotNull($default->year);

        $html = $this->actingAs($this->admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('Semua Bulan', $html);
        $this->assertStringNotContainsString('Periode:', $html, 'Label Periode sudah dihapus dari filter bar');
    }

    public function test_rentang_tanggal_from_to_menggantikan_filter_bulan(): void
    {
        $svc = app(SalesReportService::class);

        // Rentang 1–2 Oktober 2026 (S1 + S2 = 150rb), T1 tanggal 3 tidak ikut.
        $range = $svc->summary(new ReportFilter(null, null, null, null, '2026-10-01', '2026-10-02'));
        $this->assertSame(2, $range['orders']);
        $this->assertSame(150.0, $range['omzet']);

        // from > to ditukar otomatis oleh fromRequest.
        $filter = ReportFilter::fromRequest(Request::create('/?from=2026-10-02&to=2026-10-01'));
        $this->assertSame('2026-10-01', $filter->from);
        $this->assertSame('2026-10-02', $filter->to);
        $this->assertSame(2, $svc->summary($filter)['orders']);

        // Hanya from → to = from (satu hari).
        $oneDay = ReportFilter::fromRequest(Request::create('/?from=2026-10-03'));
        $this->assertSame('2026-10-03', $oneDay->to);
        $this->assertSame(1, $svc->summary($oneDay)['orders']);
        $this->assertSame('dewi', $svc->topCustomers($oneDay)[0]['buyer_username']);

        // Tanggal tidak valid diabaikan.
        $bad = ReportFilter::fromRequest(Request::create('/?from=2026-13-99&year=2026&month=10'));
        $this->assertNull($bad->from);
        $this->assertSame(10, $bad->month);
    }

    public function test_ringkasan_dan_tren_pembanding_periode(): void
    {
        $svc = app(SalesReportService::class);
        $oct = new ReportFilter(null, null, 2026, 10, null, null);

        // Pembanding bulanan: September 2026 (kosong).
        $prevFilter = $svc->previousFilter($oct);
        $this->assertSame(2026, $prevFilter->year);
        $this->assertSame(9, $prevFilter->month);
        $this->assertSame(0, $svc->summary($prevFilter)['orders']);

        // Pembanding November: Oktober (3 pesanan).
        $nov = new ReportFilter(null, null, 2026, 11, null, null);
        $this->assertSame(10, $svc->previousFilter($nov)->month);
        $this->assertSame(3, $svc->previousSummary($nov)['orders']);
        $this->assertStringContainsString('Oktober 2026', $svc->previousLabel($nov));

        // Pembanding tahunan (tanpa bulan): 2025.
        $year = new ReportFilter(null, null, 2026, null, null, null);
        $this->assertSame(2025, $svc->previousFilter($year)->year);
        $this->assertSame(1, $svc->previousSummary($year)['orders']);
        $this->assertStringContainsString('Tahun 2025', $svc->previousLabel($year));

        // Pembanding rentang tanggal: 2 hari sebelumnya (29 Sep–30 Sep).
        $range = new ReportFilter(null, null, null, null, '2026-10-01', '2026-10-02');
        $prevRange = $svc->previousFilter($range);
        $this->assertSame('2026-09-29', $prevRange->from);
        $this->assertSame('2026-09-30', $prevRange->to);

        // Filter marketplace ikut terbawa ke periode pembanding.
        $mp = new ReportFilter(null, null, 2026, 11, null, null, 'shopee');
        $this->assertSame('shopee', $svc->previousFilter($mp)->marketplace);

        // Tren pembanding: Oktober 2026 (3) vs Oktober 2025 (1 pesanan Rp30rb).
        $cmp = $svc->comparisonTrend($oct);
        $this->assertSame(2026, $cmp['year']);
        $this->assertSame(2025, $cmp['previous_year']);
        $this->assertCount(12, $cmp['current']);
        $this->assertCount(12, $cmp['previous']);
        $this->assertSame(3, $cmp['current'][9]['orders']);
        $this->assertSame(1, $cmp['previous'][9]['orders']);
        $this->assertSame(30.0, $cmp['previous'][9]['omzet']);
    }

    public function test_rekap_per_file_dan_customer_terfilter_marketplace(): void
    {
        $recap = app(FileRecapService::class);

        $all = $recap->yearOverview(2026, null);
        $shopee = $recap->yearOverview(2026, null, 'shopee');
        $tokped = $recap->yearOverview(2026, null, 'tokopedia');

        $this->assertSame(3, $all['months'][10]['orders']);       // S1, S2 (Shopee) + T1 (Tokopedia)
        $this->assertSame(2, $shopee['months'][10]['orders']);    // S1, S2 saja
        $this->assertSame(1, $tokped['months'][10]['orders']);    // T1 saja

        $this->assertSame(1, $recap->monthFiles(2026, 10, null, 'shopee')->where('file_type', 'order_all')->count());
        $this->assertSame(1, $recap->monthFiles(2026, 10, null, 'tokopedia')->where('file_type', 'order_all')->count());
        $this->assertSame(1, $recap->monthFiles(2026, 10, null, 'shopee')->where('file_type', 'return')->count());
        $this->assertSame(0, $recap->monthFiles(2026, 10, null, 'tokopedia')->where('file_type', 'return')->count());

        $this->assertSame(1, app(SalesReportService::class)->monthRecap(2026, 10, null, 'tokopedia')['orders']);
        $this->assertSame(2, app(SalesReportService::class)->monthRecap(2026, 10, null, 'shopee')['orders']);

        $options = array_column($recap->marketplaceOptions(), 'code');
        $this->assertContains('shopee', $options);
        $this->assertContains('tokopedia', $options);
        $this->assertContains(2026, $recap->availableYears(null, 'shopee'));
    }

    public function test_halaman_dashboard_menampilkan_filter_baru_data_pembanding(): void
    {
        $this->actingAs($this->admin)->get('/?year=2026&month=10')
            ->assertOk()
            ->assertSee('name="marketplace"', false)
            ->assertSee('name="from"', false)
            ->assertSee('name="to"', false)
            ->assertSee('data-compare', false)
            ->assertSee('&quot;previous_year&quot;:2025', false);

        // November (1 pesanan) vs Oktober (3 pesanan) → delta nyata dengan label pembanding.
        $this->actingAs($this->admin)->get('/?year=2026&month=11')
            ->assertOk()
            ->assertSee('-66,7% vs Oktober 2026');

        $this->actingAs($this->admin)->get('/?year=2026&month=10&marketplace=tokopedia')
            ->assertOk()
            ->assertSee('Tokopedia')
            ->assertSee('dewi')
            ->assertDontSee('siti');

        // Label "Periode: …" + badge "Rentang tanggal" dihapus dari filter bar Dashboard.
        $this->actingAs($this->admin)->get('/?from=2026-10-01&to=2026-10-02')
            ->assertOk()
            ->assertDontSee('Periode:')
            ->assertDontSee('Rentang tanggal');

        $this->actingAs($this->admin)->get('/dashboard-transaksi?year=2026&month=10&marketplace=shopee')
            ->assertOk()
            ->assertSee('data-compare', false)
            ->assertSee('budi');

        $this->actingAs($this->admin)->get('/transaksi?year=2026&month=10&marketplace=tokopedia')
            ->assertOk()->assertSee('T1')->assertSee('dewi')->assertDontSee('budi')->assertDontSee('siti');

        $this->actingAs($this->admin)->get('/rekap-customer?year=2026&month=10&marketplace=tokopedia')
            ->assertOk()->assertSee('dewi')->assertDontSee('siti');

        $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10&marketplace=tokopedia')
            ->assertOk()->assertSee('Order.Tokopedia.xlsx')->assertDontSee('Order.Shopee.xlsx');

        $this->actingAs($this->admin)->get('/laporan-pajak?year=2026&month=10&marketplace=tokopedia')
            ->assertOk();

        $this->actingAs($this->admin)->get('/hasil-parsing?marketplace=tokopedia')
            ->assertOk()->assertSee('Order.Tokopedia.xlsx')->assertDontSee('Order.Shopee.xlsx');

        $this->actingAs($this->admin)->get('/transaksi/export?year=2026&month=10&marketplace=tokopedia')->assertOk();
    }

    public function test_eta_progress_dihitung_dari_laju_nyata(): void
    {
        $file = ImportFile::query()->where('file_type', 'order_all')->firstOrFail();
        $file->update([
            'status' => ImportFile::STATUS_PROCESSING,
            'total_rows' => 1000,
            'processed_rows' => 250,
            'started_at' => now()->subSeconds(50),
        ]);

        $payload = $this->actingAs($this->admin)->get('/hasil-parsing/'.$file->id.'/progress')->assertOk()->json();
        // 250 baris dalam 50 detik = 5 baris/detik → sisa 750 baris ≈ 150 detik.
        $this->assertNotNull($payload['eta_seconds']);
        $this->assertGreaterThanOrEqual(120, $payload['eta_seconds']);
        $this->assertLessThanOrEqual(180, $payload['eta_seconds']);

        // Selesai → ETA 0.
        $file->update(['status' => ImportFile::STATUS_COMPLETED]);
        $done = $this->actingAs($this->admin)->get('/hasil-parsing/'.$file->id.'/progress')->assertOk()->json();
        $this->assertSame(0, $done['eta_seconds']);

        // Belum ada baris diproses → null (UI menampilkan status tanpa ETA).
        $file->update(['status' => ImportFile::STATUS_QUEUED, 'processed_rows' => 0, 'total_rows' => 0, 'started_at' => null]);
        $queued = $this->actingAs($this->admin)->get('/hasil-parsing/'.$file->id.'/progress')->assertOk()->json();
        $this->assertNull($queued['eta_seconds']);
    }
}
