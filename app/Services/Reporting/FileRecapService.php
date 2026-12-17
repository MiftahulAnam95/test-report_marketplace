<?php

namespace App\Services\Reporting;

use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\ImportStagingRow;
use App\Models\MarketplaceAccount;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Data halaman Rekap Per File (Periodik Bulanan): ringkasan per bulan dalam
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
    public function yearOverview(int $year, ?int $shopId = null, ?string $marketplace = null): array
    {
        $monthExpr = ReportFilter::monthSql('order_created_at');
        $orderRows = DB::table('sales_orders')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->when($marketplace !== null, fn ($q) => $q->whereIn('marketplace_account_id',
                MarketplaceAccount::query()->where('marketplace', $marketplace)->pluck('id')->all()))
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
            ->when($marketplace !== null, fn ($q) => $q->whereIn('f.marketplace_account_id',
                MarketplaceAccount::query()->where('marketplace', $marketplace)->pluck('id')->all()))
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
            ->when($marketplace !== null, fn ($q) => $q->whereIn('marketplace_account_id',
                MarketplaceAccount::query()->where('marketplace', $marketplace)->pluck('id')->all()))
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
            'years' => $this->availableYears($shopId, $marketplace),
        ];
    }

    /** @return array<int, int> */
    public function availableYears(?int $shopId = null, ?string $marketplace = null): array
    {
        $years = [];
        try {
            $accountIds = null;
            if ($marketplace !== null) {
                $accountIds = MarketplaceAccount::query()->where('marketplace', $marketplace)->pluck('id')->map(fn ($i) => (int) $i)->all();
            }
            $fromOrders = DB::table('sales_orders')
                ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
                ->when($accountIds !== null, fn ($q) => $q->whereIn('marketplace_account_id', $accountIds))
                ->selectRaw(ReportFilter::yearSql('order_created_at').' as y')
                ->distinct()->pluck('y')->all();
            $fileQuery = ImportFile::query()
                ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
                ->when($accountIds !== null, fn ($q) => $q->whereIn('marketplace_account_id', $accountIds));
            $fromFiles = (clone $fileQuery)->join('import_periods', 'import_periods.id', '=', 'import_files.import_period_id')
                ->distinct()->pluck('import_periods.year')->all();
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
    public function monthFiles(int $year, int $month, ?int $shopId = null, ?string $marketplace = null)
    {
        return ImportFile::query()
            ->with(['shop:id,code,name', 'period', 'account:id,label'])
            ->whereHas('period', fn ($q) => $q->where('year', $year)->where('month', $month))
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->when($marketplace !== null, fn ($q) => $q->whereHas('account', fn ($a) => $a->where('marketplace', $marketplace)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Statistik per file untuk tabel Rekap File Periode (desain):
     * pesanan yang disentuh file (dari baris staging yang diterapkan),
     * jumlah item pesanan-pesanan itu, dan total nilainya.
     *
     * @param  iterable<ImportFile>  $files
     * @return array<int, array{orders: int, items: int, amount: float}>
     */
    public function fileStats(iterable $files): array
    {
        $stats = [];
        $byId = [];
        foreach ($files as $file) {
            $stats[$file->id] = ['orders' => 0, 'items' => 0, 'amount' => 0.0];
            $byId[$file->id] = $file;
        }
        if ($byId === []) {
            return $stats;
        }

        // Nomor pesanan per file dari baris staging yang berhasil diterapkan
        // (berlaku untuk semua jenis file: order_all, cancel, return, failed).
        $orderNos = [];
        $staging = ImportStagingRow::query()
            ->whereIn('import_file_id', array_keys($byId))
            ->where('status', 'applied')
            ->get(['import_file_id', 'normalized_json']);
        foreach ($staging as $row) {
            $normalized = is_array($row->normalized_json)
                ? $row->normalized_json
                : json_decode((string) $row->normalized_json, true);
            $no = is_array($normalized) ? ($normalized['order_no'] ?? null) : null;
            if (is_string($no) && $no !== '') {
                $orderNos[$row->import_file_id][$no] = true;
            }
        }
        unset($staging);

        foreach ($orderNos as $fileId => $nos) {
            $file = $byId[$fileId] ?? null;
            if ($file === null) {
                continue;
            }
            $orderIds = SalesOrder::query()
                ->where('shop_id', $file->shop_id)
                ->where('marketplace_account_id', $file->marketplace_account_id)
                ->whereIn('marketplace_order_no', array_keys($nos))
                ->pluck('id');
            if ($orderIds->isEmpty()) {
                continue;
            }
            $items = SalesOrderItem::query()->whereIn('sales_order_id', $orderIds);
            $stats[$fileId] = [
                'orders' => $orderIds->count(),
                'items' => (int) (clone $items)->count(),
                'amount' => (float) (clone $items)->sum('subtotal'),
            ];
        }

        return $stats;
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
    public function latestMonthWithData(int $year, ?int $shopId = null, ?string $marketplace = null): ?int
    {
        $overview = $this->yearOverview($year, $shopId, $marketplace);
        $latest = null;
        foreach ($overview['months'] as $m => $data) {
            if ($data['has_data']) {
                $latest = $m;
            }
        }

        return $latest;
    }

    /**
     * Pilihan marketplace untuk filter bar: gabungan akun marketplace yang
     * terdaftar di database + marketplace aktif di config.
     *
     * @return array<int, array{code:string, label:string}>
     */
    public function marketplaceOptions(): array
    {
        $out = [];
        $default = (string) config('marketplace.marketplace.key', 'shopee');
        $out[$default] = (string) config('marketplace.marketplace.label', ucfirst($default));
        try {
            foreach (MarketplaceAccount::query()->distinct()->pluck('marketplace') as $mp) {
                $code = strtolower(trim((string) $mp));
                if ($code !== '' && ! isset($out[$code])) {
                    $out[$code] = ucfirst($code);
                }
            }
        } catch (\Throwable) {
        }

        return array_map(fn ($code, $label) => ['code' => $code, 'label' => $label], array_keys($out), $out);
    }

    /** @return array<int, array{id:int, code:string, name:string}> */
    public function shopOptions(): array
    {
        // Filter Toko di semua halaman laporan ikut terisi walau seeder belum jalan.
        \App\Support\ShopBootstrap::ensure();

        return Shop::query()->orderBy('name')->get(['id', 'code', 'name'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'code' => (string) $s->code, 'name' => (string) $s->name])
            ->all();
    }
}
