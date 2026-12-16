<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Support\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Halaman Laporan Pajak — FONDASI.
 * Menampilkan komponen nilai keuangan yang sudah dapat dihitung dari data
 * transaksi (penjualan, pembatalan, refund, kompensasi, nilai bersih) dan
 * komponen yang menunggu data settlement (biaya marketplace, biaya admin).
 * Tarif pajak TIDAK ditetapkan di sini; konfigurasi diatur di Pengaturan.
 */
class TaxReportController extends Controller
{
    public function __construct(private readonly FileRecapService $recap) {}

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
        $year = null;
        if (is_string($request->query('year')) && preg_match('/^\d{4}$/', (string) $request->query('year')) === 1) {
            $year = (int) $request->query('year');
        }
        $month = null;
        if (is_string($request->query('month')) && preg_match('/^\d{1,2}$/', (string) $request->query('month')) === 1) {
            $m = (int) $request->query('month');
            $month = ($m >= 1 && $m <= 12) ? $m : null;
        }
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        $filter = new ReportFilter($shopId, $shopCode ?: null, $year, $month, null, null, $marketplace);
        [$start, $end] = $filter->range();
        $accountIds = $filter->marketplaceAccountIds();

        $totals = DB::table('transaction_financials as f')
            ->join('sales_orders as o', 'o.id', '=', 'f.sales_order_id')
            ->where('o.order_created_at', '>=', $start)
            ->where('o.order_created_at', '<', $end)
            ->when($shopId !== null, fn ($q) => $q->where('o.shop_id', $shopId))
            ->when($accountIds !== null, fn ($q) => $q->whereIn('o.marketplace_account_id', $accountIds))
            ->selectRaw('
                COUNT(*) as orders,
                COALESCE(SUM(f.sales_amount), 0) as sales_amount,
                COALESCE(SUM(f.cancelled_amount), 0) as cancelled_amount,
                COALESCE(SUM(f.refund_amount), 0) as refund_amount,
                COALESCE(SUM(f.compensation_amount), 0) as compensation_amount,
                COALESCE(SUM(f.net_amount), 0) as net_amount,
                COALESCE(SUM(f.tax_base), 0) as tax_base,
                COALESCE(SUM(COALESCE(f.tax_payable, 0)), 0) as tax_payable,
                SUM(CASE WHEN f.tax_payable IS NOT NULL THEN 1 ELSE 0 END) as taxed_orders
            ')->first();

        $settlements = DB::table('settlement_entries')
            ->where('settlement_date', '>=', substr($start, 0, 10))
            ->where('settlement_date', '<', substr($end, 0, 10))
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->when($accountIds !== null, fn ($q) => $q->whereIn('marketplace_account_id', $accountIds))
            ->count();
        $fees = DB::table('transaction_financials as f')
            ->join('sales_orders as o', 'o.id', '=', 'f.sales_order_id')
            ->where('o.order_created_at', '>=', $start)
            ->where('o.order_created_at', '<', $end)
            ->when($shopId !== null, fn ($q) => $q->where('o.shop_id', $shopId))
            ->when($accountIds !== null, fn ($q) => $q->whereIn('o.marketplace_account_id', $accountIds))
            ->selectRaw('COALESCE(SUM(f.marketplace_fee), 0) as mp_fee, COALESCE(SUM(f.admin_fee), 0) as admin_fee, SUM(CASE WHEN f.marketplace_fee IS NOT NULL THEN 1 ELSE 0 END) as filled')
            ->first();

        $configs = DB::table('tax_configurations')->orderByDesc('is_active')->orderByDesc('id')->limit(20)->get();

        return view('reports.tax', [
            'shops' => $shops,
            'shopCode' => $shopCode,
            'marketplace' => $marketplace,
            'marketplaces' => $this->recap->marketplaceOptions(),
            'year' => $filter->year,
            'month' => $filter->month,
            'years' => $this->recap->availableYears($shopId, $marketplace),
            'filter' => $filter,
            'totals' => $totals,
            'settlementCount' => $settlements,
            'fees' => $fees,
            'configs' => $configs,
        ]);
    }
}
