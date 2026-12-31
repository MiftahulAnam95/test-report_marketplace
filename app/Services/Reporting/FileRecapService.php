<?php

namespace App\Services\Reporting;

use App\Models\ImportFile;
use App\Models\MarketplaceAccount;
use App\Models\SalesReturn;
use App\Models\Shop;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Data halaman Rekap Per File (Periodik Bulanan): ringkasan per bulan dalam
 * satu tahun + daftar file yang diupload pada bulan terpilih.
 */
class FileRecapService
{
    /**
     * Cache per-request: satu halaman bisa meminta ringkasan/daftar tahun yang
     * sama berkali-kali (mis. memilih tahun terbaru lalu mengisi overview).
     * Instance service dibuat baru per request oleh container, jadi cache ini
     * tidak pernah menyeberangi request.
     *
     * @var array<string, array<string, mixed>>
     */
    private array $overviewCache = [];

    /** @var array<string, array<int, int>> */
    private array $yearsCache = [];

    /** @var array<string, int|null> */
    private array $latestMonthCache = [];

    public function __construct(private readonly SalesReportService $sales) {}

    /**
     * Ringkasan 12 bulan untuk satu tahun.
     *
     * @return array{months: array<int, array<string, mixed>>, totals: array<string, mixed>, years: array<int, int>}
     */
    public function yearOverview(int $year, ?int $shopId = null, ?string $marketplace = null): array
    {
        $cacheKey = json_encode([$year, $shopId, $marketplace]);
        if (isset($this->overviewCache[$cacheKey])) {
            return $this->overviewCache[$cacheKey];
        }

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

        [$completedRefundSql, $completedRefundBindings] = SalesReturn::completedRefundCondition('status');
        $returnRows = DB::table('sales_returns')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->when($marketplace !== null, fn ($q) => $q->whereIn('marketplace_account_id',
                MarketplaceAccount::query()->where('marketplace', $marketplace)->pluck('id')->all()))
            ->selectRaw("{$monthExpr} as m, COUNT(*) as returns, COALESCE(SUM(CASE WHEN {$completedRefundSql} THEN refund_total ELSE 0 END),0) as refund", $completedRefundBindings)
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

        $result = [
            'months' => $months,
            'totals' => $totals,
            'years' => $this->availableYears($shopId, $marketplace),
        ];

        return $this->overviewCache[$cacheKey] = $result;
    }

    /** @return array<int, int> */
    public function availableYears(?int $shopId = null, ?string $marketplace = null): array
    {
        $cacheKey = json_encode([$shopId, $marketplace]);
        if (isset($this->yearsCache[$cacheKey])) {
            return $this->yearsCache[$cacheKey];
        }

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

        return $this->yearsCache[$cacheKey] = $years;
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
     * Dihitung murni di SQL: nomor pesanan diambil dari kolom
     * import_staging_rows.order_no (diisi saat staging ditulis dan di-backfill
     * oleh migrasi), dideduplikasi per file, lalu di-join ke pesanan & itemnya.
     * Tidak ada normalized_json yang ditarik ke PHP, berapa pun barisnya.
     *
     * @param  iterable<ImportFile>  $files
     * @return array<int, array{orders: int, items: int, amount: float}>
     */
    public function fileStats(iterable $files): array
    {
        $stats = [];
        $fileIds = [];
        foreach ($files as $file) {
            $stats[$file->id] = ['orders' => 0, 'items' => 0, 'amount' => 0.0];
            $fileIds[] = $file->id;
        }
        if ($fileIds === []) {
            return $stats;
        }

        // Satu query untuk semua file: pasangan (file, order_no) unik dari
        // staging applied → pesanan yang cocok (toko + akun + nomor) → itemnya.
        $distinctTouched = DB::table('import_staging_rows')
            ->select(['import_file_id', 'order_no'])
            ->whereIn('import_file_id', $fileIds)
            ->where('status', 'applied')
            ->whereNotNull('order_no')
            ->where('order_no', '!=', '')
            ->distinct();

        $rows = DB::table($distinctTouched, 'touched')
            ->join('import_files as f', 'f.id', '=', 'touched.import_file_id')
            ->join('sales_orders as o', function ($join): void {
                $join->on('o.shop_id', '=', 'f.shop_id')
                    ->on('o.marketplace_account_id', '=', 'f.marketplace_account_id')
                    ->on('o.marketplace_order_no', '=', 'touched.order_no');
            })
            ->leftJoin('sales_order_items as i', 'i.sales_order_id', '=', 'o.id')
            ->groupBy('touched.import_file_id')
            ->selectRaw('touched.import_file_id as file_id, COUNT(DISTINCT o.id) as orders, COUNT(i.id) as items, COALESCE(SUM(i.subtotal), 0) as amount')
            ->get();

        foreach ($rows as $row) {
            $stats[(int) $row->file_id] = [
                'orders' => (int) $row->orders,
                'items' => (int) $row->items,
                'amount' => (float) $row->amount,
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
        $cacheKey = json_encode([$year, $shopId, $marketplace]);
        if (array_key_exists($cacheKey, $this->latestMonthCache)) {
            return $this->latestMonthCache[$cacheKey];
        }

        $accountIds = null;
        if ($marketplace !== null) {
            $accountIds = MarketplaceAccount::query()->where('marketplace', $marketplace)->pluck('id')->map(fn ($i) => (int) $i)->all();
        }

        // Dua agregasi MAX ringan (bukan overview 12 bulan penuh): bulan
        // pesanan terakhir dalam tahun itu dan bulan periode file terakhir.
        $orderMonth = DB::table('sales_orders')
            ->where('order_created_at', '>=', $year.'-01-01 00:00:00')
            ->where('order_created_at', '<', ($year + 1).'-01-01 00:00:00')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->when($accountIds !== null, fn ($q) => $q->whereIn('marketplace_account_id', $accountIds))
            ->selectRaw('MAX('.ReportFilter::monthSql('order_created_at').') as m')
            ->value('m');

        $fileMonth = ImportFile::query()
            ->join('import_periods as p', 'p.id', '=', 'import_files.import_period_id')
            ->where('p.year', $year)
            ->when($shopId !== null, fn ($q) => $q->where('import_files.shop_id', $shopId))
            ->when($accountIds !== null, fn ($q) => $q->whereIn('import_files.marketplace_account_id', $accountIds))
            ->max('p.month');

        $candidates = array_filter([(int) ($orderMonth ?? 0), (int) ($fileMonth ?? 0)]);
        $latest = $candidates !== [] ? max($candidates) : null;

        return $this->latestMonthCache[$cacheKey] = $latest;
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
