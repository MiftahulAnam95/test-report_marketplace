<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Services\Reporting\CustomerReportService;
use App\Services\Reporting\ExcelExporter;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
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
        [$from, $to, $year, $month] = $this->resolveRange($request);
        $weekStart = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);
        $weekFrom = $weekStart->toDateString();
        $weekTo = $weekStart->addDays(6)->toDateString();
        $province = trim((string) $request->query('province', ''));
        $shipping = trim((string) $request->query('shipping', ''));
        $payment = trim((string) $request->query('payment', ''));
        $search = trim((string) $request->query('q', ''));
        $sort = (string) $request->query('sort', 'orders');
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';

        $filter = new ReportFilter($shopId, $shopCode ?: null, $year, $month, $from, $to, $marketplace);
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

        // Link lama ?customer=… (panel inline lama) dialihkan ke halaman detail baru.
        $selected = (string) $request->query('customer', '');
        if ($selected !== '') {
            return redirect()->route('recap.customer.detail', array_filter([
                'customer' => $selected,
                'shop' => $shopCode, 'marketplace' => $marketplace,
                'from' => $from, 'to' => $to,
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
            'from' => $from,
            'to' => $to,
            'weekFrom' => $weekFrom,
            'weekTo' => $weekTo,
            'rangeLabel' => $this->rangeLabel($from, $to, $year, $month),
            'province' => $province,
            'shipping' => $shipping,
            'payment' => $payment,
            'provinces' => $options['provinces'],
            'shippings' => $options['shippings'],
            'payments' => $options['payments'],
            'summary' => $summary,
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
        [$from, $to, $year, $month] = $this->resolveRange($request);
        $province = trim((string) $request->query('province', ''));
        $shipping = trim((string) $request->query('shipping', ''));
        $payment = trim((string) $request->query('payment', ''));
        $search = trim((string) $request->query('q', ''));
        $selected = (string) $request->query('customer', '');

        $backParams = array_filter([
            'shop' => $shopCode, 'marketplace' => $marketplace,
            'from' => $from, 'to' => $to,
            'year' => $year, 'month' => $month,
            'province' => $province, 'shipping' => $shipping, 'payment' => $payment,
            'q' => $search,
        ], fn ($v) => $v !== null && $v !== '');

        if ($selected === '') {
            return redirect()->route('recap.customer', $backParams);
        }

        $filter = new ReportFilter($shopId, $shopCode ?: null, $year, $month, $from, $to, $marketplace);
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
        [$from, $to, $year, $month] = $this->resolveRange($request);
        $filter = new ReportFilter($shopId ? (int) $shopId : null, $shopCode ?: null, $year, $month, $from, $to, $marketplace);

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
    /**
     * Rentang filter halaman Rekap Customer: `from`/`to` (prioritas; year/month
     * diabaikan bila rentang ada) → parameter lama `year`/`month`/`period` →
     * default **Minggu ini** (Senin–Minggu, ISO-8601) sesuai desain filter tanggal.
     *
     * @return array{0: ?string, 1: ?string, 2: ?int, 3: ?int} [from, to, year, month]
     */
    private function resolveRange(Request $request): array
    {
        $from = ReportFilter::cleanDate($request->query('from'));
        $to = ReportFilter::cleanDate($request->query('to'));
        if ($from !== null || $to !== null) {
            $from ??= $to;
            $to ??= $from;
            if ($from > $to) {
                [$from, $to] = [$to, $from];
            }

            return [$from, $to, null, null];
        }

        [$year, $month] = $this->parsePeriod($request);
        if ($year !== null || $month !== null) {
            return [null, null, $year, $month];
        }

        $monday = CarbonImmutable::now()->startOfWeek(CarbonImmutable::MONDAY);

        return [$monday->toDateString(), $monday->addDays(6)->toDateString(), null, null];
    }

    /**
     * Label tombol date-range: cocokkan from/to dengan preset (Hari ini … Tahun
     * Lalu); bila memakai parameter lama, tampilkan label periode bulan/tahun.
     */
    private function rangeLabel(?string $from, ?string $to, ?int $year, ?int $month): string
    {
        if ($from !== null && $to !== null) {
            $today = CarbonImmutable::today();
            $weekStart = $today->startOfWeek(CarbonImmutable::MONDAY);
            $presets = [
                'Hari ini' => [$today->toDateString(), $today->toDateString()],
                'Minggu ini' => [$weekStart->toDateString(), $weekStart->addDays(6)->toDateString()],
                'Bulan ini' => [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()],
                'Bulan Kemarin' => [$today->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->subMonthNoOverflow()->endOfMonth()->toDateString()],
                'Tahun ini' => [$today->startOfYear()->toDateString(), $today->endOfYear()->toDateString()],
                'Tahun Lalu' => [$today->subYear()->startOfYear()->toDateString(), $today->subYear()->endOfYear()->toDateString()],
            ];
            foreach ($presets as $label => $range) {
                if ($range[0] === $from && $range[1] === $to) {
                    return $label;
                }
            }

            return 'Pilih Tanggal';
        }
        if ($year !== null && $month !== null) {
            return period_label_id($year, $month);
        }
        if ($year !== null) {
            return (string) $year;
        }
        if ($month !== null) {
            return 'Bulan '.$month;
        }

        return 'Semua Tanggal';
    }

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
