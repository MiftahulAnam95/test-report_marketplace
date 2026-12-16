<?php

namespace App\Services\Reporting;

use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Data halaman Rekap per File (Periodik Bulanan): ringkasan per bulan dalam
 * satu tahun + daftar file yang diupload pada bulan terpilih.
 */
class FileRecapService
{
    public function __construct(private readonly SalesReportService $sales) {}

    /**
     * Ringkasan 12 bulan untuk satu tahun.
     *
     * @return array{months: array<int, array<string, mixed>>, totals: array<string, mixed>, years: array<int, int>}
     */
    public function yearOverview(int $year, ?int $shopId = null): array
    {
        $monthExpr = ReportFilter::monthSql('order_created_at');
        $orderRows = DB::table('sales_orders')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->selectRaw("{$monthExpr} as m, COUNT(*) as orders,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN status = 'failed_delivery' THEN 1 ELSE 0 END) as failed_delivery,
                COALESCE(SUM(subtotal), 0) as subtotal")
            ->groupByRaw($monthExpr)
            ->get()
            ->keyBy('m');

        $fileRows = DB::table('import_files as f')
            ->join('import_periods as p', 'p.id', '=', 'f.import_period_id')
            ->where('p.year', $year)
            ->when($shopId !== null, fn ($q) => $q->where('f.shop_id', $shopId))
            ->selectRaw("p.month as m, COUNT(*) as files, MAX(f.created_at) as last_upload,
                SUM(CASE WHEN f.status IN ('completed') THEN 1 ELSE 0 END) as done,
                SUM(CASE WHEN f.status IN ('queued','processing') THEN 1 ELSE 0 END) as running,
                SUM(CASE WHEN f.status IN ('failed','partial') THEN 1 ELSE 0 END) as problem")
            ->groupBy('p.month')
            ->get()
            ->keyBy('m');

        $returnRows = DB::table('sales_returns')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->selectRaw("{$monthExpr} as m, COUNT(*) as returns, COALESCE(SUM(refund_total),0) as refund")
            ->groupByRaw($monthExpr)
            ->get()
            ->keyBy('m');

        $months = [];
        $totals = ['orders' => 0, 'completed' => 0, 'cancelled' => 0, 'failed_delivery' => 0, 'returns' => 0, 'refund' => 0.0, 'files' => 0, 'subtotal' => 0.0];

        for ($m = 1; $m <= 12; $m++) {
            $o = $orderRows[$m] ?? null;
            $f = $fileRows[$m] ?? null;
            $r = $returnRows[$m] ?? null;
            $orders = (int) ($o->orders ?? 0);
            $completed = (int) ($o->completed ?? 0);
            $cancelled = (int) ($o->cancelled ?? 0);
            $failed = (int) ($o->failed_delivery ?? 0);
            $files = (int) ($f->files ?? 0);

            $months[$m] = [
                'month' => $m,
                'label' => period_label_short($year, $m),
                'label_long' => period_label_id($year, $m),
                'orders' => $orders,
                'completed' => $completed,
                'cancelled' => $cancelled,
                'failed_delivery' => $failed,
                'returns' => (int) ($r->returns ?? 0),
                'refund' => (float) ($r->refund ?? 0),
                'subtotal' => (float) ($o->subtotal ?? 0),
                'files' => $files,
                'has_data' => $orders > 0 || $files > 0,
                'has_orders' => $orders > 0,
                'running_files' => (int) ($f->running ?? 0),
                'problem_files' => (int) ($f->problem ?? 0),
                'last_upload' => $f->last_upload ?? null,
                'success_pct' => $orders > 0 ? round($completed / $orders * 100, 1) : 0.0,
            ];
            $totals['orders'] += $orders;
            $totals['completed'] += $completed;
            $totals['cancelled'] += $cancelled;
            $totals['failed_delivery'] += $failed;
            $totals['returns'] += $months[$m]['returns'];
            $totals['refund'] += $months[$m]['refund'];
            $totals['files'] += $files;
            $totals['subtotal'] += $months[$m]['subtotal'];
        }

        $totals['success_pct'] = $totals['orders'] > 0 ? round($totals['completed'] / $totals['orders'] * 100, 1) : 0.0;
        $totals['cancelled_pct'] = $totals['orders'] > 0 ? round($totals['cancelled'] / $totals['orders'] * 100, 1) : 0.0;
        $totals['failed_pct'] = $totals['orders'] > 0 ? round($totals['failed_delivery'] / $totals['orders'] * 100, 1) : 0.0;

        return [
            'months' => $months,
            'totals' => $totals,
            'years' => $this->availableYears($shopId),
        ];
    }

    /** @return array<int, int> */
    public function availableYears(?int $shopId = null): array
    {
        $years = [];
        try {
            $fromOrders = DB::table('sales_orders')
                ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
                ->selectRaw(ReportFilter::yearSql('order_created_at').' as y')
                ->distinct()->pluck('y')->all();
            $fromFiles = ImportPeriod::query()->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))->distinct()->pluck('year')->all();
            $years = array_values(array_unique(array_map('intval', array_merge($fromOrders, $fromFiles))));
        } catch (\Throwable) {
        }
        $current = (int) now()->format('Y');
        $years[] = $current;
        if (! empty($years)) {
            $years[] = max($years);
        }
        $years = array_values(array_unique(array_filter($years, fn ($y) => $y >= 2000 && $y <= 2100)));
        sort($years);

        return $years;
    }

    /** Daftar file (semua jenis) pada periode satu bulan. */
    public function monthFiles(int $year, int $month, ?int $shopId = null)
    {
        return ImportFile::query()
            ->with(['shop:id,code,name', 'period', 'account:id,label'])
            ->whereHas('period', fn ($q) => $q->where('year', $year)->where('month', $month))
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /** Apakah bulan ini adalah bulan berjalan? */
    public function isCurrentMonth(int $year, int $month): bool
    {
        return $year === (int) now()->format('Y') && $month === (int) now()->format('n');
    }

    public function periodRange(int $year, int $month): array
    {
        $start = CarbonImmutable::create($year, $month, 1, 0, 0, 0);
        $end = $start->addMonthNoOverflow()->subDay();

        return [$start->format('Y-m-d'), $end->format('Y-m-d')];
    }

    /** Bulan terakhir yang punya data (file atau transaksi) pada tahun tersebut; null bila tidak ada. */
    public function latestMonthWithData(int $year, ?int $shopId = null): ?int
    {
        $overview = $this->yearOverview($year, $shopId);
        $latest = null;
        foreach ($overview['months'] as $m => $data) {
            if ($data['has_data']) {
                $latest = $m;
            }
        }

        return $latest;
    }

    /** @return array<int, array{id:int, code:string, name:string}> */
    public function shopOptions(): array
    {
        return Shop::query()->orderBy('name')->get(['id', 'code', 'name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'code' => (string) $s->code, 'name' => (string) $s->name])
            ->all();
    }
}
