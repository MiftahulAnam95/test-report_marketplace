<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Services\Reporting\ExcelExporter;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\ReportFilter;
use App\Services\Reporting\SalesReportService;
use App\Support\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard Transaksi (analitik) + daftar transaksi.
 */
class TransactionReportController extends Controller
{
    public function __construct(
        private readonly SalesReportService $sales,
        private readonly FileRecapService $recap,
    ) {}

    public function dashboard(Request $request): View
    {
        $filter = ReportFilter::fromRequest($request);
        $summary = $this->sales->summary($filter);
        $trend = $this->sales->monthlyTrend($filter);
        $comparison = $this->sales->comparisonTrend($filter);
        $statusBreakdown = $this->sales->statusBreakdown($filter);
        $topProducts = $this->sales->topProducts($filter, 10);
        $topCustomers = $this->sales->topCustomers($filter, 10);
        $exceptions = $this->sales->exceptionTrend($filter);
        $byShop = $this->sales->salesByShop($filter);

        return view('transactions.dashboard', [
            'filter' => $filter,
            'shops' => $this->recap->shopOptions(),
            'marketplaces' => $this->recap->marketplaceOptions(),
            'years' => $this->recap->availableYears($filter->shopId, $filter->marketplace),
            'summary' => $summary,
            'previous' => $this->sales->previousSummary($filter),
            'previousLabel' => $this->sales->previousLabel($filter),
            'trend' => $trend,
            'comparison' => $comparison,
            'statusBreakdown' => $statusBreakdown,
            'topProducts' => $topProducts,
            'topCustomers' => $topCustomers,
            'exceptions' => $exceptions,
            'byShop' => $byShop,
            'empty' => $this->sales->isEmpty(),
        ]);
    }

    /** Daftar transaksi dengan filter, pencarian, sorting, pagination server-side. */
    public function index(Request $request): View
    {
        $filter = ReportFilter::fromRequest($request);
        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $allowedStatus = array_keys((array) config('marketplace.status_labels', []));
        $status = in_array($status, $allowedStatus, true) ? $status : '';
        $sort = (string) $request->query('sort', 'order_created_at');
        $dir = strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortMap = [
            'order_created_at' => 'order_created_at', 'order_no' => 'marketplace_order_no',
            'buyer' => 'buyer_username', 'status' => 'status', 'subtotal' => 'subtotal',
        ];
        $sortCol = $sortMap[$sort] ?? 'order_created_at';

        $query = SalesOrder::query()
            ->with(['shop:id,name', 'items:id,sales_order_id,product_name,sku,variation,quantity,subtotal'])
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->when($filter->marketplace !== null, fn ($q) => $q->whereIn('marketplace_account_id', $filter->marketplaceAccountIds() ?? []))
            ->when($status !== '', fn ($q) => $q->where('status', $status));
        [$start, $end] = $filter->range();
        $query->where('order_created_at', '>=', $start)->where('order_created_at', '<', $end);
        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($q) use ($like): void {
                $q->where('marketplace_order_no', 'like', $like)
                    ->orWhere('buyer_username', 'like', $like)
                    ->orWhere('tracking_no', 'like', $like)
                    ->orWhereHas('items', fn ($i) => $i->where('product_name', 'like', $like)->orWhere('sku', 'like', $like));
            });
        }
        $orders = $query->orderBy($sortCol, $dir)->orderByDesc('id')->get();

        if ($request->expectsJson()) {
            return response()->json([
                'rows' => $orders->getCollection()->map(fn (SalesOrder $o) => $this->rowPayload($o))->values(),
                'total' => $orders->total(),
                'page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
            ]);
        }

        return view('transactions.index', [
            'filter' => $filter,
            'shops' => $this->recap->shopOptions(),
            'marketplaces' => $this->recap->marketplaceOptions(),
            'years' => $this->recap->availableYears($filter->shopId, $filter->marketplace),
            'orders' => $orders,
            'q' => $search,
            'status' => $status,
            'sort' => $sort,
            'dir' => $dir,
        ]);
    }

    /** Detail satu transaksi (JSON untuk modal). */
    public function show(Request $request, SalesOrder $order)
    {
        $order->load(['shop:id,name', 'account:id,label', 'items', 'events' => fn ($q) => $q->orderByDesc('occurred_at')->limit(50), 'returns.items', 'financial']);

        if ($request->expectsJson()) {
            return response()->json([
                'order' => $this->rowPayload($order) + [
                    'tracking_no' => $order->tracking_no,
                    'shipping_option' => $order->shipping_option,
                    'payment_method' => $order->payment_method,
                    'city' => $order->city,
                    'province' => $order->province,
                    'completed_at' => optional($order->order_completed_at)?->format('Y-m-d H:i'),
                    'cancel_reason' => $order->cancel_reason,
                    'cancel_status' => $order->cancel_status,
                    'failed_delivery_status' => $order->failed_delivery_status,
                    'compensation_amount' => (float) $order->compensation_amount,
                    'shop' => $order->shop?->name,
                    'account' => $order->account?->label,
                    'created_at' => optional($order->order_created_at)?->format('Y-m-d H:i'),
                ],
                'items' => $order->items->map(fn ($i) => [
                    'product_name' => $i->product_name, 'sku' => $i->sku, 'variation' => $i->variation,
                    'quantity' => (float) $i->quantity, 'price' => (float) $i->price_after_discount, 'subtotal' => (float) $i->subtotal,
                ])->values(),
                'events' => $order->events->map(fn ($e) => [
                    'type' => $e->event_type, 'source' => $e->source, 'old' => $e->old_status, 'new' => $e->new_status,
                    'notes' => $e->notes, 'at' => optional($e->occurred_at)?->format('Y-m-d H:i'),
                ])->values(),
                'returns' => $order->returns->map(fn ($r) => [
                    'return_no' => $r->marketplace_return_no, 'refund_total' => (float) $r->refund_total,
                    'status' => $r->status, 'type' => $r->return_type, 'reason' => $r->reason,
                    'refund_completed_at' => optional($r->refund_completed_at)?->format('Y-m-d H:i'),
                    'items' => $r->items->map(fn ($it) => ['product_name' => $it->product_name, 'variation' => $it->variation, 'quantity' => (float) $it->quantity]),
                ])->values(),
                'financial' => $order->financial ? [
                    'sales_amount' => (float) $order->financial->sales_amount,
                    'cancelled_amount' => (float) $order->financial->cancelled_amount,
                    'refund_amount' => (float) $order->financial->refund_amount,
                    'compensation_amount' => (float) $order->financial->compensation_amount,
                    'net_amount' => (float) $order->financial->net_amount,
                    'tax_base' => (float) $order->financial->tax_base,
                    'tax_payable' => $order->financial->tax_payable !== null ? (float) $order->financial->tax_payable : null,
                ] : null,
                'status_label' => $order->statusLabel(),
            ]);
        }

        return view('transactions.show', ['order' => $order]);
    }

    /** Export Daftar Barang Pesanan satu pesanan (tombol "Export Data" di halaman Detail Pesanan). */
    public function exportOrder(SalesOrder $order, ExcelExporter $exporter): Response
    {
        $order->load(['shop:id,name', 'items']);
        $rows = [];
        $no = 0;
        foreach ($order->items as $item) {
            $no++;
            $rows[] = [
                $no, $item->product_name, $item->sku ?? '-', $item->variation ?? '-',
                (float) $item->price_after_discount, (int) $item->quantity, (float) $item->subtotal,
            ];
        }

        $sheet = [
            'title' => 'Barang Pesanan',
            'heading' => [
                'Daftar Barang Pesanan: '.$order->marketplace_order_no,
                'Toko: '.($order->shop?->name ?? '-').' | Pembeli: '.($order->buyer_username ?? '-'),
            ],
            'headers' => ['No', 'Nama Produk', 'No Ref SKU', 'Nama Variasi', 'Harga Setelah Diskon', 'Qty', 'Sub Total'],
            'rows' => $rows,
            'widths' => [6, 40, 20, 24, 20, 8, 16],
        ];
        ActivityLogger::log('export_report', 'Unduh detail barang pesanan '.$order->marketplace_order_no.': '.count($rows).' baris');

        return $exporter->download([$sheet], 'pesanan_'.$order->marketplace_order_no.'_'.date('Ymd_His').'.xlsx');
    }

    /** Export daftar transaksi (maks. 20.000 baris) ke Excel. */
    public function export(Request $request, ExcelExporter $exporter): Response
    {
        $filter = ReportFilter::fromRequest($request);
        $status = (string) $request->query('status', '');
        $allowedStatus = array_keys((array) config('marketplace.status_labels', []));
        $status = in_array($status, $allowedStatus, true) ? $status : '';
        [$start, $end] = $filter->range();

        $rows = [];
        SalesOrder::query()
            ->with(['shop:id,name', 'items'])
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->when($filter->marketplace !== null, fn ($q) => $q->whereIn('marketplace_account_id', $filter->marketplaceAccountIds() ?? []))
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->where('order_created_at', '>=', $start)->where('order_created_at', '<', $end)
            ->orderBy('order_created_at')
            ->chunk(500, function ($orders) use (&$rows): void {
                foreach ($orders as $o) {
                    $first = true;
                    foreach ($o->items as $item) {
                        $rows[] = [
                            $first ? $o->marketplace_order_no : '', $first ? $o->shop?->name : '',
                            $first ? optional($o->order_created_at)->format('Y-m-d H:i') : '',
                            $first ? $o->buyer_username : '', $first ? $o->statusLabel() : '',
                            $item->product_name, $item->sku, $item->variation,
                            (float) $item->quantity, (float) $item->price_after_discount, (float) $item->subtotal,
                            $first ? (float) $o->subtotal : '',
                        ];
                        $first = false;
                    }
                    if ($o->items->isEmpty()) {
                        $rows[] = [$o->marketplace_order_no, $o->shop?->name, optional($o->order_created_at)->format('Y-m-d H:i'), $o->buyer_username, $o->statusLabel(), '', '', '', 0, 0, 0, (float) $o->subtotal];
                    }
                }
            });

        $sheet = [
            'title' => 'Transaksi',
            'heading' => ['Daftar Transaksi', 'Filter: '.$filter->label().' | Rentang: '.$filter->rangeLabel()],
            'headers' => ['No. Pesanan', 'Toko', 'Waktu Pesanan Dibuat', 'Pembeli', 'Status', 'Nama Produk', 'SKU', 'Variasi', 'Jumlah', 'Harga Setelah Diskon', 'Subtotal Item', 'Subtotal Pesanan'],
            'rows' => $rows,
            'widths' => [20, 14, 18, 18, 16, 36, 18, 18, 8, 16, 14, 16],
        ];
        ActivityLogger::log('export_report', 'Unduh daftar transaksi ('.$filter->label().'): '.count($rows).' baris item');

        return $exporter->download([$sheet], 'transaksi_'.date('Ymd_His').'.xlsx');
    }

    private function rowPayload(SalesOrder $o): array
    {
        return [
            'id' => $o->id,
            'order_no' => $o->marketplace_order_no,
            'buyer' => $o->buyer_username,
            'status' => $o->status,
            'status_label' => $o->statusLabel(),
            'subtotal' => (float) $o->subtotal,
            'product_count' => (float) $o->product_count,
            'order_created_at' => optional($o->order_created_at)?->format('Y-m-d H:i'),
            'shop' => $o->shop?->name,
            'items_count' => $o->relationLoaded('items') ? $o->items->count() : $o->items()->count(),
        ];
    }
}
