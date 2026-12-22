<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Reporting\CustomerReportService;
use App\Services\Reporting\ExcelExporter;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Support\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Halaman Rekap per Customer — desain baru: filter tunggal (periode bulanan,
 * provinsi, metode pengiriman, metode pembayaran), kartu ringkasan,
 * panel Daftar Customer dengan mayoritas metode per customer; detail per
 * user kini halaman terpisah (route recap.customer.detail).
 */
class RecapCustomerController extends Controller
{
    public function __construct(
        private FileRecapService $recap,
        private CustomerReportService $customers,
    ) {
    }

    public function index(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        $shops = $this->recap->shopOptions();
        $shopCode = (string) $request->query('shop', '');
        $shopId = null;
        $shopName = '';
        foreach ($shops as $s) {
            if ($s['code'] === $shopCode) {
                $shopId = $s['id'];
                $shopName = (string) $s['name'];
            }
        }

        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        [$year, $month] = $this->parsePeriod($request);
        $province = trim((string) $request->query('province', ''));
        $shipping = trim((string) $request->query('shipping', ''));
        $payment = trim((string) $request->query('payment', ''));
        $search = trim((string) $request->query('q', ''));
        $sort = (string) $request->query('sort', 'orders');
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $filter = new ReportFilter($shopId, $shopCode ?: null, $year, $month, null, null, $marketplace);
        $rowOpts = ['province' => $province, 'shipping' => $shipping, 'payment' => $payment];

        try {
            $data = $this->customers->paginate($filter, ['search' => $search, 'sort' => $sort, 'dir' => $dir] + $rowOpts, 1, 100000);
        } catch (\Throwable) {
            $data = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'last_page' => 1];
        }
        try {
            $summary = $this->customers->summary($filter, $rowOpts);
        } catch (\Throwable) {
            $summary = ['customers' => 0, 'orders' => 0, 'nominal' => 0, 'top_customer' => null, 'top_province' => null];
        }
        try {
            $options = $this->customers->filterOptions($filter);
        } catch (\Throwable) {
            $options = ['provinces' => [], 'shippings' => [], 'payments' => []];
        }

        // Opsi Periode Transaksi: "YYYY-MM" per bulan, dari data yang tersedia.
        $years = $this->recap->availableYears($shopId, $marketplace);
        rsort($years);
        $periodOptions = [];
        foreach ($years as $y) {
            for ($m = 12; $m >= 1; $m--) {
                $periodOptions[] = ['value' => sprintf('%04d-%02d', $y, $m), 'label' => period_label_id((int) $y, $m)];
            }
        }

        // Link lama ?customer=… (panel inline lama) dialihkan ke halaman detail baru.
        $selected = (string) $request->query('customer', '');
        if ($selected !== '') {
            return redirect()->route('recap.customer.detail', array_filter([
                'customer' => $selected,
                'shop' => $shopCode, 'marketplace' => $marketplace,
                'year' => $year, 'month' => $month,
                'province' => $province, 'shipping' => $shipping, 'payment' => $payment,
                'q' => $search,
            ]));
        }

        return view('customers.index', [
            'shops' => $shops,
            'shopCode' => $shopCode,
            'shopName' => $shopName,
            'marketplace' => $marketplace,
            'marketplaces' => $this->recap->marketplaceOptions(),
            'year' => $year,
            'month' => $month,
            'period' => ($year !== null && $month !== null) ? sprintf('%04d-%02d', $year, $month) : '',
            'periodOptions' => $periodOptions,
            'province' => $province,
            'shipping' => $shipping,
            'payment' => $payment,
            'provinces' => $options['provinces'],
            'shippings' => $options['shippings'],
            'payments' => $options['payments'],
            'summary' => $summary,
            'years' => $years,
            'q' => $search,
            'sort' => $sort,
            'dir' => $dir,
            'data' => $data,
            'filter' => $filter,
        ]);
    }

    /**
     * Halaman baru "Detail Transaksi per Customer" — tombol Detail di tabel
     * Daftar Customer membuka halaman ini (bukan panel inline di bawah tabel).
     */
    public function detail(Request $request): View|\Illuminate\Http\RedirectResponse
    {
        $shops = $this->recap->shopOptions();
        $shopCode = (string) $request->query('shop', '');
        $shopId = null;
        $shopName = '';
        foreach ($shops as $s) {
            if ($s['code'] === $shopCode) {
                $shopId = $s['id'];
                $shopName = (string) $s['name'];
            }
        }

        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        [$year, $month] = $this->parsePeriod($request);
        $province = trim((string) $request->query('province', ''));
        $shipping = trim((string) $request->query('shipping', ''));
        $payment = trim((string) $request->query('payment', ''));
        $search = trim((string) $request->query('q', ''));
        $selected = (string) $request->query('customer', '');

        $backParams = array_filter([
            'shop' => $shopCode, 'marketplace' => $marketplace,
            'year' => $year, 'month' => $month,
            'province' => $province, 'shipping' => $shipping, 'payment' => $payment,
            'q' => $search,
        ], fn ($v) => $v !== null && $v !== '');

        if ($selected === '') {
            return redirect()->route('recap.customer', $backParams);
        }

        $filter = new ReportFilter($shopId, $shopCode ?: null, $year, $month, null, null, $marketplace);
        $rowOpts = ['province' => $province, 'shipping' => $shipping, 'payment' => $payment];
        try {
            $detail = $this->customers->detail($filter, $selected, 50, $rowOpts);
        } catch (\Throwable) {
            $detail = collect();
        }

        return view('customers.detail', [
            'shopCode' => $shopCode,
            'shopName' => $shopName,
            'marketplace' => $marketplace,
            'year' => $year,
            'month' => $month,
            'province' => $province,
            'shipping' => $shipping,
            'payment' => $payment,
            'q' => $search,
            'backParams' => $backParams,
            'selectedCustomer' => $selected,
            'detail' => $detail,
            'filter' => $filter,
        ]);
    }

    public function export(Request $request, ExcelExporter $exporter): Response
    {
        $shopCode = (string) $request->query('shop', '');
        $shopId = Shop::query()->where('code', $shopCode)->value('id');
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        [$year, $month] = $this->parsePeriod($request);
        $filter = new ReportFilter($shopId ? (int) $shopId : null, $shopCode ?: null, $year, $month, null, null, $marketplace);

        $rows = $this->customers->all($filter, 20000, [
            'province' => trim((string) $request->query('province', '')),
            'shipping' => trim((string) $request->query('shipping', '')),
            'payment' => trim((string) $request->query('payment', '')),
        ]);
        $sheet = [
            'title' => 'Rekap Customer',
            'heading' => ['Rekap per Customer', 'Filter: '.$filter->label().' | Toko: '.($shopCode !== '' ? ucfirst($shopCode) : 'Semua').' | Marketplace: '.$filter->marketplaceLabel()],
            'headers' => ['Username Pembeli', 'Jumlah Pesanan', 'Total Produk', 'Total Subtotal (Rp)', 'Completed', 'Cancelled', 'Return', 'Total Refund (Rp)', 'Pembelian Terakhir'],
            'rows' => array_map(fn ($r) => [
                $r['buyer_username'], $r['orders'], (float) $r['items'], (float) $r['subtotal'],
                $r['completed'], $r['cancelled'], $r['returns'], (float) $r['refund'],
                $r['last_order'] ? substr((string) $r['last_order'], 0, 16) : '-',
            ], $rows),
            'widths' => [24, 16, 14, 18, 12, 12, 10, 16, 18],
        ];
        ActivityLogger::log('export_report', 'Unduh rekap customer ('.$filter->label().'): '.count($rows).' customer');

        return $exporter->download([$sheet], 'rekap_customer_'.date('Ymd_His').'.xlsx');
    }

    /**
     * Periode tunggal "YYYY-MM" (desain baru) — mundur kompatibel dengan
     * parameter lama ?year=&month=.
     *
     * @return array{0: ?int, 1: ?int}
     */
    private function parsePeriod(Request $request): array
    {
        $year = null;
        $month = null;
        $period = (string) $request->query('period', '');
        if (preg_match('/^(\d{4})-(\d{1,2})$/', $period, $pm) === 1) {
            $py = (int) $pm[1];
            $pmth = (int) $pm[2];
            if ($py >= 2000 && $py <= 2100 && $pmth >= 1 && $pmth <= 12) {
                $year = $py;
                $month = $pmth;
            }
        }
        if ($year === null) {
            $year = $this->cleanInt($request->query('year'), 2000, 2100);
        }
        if ($month === null) {
            $month = $this->cleanInt($request->query('month'), 1, 12);
        }

        return [$year, $month];
    }

    private function cleanInt($value, int $min, int $max): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $v = filter_var($value, FILTER_VALIDATE_INT);

        return $v !== false && $v >= $min && $v <= $max ? $v : null;
    }
}
