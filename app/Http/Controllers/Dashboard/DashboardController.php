<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\ImportFile;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Services\Reporting\SalesReportService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private readonly SalesReportService $sales,
        private readonly FileRecapService $recap,
    ) {}

    public function index(Request $request): View
    {
        $filter = ReportFilter::fromRequest($request);
        $summary = $this->sales->summary($filter);
        $prevFilter = new ReportFilter($filter->shopId, $filter->shopCode, $filter->year, $filter->month, null, null);
        $prevRange = [$filter->previousRange(), $filter->yearFor()];

        // Ringkasan periode sebelumnya (bulan lalu atau rentang setara).
        $previous = $this->previousSummary($filter);
        $trend = $this->sales->monthlyTrend($filter);
        $statusBreakdown = $this->sales->statusBreakdown($filter);
        $topProducts = $this->sales->topProducts($filter, 8);
        $topCustomers = $this->sales->topCustomers($filter, 8);
        $exceptions = $this->sales->exceptionTrend($filter);
        $byShop = $this->sales->salesByShop($filter);

        $recentFiles = ImportFile::query()
            ->with(['shop:id,name', 'period:id,label'])
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('dashboard.index', [
            'filter' => $filter,
            'shops' => $this->recap->shopOptions(),
            'years' => $this->recap->availableYears($filter->shopId),
            'summary' => $summary,
            'previous' => $previous,
            'trend' => $trend,
            'statusBreakdown' => $statusBreakdown,
            'topProducts' => $topProducts,
            'topCustomers' => $topCustomers,
            'exceptions' => $exceptions,
            'byShop' => $byShop,
            'recentFiles' => $recentFiles,
            'empty' => $this->sales->isEmpty(),
        ]);
    }

    /** Ringkasan pembanding: bulan sebelumnya (bila filter bulanan) atau rentang sebelumya. */
    private function previousSummary(ReportFilter $filter): array
    {
        if ($filter->from !== null) {
            [$start, $end] = $filter->previousRange();
            $from = substr($start, 0, 10);
            $to = \Carbon\CarbonImmutable::parse($end)->subDay()->format('Y-m-d');

            return $this->sales->summary(new ReportFilter($filter->shopId, $filter->shopCode, null, null, $from, $to));
        }
        $year = $filter->yearFor();
        $month = $filter->month ?? (int) now()->format('n');
        $prev = \Carbon\CarbonImmutable::create($year, $month, 1)->subMonthNoOverflow();

        return $this->sales->summary(new ReportFilter($filter->shopId, $filter->shopCode, (int) $prev->format('Y'), (int) $prev->format('n'), null, null));
    }
}
