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

        // Ringkasan periode sebelumnya (bulan lalu, tahun lalu, atau rentang setara).
        $previous = $this->sales->previousSummary($filter);
        $previousLabel = $this->sales->previousLabel($filter);
        $trend = $this->sales->monthlyTrend($filter);
        $comparison = $this->sales->comparisonTrend($filter);
        $statusBreakdown = $this->sales->statusBreakdown($filter);
        $topProducts = $this->sales->topProducts($filter, 8);
        $topCustomers = $this->sales->topCustomers($filter, 8);
        $exceptions = $this->sales->exceptionTrend($filter);
        $byShop = $this->sales->salesByShop($filter);

        $recentFiles = ImportFile::query()
            ->with(['shop:id,name', 'period:id,label'])
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->when($filter->marketplace !== null, fn ($q) => $q->whereHas('account', fn ($a) => $a->where('marketplace', $filter->marketplace)))
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return view('dashboard.index', [
            'filter' => $filter,
            'shops' => $this->recap->shopOptions(),
            'marketplaces' => $this->recap->marketplaceOptions(),
            'years' => $this->recap->availableYears($filter->shopId, $filter->marketplace),
            'summary' => $summary,
            'previous' => $previous,
            'previousLabel' => $previousLabel,
            'trend' => $trend,
            'comparison' => $comparison,
            'statusBreakdown' => $statusBreakdown,
            'topProducts' => $topProducts,
            'topCustomers' => $topCustomers,
            'exceptions' => $exceptions,
            'byShop' => $byShop,
            'recentFiles' => $recentFiles,
            'empty' => $this->sales->isEmpty(),
        ]);
    }
}
