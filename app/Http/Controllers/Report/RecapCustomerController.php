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

class RecapCustomerController extends Controller
{
    public function __construct(
        private readonly CustomerReportService $customers,
        private readonly FileRecapService $recap,
    ) {}

    public function index(Request $request): View
    {
        $shops = $this->recap->shopOptions();
        $shopCode = (string) $request->query('shop', '');
        $shopId = null;
        foreach ($shops as $s) {
            if ($s['code'] === $shopCode) {
                $shopId = $s['id'];
            }
        }

        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        $year = $this->cleanInt($request->query('year'), 2000, 2100);
        $month = $this->cleanInt($request->query('month'), 1, 12);
        $search = trim((string) $request->query('q', ''));
        $sort = (string) $request->query('sort', 'subtotal');
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $page = max(1, (int) $request->query('page', 1));

        $filter = new ReportFilter($shopId, $shopCode ?: null, $year, $month, null, null, $marketplace);
        try {
            $data = $this->customers->paginate($filter, ['search' => $search, 'sort' => $sort, 'dir' => $dir], 1, 100000); // semua baris → DataTables
        } catch (\Throwable $e) {
            $data = ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => 25, 'last_page' => 1];
        }
        $selected = (string) $request->query('customer', '');
        $detail = $selected !== '' ? $this->customers->detail($filter, $selected, 50) : collect();

        return view('customers.index', [
            'shops' => $shops,
            'shopCode' => $shopCode,
            'marketplace' => $marketplace,
            'marketplaces' => $this->recap->marketplaceOptions(),
            'year' => $year,
            'month' => $month,
            'years' => $this->recap->availableYears($shopId, $marketplace),
            'q' => $search,
            'sort' => $sort,
            'dir' => $dir,
            'data' => $data,
            'filter' => $filter,
            'selectedCustomer' => $selected,
            'detail' => $detail,
        ]);
    }

    public function export(Request $request, ExcelExporter $exporter): Response
    {
        $shopCode = (string) $request->query('shop', '');
        $shopId = Shop::query()->where('code', $shopCode)->value('id');
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        $year = $this->cleanInt($request->query('year'), 2000, 2100);
        $month = $this->cleanInt($request->query('month'), 1, 12);
        $search = trim((string) $request->query('q', ''));
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        $filter = new ReportFilter($shopId ? (int) $shopId : null, $shopCode ?: null, $year, $month, null, null, $marketplace);

        $rows = $this->customers->all($filter, 20000);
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

    private function cleanInt(mixed $value, int $min, int $max): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $n = (int) $value;
            if ($n >= $min && $n <= $max) {
                return $n;
            }
        }

        return null;
    }
}
