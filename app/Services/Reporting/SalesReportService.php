<?php

namespace App\Services\Reporting;

use App\Models\SalesReturn;
use Illuminate\Support\Facades\DB;

/**
 * Agregasi laporan penjualan dengan query SQL (tidak menarik seluruh baris ke PHP).
 * Basis transaksi = sales_orders (1 baris = 1 pesanan) dengan status internal:
 * completed, cancelled, failed_delivery, processing, unknown.
 */
class SalesReportService
{
    /**
     * Cache per-request untuk tren bulanan per tahun: dashboard meminta tahun
     * yang sama dua kali (tren filter + tren pembanding), dan instance service
     * dibuat baru per request oleh container.
     *
     * @var array<string, array<int, array{month:int, orders:int, completed:int, omzet:float}>>
     */
    private array $trendCache = [];

    /**
     * Ringkasan utama untuk kartu statistik & dashboard.
     *
     * @return array{orders:int, items:float, completed:int, cancelled:int, failed_delivery:int, processing:int, unknown:int, omzet:float, gross:float, returns:int, refund:float, success_pct:float}
     */
    public function summary(ReportFilter $filter): array
    {
        [$start, $end] = $filter->range();
        $base = DB::table('sales_orders')
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId));
        $filter->applyMarketplace($base);

        $row = (clone $base)->selectRaw("
            COUNT(*) as orders,
            COALESCE(SUM(product_count), 0) as items,
            COALESCE(SUM(subtotal), 0) as gross,
            SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
            SUM(CASE WHEN status = 'failed_delivery' THEN 1 ELSE 0 END) as failed_delivery,
            SUM(CASE WHEN status = 'processing' THEN 1 ELSE 0 END) as processing,
            SUM(CASE WHEN status = 'unknown' THEN 1 ELSE 0 END) as unknown,
            COALESCE(SUM(CASE WHEN status = 'completed' THEN subtotal ELSE 0 END), 0) as omzet
        ")->first();

        $returnsQuery = DB::table('sales_returns')
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId));
        $filter->applyMarketplace($returnsQuery);
        [$completedRefundSql, $completedRefundBindings] = SalesReturn::completedRefundCondition('status');
        $ret = (clone $returnsQuery)->selectRaw("COUNT(*) as returns, COALESCE(SUM(CASE WHEN {$completedRefundSql} THEN refund_total ELSE 0 END), 0) as refund", $completedRefundBindings)->first();

        $orders = (int) ($row->orders ?? 0);
        $completed = (int) ($row->completed ?? 0);

        return [
            'orders' => $orders,
            'items' => (float) ($row->items ?? 0),
            'completed' => $completed,
            'cancelled' => (int) ($row->cancelled ?? 0),
            'failed_delivery' => (int) ($row->failed_delivery ?? 0),
            'processing' => (int) ($row->processing ?? 0),
            'unknown' => (int) ($row->unknown ?? 0),
            'omzet' => (float) ($row->omzet ?? 0),
            'gross' => (float) ($row->gross ?? 0),
            'returns' => (int) ($ret->returns ?? 0),
            'refund' => (float) ($ret->refund ?? 0),
            'success_pct' => $orders > 0 ? round($completed / $orders * 100, 1) : 0.0,
        ];
    }

    /**
     * Tren penjualan & jumlah transaksi per bulan dalam satu tahun.
     *
     * @return array<int, array{month:int, orders:int, completed:int, omzet:float}>
     */
    public function monthlyTrend(ReportFilter $filter): array
    {
        return $this->monthlyTrendForYear($filter, $filter->yearFor());
    }

    /**
     * Tren bulanan untuk tahun tertentu (dipakai juga untuk tahun pembanding).
     *
     * @return array<int, array{month:int, orders:int, completed:int, omzet:float}>
     */
    public function monthlyTrendForYear(ReportFilter $filter, int $year): array
    {
        $cacheKey = json_encode([$year, $filter->shopId, $filter->marketplace]);
        if (isset($this->trendCache[$cacheKey])) {
            return $this->trendCache[$cacheKey];
        }

        $monthExpr = ReportFilter::monthSql('order_created_at');
        $rows = DB::table('sales_orders')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->selectRaw("{$monthExpr} as m, COUNT(*) as orders, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, COALESCE(SUM(CASE WHEN status = 'completed' THEN subtotal ELSE 0 END), 0) as omzet")
            ->groupByRaw($monthExpr)
            ->orderBy('m')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->m] = [
                'month' => (int) $r->m,
                'orders' => (int) $r->orders,
                'completed' => (int) $r->completed,
                'omzet' => (float) $r->omzet,
            ];
        }
        $full = [];
        for ($m = 1; $m <= 12; $m++) {
            $full[$m] = $out[$m] ?? ['month' => $m, 'orders' => 0, 'completed' => 0, 'omzet' => 0.0];
        }

        return $this->trendCache[$cacheKey] = $full;
    }

    /**
     * Data perbandingan periode: tren 12 bulan tahun filter vs tahun sebelumnya.
     *
     * @return array{year:int, previous_year:int, current:array<int, array<string, mixed>>, previous:array<int, array<string, mixed>>}
     */
    public function comparisonTrend(ReportFilter $filter): array
    {
        $year = $filter->yearFor();

        return [
            'year' => $year,
            'previous_year' => $year - 1,
            'current' => array_values($this->monthlyTrendForYear($filter, $year)),
            'previous' => array_values($this->monthlyTrendForYear($filter, $year - 1)),
        ];
    }

    /**
     * Filter periode pembanding: rentang tanggal sebelumnya (bila filter
     * from/to), bulan sebelumnya (bila filter bulanan), atau tahun sebelumnya.
     */
    public function previousFilter(ReportFilter $filter): ReportFilter
    {
        if ($filter->from !== null) {
            [$start, $end] = $filter->previousRange();
            $from = substr($start, 0, 10);
            $to = \Carbon\CarbonImmutable::parse($end)->subDay()->format('Y-m-d');

            return new ReportFilter($filter->shopId, $filter->shopCode, null, null, $from, $to, $filter->marketplace);
        }
        $year = $filter->yearFor();
        if ($filter->month !== null) {
            $prev = \Carbon\CarbonImmutable::create($year, $filter->month, 1)->subMonthNoOverflow();

            return new ReportFilter($filter->shopId, $filter->shopCode, (int) $prev->format('Y'), (int) $prev->format('n'), null, null, $filter->marketplace);
        }

        return new ReportFilter($filter->shopId, $filter->shopCode, $year - 1, null, null, null, $filter->marketplace);
    }

    /** Ringkasan periode pembanding (bulan lalu / tahun lalu / rentang sebelumnya). */
    public function previousSummary(ReportFilter $filter): array
    {
        return $this->summary($this->previousFilter($filter));
    }

    /** Label periode pembanding untuk teks UI. */
    public function previousLabel(ReportFilter $filter): string
    {
        return $this->previousFilter($filter)->label();
    }

    /** @return array<string, int> status → jumlah pesanan */
    public function statusBreakdown(ReportFilter $filter): array
    {
        [$start, $end] = $filter->range();
        $rows = DB::table('sales_orders')
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status')
            ->all();

        $out = [];
        foreach (array_keys((array) config('marketplace.status_labels', [])) as $status) {
            $out[$status] = (int) ($rows[$status] ?? 0);
        }

        return $out;
    }

    /**
     * Produk terlaris: dihitung dari sales_order_items pesanan completed dalam rentang.
     *
     * @return array<int, array{product_name:string, sku:?string, variation:?string, qty:float, subtotal:float}>
     */
    public function topProducts(ReportFilter $filter, int $limit = 10): array
    {
        [$start, $end] = $filter->range();
        $rows = DB::table('sales_order_items as i')
            ->join('sales_orders as o', 'o.id', '=', 'i.sales_order_id')
            ->where('o.status', 'completed')
            ->where('o.order_created_at', '>=', $start)
            ->where('o.order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('o.shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q, 'o.marketplace_account_id'))
            ->groupBy('i.product_name', 'i.sku', 'i.variation')
            ->selectRaw('i.product_name, i.sku, i.variation, COALESCE(SUM(i.quantity),0) as qty, COALESCE(SUM(i.subtotal),0) as subtotal')
            ->orderByDesc('subtotal')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => [
                'product_name' => (string) $r->product_name,
                'sku' => $r->sku,
                'variation' => $r->variation,
                'qty' => (float) $r->qty,
                'subtotal' => (float) $r->subtotal,
            ])
            ->all();

        return $rows;
    }

    /**
     * Penjualan per toko dalam rentang.
     *
     * @return array<int, array{shop_id:int, shop_name:string, orders:int, completed:int, omzet:float, cancelled:int, failed_delivery:int}>
     */
    public function salesByShop(ReportFilter $filter): array
    {
        [$start, $end] = $filter->range();

        return DB::table('sales_orders as o')
            ->join('shops as s', 's.id', '=', 'o.shop_id')
            ->where('o.order_created_at', '>=', $start)
            ->where('o.order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('o.shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q, 'o.marketplace_account_id'))
            ->groupBy('s.id', 's.name')
            ->selectRaw("s.id as shop_id, s.name as shop_name, COUNT(*) as orders,
                SUM(CASE WHEN o.status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN o.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN o.status = 'failed_delivery' THEN 1 ELSE 0 END) as failed_delivery,
                COALESCE(SUM(CASE WHEN o.status = 'completed' THEN o.subtotal ELSE 0 END), 0) as omzet")
            ->orderByDesc('omzet')
            ->get()
            ->map(fn ($r) => [
                'shop_id' => (int) $r->shop_id,
                'shop_name' => (string) $r->shop_name,
                'orders' => (int) $r->orders,
                'completed' => (int) $r->completed,
                'cancelled' => (int) $r->cancelled,
                'failed_delivery' => (int) $r->failed_delivery,
                'omzet' => (float) $r->omzet,
            ])
            ->all();
    }

    /**
     * Top customer (Username Pembeli) dalam rentang.
     *
     * @return array<int, array{buyer_username:string, orders:int, subtotal:float, completed:int}>
     */
    public function topCustomers(ReportFilter $filter, int $limit = 10): array
    {
        [$start, $end] = $filter->range();

        return DB::table('sales_orders')
            ->whereNotNull('buyer_username')
            ->where('buyer_username', '!=', '')
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->groupBy('buyer_username')
            ->selectRaw("buyer_username, COUNT(*) as orders, COALESCE(SUM(subtotal),0) as subtotal, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed")
            ->orderByDesc('subtotal')
            ->limit($limit)
            ->get()
            ->map(fn ($r) => [
                'buyer_username' => (string) $r->buyer_username,
                'orders' => (int) $r->orders,
                'subtotal' => (float) $r->subtotal,
                'completed' => (int) $r->completed,
            ])
            ->all();
    }

    /**
     * Tren retur/cancel/failed delivery per bulan (berdasarkan tanggal pesanan dibuat).
     *
     * @return array<int, array{month:int, cancelled:int, failed_delivery:int, returns:int, refund:float}>
     */
    public function exceptionTrend(ReportFilter $filter): array
    {
        $year = $filter->yearFor();
        $monthExpr = ReportFilter::monthSql('order_created_at');

        $orderRows = DB::table('sales_orders')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->selectRaw("{$monthExpr} as m,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN status = 'failed_delivery' THEN 1 ELSE 0 END) as failed_delivery")
            ->groupByRaw($monthExpr)
            ->get()
            ->keyBy('m');

        [$completedRefundSql, $completedRefundBindings] = SalesReturn::completedRefundCondition('status');
        $returnRows = DB::table('sales_returns')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->selectRaw("{$monthExpr} as m, COUNT(*) as returns, COALESCE(SUM(CASE WHEN {$completedRefundSql} THEN refund_total ELSE 0 END),0) as refund", $completedRefundBindings)
            ->groupByRaw($monthExpr)
            ->get()
            ->keyBy('m');

        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $out[$m] = [
                'month' => $m,
                'cancelled' => (int) ($orderRows[$m]->cancelled ?? 0),
                'failed_delivery' => (int) ($orderRows[$m]->failed_delivery ?? 0),
                'returns' => (int) ($returnRows[$m]->returns ?? 0),
                'refund' => (float) ($returnRows[$m]->refund ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Rekap per file: ringkasan semua pesanan yang tanggal pesanannya di bulan tertentu.
     *
     * @return array{orders:int, completed:int, cancelled:int, failed_delivery:int, processing:int, unknown:int, returns:int, refund:float, subtotal:float}
     */
    public function monthRecap(int $year, int $month, ?int $shopId = null, ?string $marketplace = null): array
    {
        $filter = new ReportFilter($shopId, null, $year, $month, null, null, $marketplace);
        $summary = $this->summary($filter);

        return [
            'orders' => $summary['orders'],
            'completed' => $summary['completed'],
            'cancelled' => $summary['cancelled'],
            'failed_delivery' => $summary['failed_delivery'],
            'processing' => $summary['processing'],
            'unknown' => $summary['unknown'],
            'returns' => $summary['returns'],
            'refund' => $summary['refund'],
            'subtotal' => $summary['gross'],
        ];
    }

    /** Apakah tabel transaksi masih kosong? */
    public function isEmpty(): bool
    {
        try {
            return ! DB::table('sales_orders')->exists() && ! DB::table('import_files')->exists();
        } catch (\Throwable) {
            return true;
        }
    }
}
