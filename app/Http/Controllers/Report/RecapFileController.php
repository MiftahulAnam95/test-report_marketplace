<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Services\Import\ImportPeriodDeleter;
use App\Services\Reporting\ExcelExporter;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Services\Reporting\SalesReportService;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Halaman Rekap Per File (Periodik Bulanan) + export Excel.
 */
class RecapFileController extends Controller
{
    public function __construct(
        private readonly FileRecapService $recap,
        private readonly SalesReportService $sales,
    ) {}

    public function index(Request $request): View
    {
        $shops = $this->recap->shopOptions();
        $shopCode = $this->cleanShop((string) $request->query('shop', ''), $shops);
        $shopId = null;
        foreach ($shops as $s) {
            if ($s['code'] === $shopCode) {
                $shopId = $s['id'];
                break;
            }
        }
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));

        $databaseError = null;
        $year = $this->cleanYear($request->query('year'));
        $month = $this->cleanMonth($request->query('month'));
        $years = [];
        $overview = ['months' => [], 'totals' => [], 'years' => []];
        $files = collect();
        $monthRecap = null;

        try {
            $years = $this->recap->availableYears($shopId, $marketplace);
            $latestYear = $this->latestYearWithData($years, $shopId, $marketplace);
            if ($year === null) {
                $year = $latestYear ?? (int) now()->format('Y');
            }
            if (! in_array($year, $years, true)) {
                $years[] = $year;
                sort($years);
            }
            if ($month === null) {
                $month = $this->recap->latestMonthWithData($year, $shopId, $marketplace);
                if ($month === null) {
                    $month = ($year === (int) now()->format('Y')) ? (int) now()->format('n') : 12;
                }
            }
            $overview = $this->recap->yearOverview($year, $shopId, $marketplace);
            $files = $this->recap->monthFiles($year, $month, $shopId, $marketplace);
            $monthRecap = $this->sales->monthRecap($year, $month, $shopId, $marketplace);
        } catch (Throwable $e) {
            report($e);
            $databaseError = 'Database belum siap atau tidak bisa dihubungi: '.$e->getMessage();
            $year ??= (int) now()->format('Y');
            $month ??= (int) now()->format('n');
        }

        [$periodStart, $periodEnd] = $this->recap->periodRange($year, $month);
        $prev = CarbonImmutable::create($year, $month, 1)->subMonthNoOverflow();
        $next = CarbonImmutable::create($year, $month, 1)->addMonthNoOverflow();

        return view('reports.recap-file', [
            'shops' => $shops,
            'shopCode' => $shopCode,
            'marketplace' => $marketplace,
            'marketplaces' => $this->recap->marketplaceOptions(),
            'year' => $year,
            'month' => $month,
            'years' => $years,
            'months' => $overview['months'],
            'totals' => $overview['totals'],
            'totalsReady' => $overview['totals'] !== [],
            'files' => $files,
            'fileStats' => $this->recap->fileStats($files),
            'monthRecap' => $monthRecap,
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'monthLabel' => period_label_id($year, $month),
            'rangeLabel' => CarbonImmutable::parse($periodStart)->format('d M Y').' – '.CarbonImmutable::parse($periodEnd)->format('d M Y'),
            'prevMonth' => ['year' => (int) $prev->format('Y'), 'month' => (int) $prev->format('n')],
            'nextMonth' => ['year' => (int) $next->format('Y'), 'month' => (int) $next->format('n')],
            'prevYear' => $year - 1,
            'nextYear' => $year + 1,
            'isCurrentMonth' => $this->recap->isCurrentMonth($year, $month),
            'fileTypes' => config('marketplace.file_types', []),
            'databaseError' => $databaseError,
        ]);
    }

    /**
     * History upload untuk satu file (fragment HTML tabel untuk modal "History"):
     * semua file dengan nama standar + toko yang sama — yaitu file2 yang pernah
     * di-upload untuk periode/jenis tersebut — diurutkan dari yang terbaru.
     * Kolom tabelnya disamakan dengan tabel Rekap File Periode.
     */
    public function history(ImportFile $file): View
    {
        $files = ImportFile::query()
            ->where('shop_id', $file->shop_id)
            ->where('standard_name', $file->standard_name)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return view('reports.partials.file-history-table', [
            'tableFiles' => $files,
            'fileStats' => $this->recap->fileStats($files),
            'currentFileId' => $file->id,
        ]);
    }

    /**
     * Hapus satu periode penuh dari rekap: semua file pada periode
     * (toko + akun + periode yang sama, semua jenis file) beserta data
     * transaksinya, lalu disapu berdasarkan partition bulan pesanan/return.
     * File yang masih diproses pun boleh dihapus.
     */
    public function destroy(Request $request, ImportFile $file, ImportPeriodDeleter $deleter): RedirectResponse
    {
        $year = (int) ($file->period_year ?? $file->period?->year ?? now()->year);
        $month = (int) ($file->period_month ?? $file->period?->month ?? now()->month);
        $counts = $deleter->deleteForFile($file);

        return redirect()->back(fallback: route('recap.file'))
            ->with('status', 'Periode '.period_label_id($year, $month).' dihapus: '.$counts['files'].' file, '.$counts['orders'].' pesanan, '.$counts['returns'].' return beserta data terkaitnya.');
    }

    /** Daftar transaksi (detail) untuk tombol "Details Rekap File": filter periode/toko + cari + kategori + file. */
    public function transactions(Request $request): View
    {
        $shops = $this->recap->shopOptions();
        $shopCode = $this->cleanShop((string) $request->query('shop', ''), $shops);
        $shopId = null;
        $shopName = '';
        foreach ($shops as $s) {
            if ($s['code'] === $shopCode) {
                $shopId = $s['id'];
                $shopName = (string) $s['name'];
                break;
            }
        }
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        $year = $this->cleanYear($request->query('year')) ?? (int) now()->format('Y');
        $month = $this->cleanMonth($request->query('month')) ?? (int) now()->format('n');
        [$periodStart, $periodEnd] = $this->recap->periodRange($year, $month);

        $files = collect();
        $monthRecap = null;
        try {
            $files = $this->recap->monthFiles($year, $month, $shopId, $marketplace);
            $monthRecap = $this->sales->monthRecap($year, $month, $shopId, $marketplace);
        } catch (Throwable $e) {
            report($e);
        }

        $search = trim((string) $request->query('q', ''));
        $shipping = trim((string) $request->query('shipping', ''));
        $payment = trim((string) $request->query('payment', ''));
        $allowedStatus = array_keys((array) config('marketplace.status_labels', []));
        $status = in_array((string) $request->query('status'), $allowedStatus, true) ? (string) $request->query('status') : '';
        $fileId = (int) $request->query('file', 0);
        $selectedFile = $fileId > 0 ? $files->firstWhere('id', $fileId) : null;
        $fileId = $selectedFile !== null ? (int) $selectedFile->id : 0;

        $endExclusive = CarbonImmutable::parse($periodEnd)->addDay()->format('Y-m-d').' 00:00:00';
        // Filter marketplace memakai daftar id akun (ter-cache di ReportFilter)
        // alih-alih whereHas berkorelasi per baris.
        $reportFilter = new ReportFilter($shopId, $shopCode, $year, $month, null, null, $marketplace);

        // Daftar transaksi diambil lewat query builder (stdClass, tanpa
        // hidrasi model Eloquent) dan hanya kolom yang ditampilkan view.
        // Item tidak di-eager-load seluruhnya — view hanya memakai item
        // pertama + jumlah item per pesanan (agregat di bawah).
        $query = DB::table('sales_orders')
            ->select([
                'id', 'marketplace_order_no', 'tracking_no', 'shipping_option',
                'order_created_at', 'payment_method', 'product_count', 'subtotal',
                'buyer_username', 'city', 'province', 'order_completed_at',
            ])
            ->where('order_created_at', '>=', $periodStart.' 00:00:00')
            ->where('order_created_at', '<', $endExclusive)
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->tap(fn ($q) => $reportFilter->applyMarketplace($q))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($shipping !== '', fn ($q) => $q->where('shipping_option', $shipping))
            ->when($payment !== '', fn ($q) => $q->where('payment_method', $payment))
            ->when($fileId > 0, fn ($q) => $q->whereExists(function ($sub) use ($fileId): void {
                $sub->select(DB::raw(1))
                    ->from('sales_order_items')
                    ->whereColumn('sales_order_items.sales_order_id', 'sales_orders.id')
                    ->where('sales_order_items.last_import_file_id', $fileId);
            }));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($q) use ($like): void {
                $q->where('marketplace_order_no', 'like', $like)
                    ->orWhere('buyer_username', 'like', $like)
                    ->orWhere('tracking_no', 'like', $like)
                    ->orWhereExists(function ($sub) use ($like): void {
                        $sub->select(DB::raw(1))
                            ->from('sales_order_items')
                            ->whereColumn('sales_order_items.sales_order_id', 'sales_orders.id')
                            ->where(function ($s) use ($like): void {
                                $s->where('sales_order_items.product_name', 'like', $like)
                                    ->orWhere('sales_order_items.sku', 'like', $like);
                            });
                    });
            });
        }

        $orders = $query->orderByDesc('order_created_at')->orderByDesc('id')->limit(5000)->get();

        // View hanya menampilkan item pertama tiap pesanan beserta jumlah
        // itemnya ("+n item lain"), jadi tidak perlu me-load seluruh item
        // sebagai model. Ambil agregat jumlah + item pertama (MIN id) per
        // pesanan lewat query builder ringan, per chunk 1.000 pesanan.
        if ($orders->isNotEmpty()) {
            $countsByOrder = [];
            $firstByOrder = [];
            foreach (array_chunk($orders->pluck('id')->all(), 1000) as $chunkIds) {
                $counts = DB::table('sales_order_items')
                    ->whereIn('sales_order_id', $chunkIds)
                    ->selectRaw('sales_order_id, COUNT(*) as c')
                    ->groupBy('sales_order_id')
                    ->pluck('c', 'sales_order_id');
                foreach ($counts as $orderId => $count) {
                    $countsByOrder[(int) $orderId] = (int) $count;
                }

                $firstIds = DB::table('sales_order_items')
                    ->whereIn('sales_order_id', $chunkIds)
                    ->selectRaw('MIN(id) as fid, sales_order_id')
                    ->groupBy('sales_order_id')
                    ->pluck('fid');
                if ($firstIds->isNotEmpty()) {
                    $firstItems = DB::table('sales_order_items')
                        ->whereIn('id', $firstIds->all())
                        ->get(['sales_order_id', 'product_name', 'sku', 'variation', 'price_after_discount']);
                    foreach ($firstItems as $firstItem) {
                        $firstByOrder[(int) $firstItem->sales_order_id] = $firstItem;
                    }
                }
            }

            foreach ($orders as $order) {
                $order->items_count = $countsByOrder[$order->id] ?? 0;
                $first = $firstByOrder[$order->id] ?? null;
                $order->items = collect($first !== null ? [$first] : []);
                $order->order_created_at = $this->formatDetailDate($order->order_created_at);
                $order->order_completed_at = $this->formatDetailDate($order->order_completed_at);
            }
        }

        // Opsi filter metode (scope periode+toko+marketplace saja, tanpa status/q/file
        // agar pilihan tetap stabil saat filter lain berubah).
        $optionQuery = fn () => DB::table('sales_orders')
            ->where('order_created_at', '>=', $periodStart.' 00:00:00')
            ->where('order_created_at', '<', $endExclusive)
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->tap(fn ($q) => $reportFilter->applyMarketplace($q));
        $shippings = (clone $optionQuery())
            ->whereNotNull('shipping_option')->where('shipping_option', '!=', '')
            ->distinct()->orderBy('shipping_option')->pluck('shipping_option')
            ->map(fn ($v): string => (string) $v)->all();
        $payments = (clone $optionQuery())
            ->whereNotNull('payment_method')->where('payment_method', '!=', '')
            ->distinct()->orderBy('payment_method')->pluck('payment_method')
            ->map(fn ($v): string => (string) $v)->all();

        return view('reports.recap-file-transactions', [
            'orders' => $orders,
            'files' => $files,
            'monthRecap' => $monthRecap ?? ['orders' => 0, 'completed' => 0, 'cancelled' => 0, 'failed_delivery' => 0, 'processing' => 0, 'unknown' => 0, 'returns' => 0, 'refund' => 0, 'subtotal' => 0],
            'rangeLabel' => CarbonImmutable::parse($periodStart)->format('d M Y').' – '.CarbonImmutable::parse($periodEnd)->format('d M Y'),
            'selectedFile' => $selectedFile,
            'q' => $search,
            'status' => $status,
            'shipping' => $shipping,
            'payment' => $payment,
            'shippings' => $shippings,
            'payments' => $payments,
            'statuses' => (array) config('marketplace.status_labels', []),
            'shopCode' => $shopCode,
            'shopName' => $shopName,
            'marketplace' => $marketplace,
            'year' => $year,
            'month' => $month,
            'monthLabel' => period_label_id($year, $month),
            'backParams' => array_filter(['shop' => $shopCode, 'marketplace' => $marketplace, 'year' => $year, 'month' => $month]),
        ]);
    }

    /** Unduh rekap periode terpilih sebagai .xlsx (ringkasan + daftar file + rincian transaksi). */
    public function export(Request $request, ExcelExporter $exporter): Response
    {
        $shops = $this->recap->shopOptions();
        $shopCode = $this->cleanShop((string) $request->query('shop', ''), $shops);
        $marketplace = ReportFilter::cleanMarketplace($request->query('marketplace'));
        $shopId = null;
        $shopName = 'Semua Toko';
        foreach ($shops as $s) {
            if ($s['code'] === $shopCode) {
                $shopId = $s['id'];
                $shopName = $s['name'];
            }
        }
        $year = $this->cleanYear($request->query('year'));
        $month = $this->cleanMonth($request->query('month'));
        if ($year === null || $month === null) {
            abort(400, 'Parameter year dan month wajib valid.');
        }
        if ($year < 2000 || $year > 2100) {
            abort(400, 'Tahun di luar rentang yang didukung.');
        }

        [$periodStart, $periodEnd] = $this->recap->periodRange($year, $month);
        $monthLabel = period_label_id($year, $month);
        $recap = $this->sales->monthRecap($year, $month, $shopId, $marketplace);
        $files = $this->recap->monthFiles($year, $month, $shopId, $marketplace);
        $marketplaceName = $marketplace !== null ? ucfirst($marketplace) : 'Semua Marketplace';

        $summarySheet = [
            'title' => 'Rekap '.period_label_short($year, $month),
            'heading' => ['Rekap Per File — '.$monthLabel, 'Toko: '.$shopName.' | Marketplace: '.$marketplaceName.' | Periode: '.$periodStart.' s.d. '.$periodEnd],
            'headers' => ['Komponen', 'Nilai'],
            'rows' => [
                ['Total Transaksi (pesanan)', $recap['orders']],
                ['Completed', $recap['completed']],
                ['Cancelled', $recap['cancelled']],
                ['Failed Delivery', $recap['failed_delivery']],
                ['Processing', $recap['processing']],
                ['Unknown', $recap['unknown']],
                ['Return', $recap['returns']],
                ['Total Refund (Rp)', $recap['refund']],
                ['Total Subtotal Pesanan (Rp)', $recap['subtotal']],
                ['Total File Diupload', $files->count()],
            ],
            'widths' => [38, 24],
        ];

        $fileSheet = [
            'title' => 'Daftar File',
            'heading' => ['Daftar File Periode '.$monthLabel],
            'headers' => ['Waktu Upload', 'Toko', 'Jenis File', 'Nama File Standar', 'Nama Asli', 'Status', 'Total Baris', 'Berhasil', 'Gagal', 'Baru', 'Diperbarui', 'Pengunggah'],
            'rows' => $files->map(fn (ImportFile $f) => [
                optional($f->created_at)->format('Y-m-d H:i'),
                $f->shop?->name,
                $f->fileTypeLabel(),
                $f->standard_name,
                $f->original_name,
                $f->statusLabel(),
                (int) $f->total_rows,
                (int) $f->success_rows,
                (int) $f->failed_rows,
                (int) $f->new_rows,
                (int) $f->updated_rows,
                $f->uploaded_by_name ?? '-',
            ])->all(),
            'widths' => [18, 14, 16, 34, 34, 24, 12, 10, 8, 8, 12, 18],
        ];

        // Rincian transaksi bulan ini (dibatasi aman; periode bulanan normalnya < 10.000 baris).
        $orders = \App\Models\SalesOrder::query()
            ->with(['items', 'shop:id,name'])
            ->where('order_created_at', '>=', $periodStart.' 00:00:00')
            ->where('order_created_at', '<', CarbonImmutable::parse($periodEnd)->addDay()->format('Y-m-d').' 00:00:00')
            ->when($shopId !== null, fn ($q) => $q->where('shop_id', $shopId))
            ->when($marketplace !== null, fn ($q) => $q->whereHas('account', fn ($a) => $a->where('marketplace', $marketplace)))
            ->orderBy('order_created_at')
            ->limit(20000)
            ->get();

        $orderRows = [];
        foreach ($orders as $o) {
            $first = true;
            foreach ($o->items as $item) {
                $orderRows[] = [
                    $first ? $o->marketplace_order_no : '',
                    $first ? $o->shop?->name : '',
                    $first ? optional($o->order_created_at)->format('Y-m-d H:i') : '',
                    $first ? $o->buyer_username : '',
                    $first ? $o->statusLabel() : '',
                    $item->product_name,
                    $item->sku,
                    $item->variation,
                    (float) $item->quantity,
                    (float) $item->price_after_discount,
                    (float) $item->subtotal,
                    $first ? (float) $o->subtotal : '',
                ];
                $first = false;
            }
            if ($o->items->isEmpty()) {
                $orderRows[] = [$o->marketplace_order_no, $o->shop?->name, optional($o->order_created_at)->format('Y-m-d H:i'), $o->buyer_username, $o->statusLabel(), '', '', '', 0, 0, 0, (float) $o->subtotal];
            }
        }
        $orderSheet = [
            'title' => 'Transaksi',
            'heading' => ['Rincian Transaksi '.$monthLabel.' ('.count($orders).' pesanan)'],
            'headers' => ['No. Pesanan', 'Toko', 'Waktu Pesanan Dibuat', 'Pembeli', 'Status', 'Nama Produk', 'SKU', 'Variasi', 'Jumlah', 'Harga Setelah Diskon', 'Subtotal Item', 'Subtotal Pesanan'],
            'rows' => $orderRows,
            'widths' => [20, 14, 18, 18, 16, 36, 18, 18, 8, 16, 14, 16],
        ];

        ActivityLogger::log('export_report', 'Unduh rekap file '.$monthLabel.' ('.$shopName.' / '.$marketplaceName.'): '.$recap['orders'].' transaksi, '.$files->count().' file', ImportFile::class, null, ['year' => $year, 'month' => $month, 'shop' => $shopCode, 'marketplace' => $marketplace]);

        $filename = 'rekap_file_'.($shopCode ?: 'semua').'_'.($marketplace ?: 'semua').'_'.sprintf('%04d%02d', $year, $month).'_'.date('Ymd_His').'.xlsx';

        return $exporter->download([$summarySheet, $fileSheet, $orderSheet], $filename);
    }

    /**
     * Format tanggal dari DB ('Y-m-d H:i:s') menjadi 'd M Y H:i'
     * (persis seperti format Carbon sebelumnya, termasuk singkatan bulan
     * sesuai locale aplikasi) memakai operasi string — menghindari
     * pembuatan objek tanggal per baris untuk ribuan pesanan.
     */
    private function formatDetailDate(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        // Nama bulan diambil dari Carbon sekali per proses agar singkatan
        // mengikuti locale aplikasi persis seperti ->format('d M Y H:i').
        static $months = null;
        if ($months === null) {
            $months = [];
            for ($m = 1; $m <= 12; $m++) {
                $months[$m] = CarbonImmutable::create(2000, $m, 1)->format('M');
            }
        }
        $month = (int) substr($value, 5, 2);
        if ($month < 1 || $month > 12) {
            return null;
        }

        return substr($value, 8, 2).' '.$months[$month].' '.substr($value, 0, 4).' '.substr($value, 11, 5);
    }

    private function latestYearWithData(array $years, ?int $shopId, ?string $marketplace = null): ?int
    {
        $sorted = $years;
        rsort($sorted);
        foreach ($sorted as $y) {
            if ($this->recap->latestMonthWithData((int) $y, $shopId, $marketplace) !== null) {
                return (int) $y;
            }
        }

        return null;
    }

    private function cleanShop(string $value, array $shops): ?string
    {
        $value = strtolower(trim($value));
        foreach ($shops as $s) {
            if ($s['code'] === $value) {
                return $value;
            }
        }

        return null;
    }

    private function cleanYear(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\d{4}$/', $value) === 1) {
            $y = (int) $value;

            return ($y >= 2000 && $y <= 2100) ? $y : null;
        }

        return null;
    }

    private function cleanMonth(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\d{1,2}$/', $value) === 1) {
            $m = (int) $value;

            return ($m >= 1 && $m <= 12) ? $m : null;
        }

        return null;
    }
}
