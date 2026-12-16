<?php

namespace App\Services\Reporting;

use Illuminate\Support\Facades\DB;

/**
 * Rekap per customer (Username Pembeli) dengan pagination & sorting SQL.
 */
class CustomerReportService
{
    /**
     * @param  array{search?: ?string, sort?: ?string, dir?: ?string}  $opts
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function paginate(ReportFilter $filter, array $opts = [], int $page = 1, int $perPage = 25): array
    {
        [$start, $end] = $filter->range();
        $search = trim((string) ($opts['search'] ?? ''));

        $base = DB::table('sales_orders')
            ->whereNotNull('buyer_username')
            ->where('buyer_username', '!=', '')
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->when($search !== '', fn ($q) => $q->where('buyer_username', 'like', '%'.addcslashes($search, '%_\\').'%'));

        $sortMap = [
            'username' => 'buyer_username',
            'orders' => 'orders',
            'items' => 'items',
            'subtotal' => 'subtotal',
            'completed' => 'completed',
            'cancelled' => 'cancelled',
            'returns' => 'returns',
            'refund' => 'refund',
            'last_order' => 'last_order',
        ];
        $sort = $sortMap[(string) ($opts['sort'] ?? 'subtotal')] ?? 'subtotal';
        $dir = strtolower((string) ($opts['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        $total = (int) (clone $base)->distinct()->count('buyer_username');

        $rows = $base
            ->groupBy('buyer_username')
            ->selectRaw("
                buyer_username,
                COUNT(*) as orders,
                COALESCE(SUM(product_count), 0) as items,
                COALESCE(SUM(subtotal), 0) as subtotal,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                MAX(order_created_at) as last_order
            ")
            ->orderBy($sort, $dir)
            ->orderBy('buyer_username')
            ->limit($perPage)
            ->offset(max(0, ($page - 1) * $perPage))
            ->get();

        // Agregat retur untuk username di halaman ini saja (query terpisah, tanpa join yang menggandakan baris).
        $names = $rows->pluck('buyer_username')->all();
        $returnAgg = [];
        if ($names !== []) {
            $returnAgg = DB::table('sales_returns as r')
                ->join('sales_orders as o', 'o.id', '=', 'r.sales_order_id')
                ->whereIn('o.buyer_username', $names)
                ->where('r.order_created_at', '>=', $start)
                ->where('r.order_created_at', '<', $end)
                ->when($filter->shopId !== null, fn ($q) => $q->where('r.shop_id', $filter->shopId))
                ->tap(fn ($q) => $filter->applyMarketplace($q, 'r.marketplace_account_id'))
                ->groupBy('o.buyer_username')
                ->selectRaw('o.buyer_username, COUNT(DISTINCT r.id) as returns, COALESCE(SUM(r.refund_total), 0) as refund')
                ->get()
                ->keyBy('buyer_username')
                ->all();
        }

        $out = [];
        foreach ($rows as $r) {
            $ret = $returnAgg[$r->buyer_username] ?? null;
            $out[] = [
                'buyer_username' => (string) $r->buyer_username,
                'orders' => (int) $r->orders,
                'items' => (float) $r->items,
                'subtotal' => (float) $r->subtotal,
                'completed' => (int) $r->completed,
                'cancelled' => (int) $r->cancelled,
                'returns' => (int) ($ret->returns ?? 0),
                'refund' => (float) ($ret->refund ?? 0),
                'last_order' => $r->last_order,
            ];
        }

        return [
            'rows' => $out,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** Seluruh customer dalam rentang (limit aman untuk export). */
    public function all(ReportFilter $filter, int $limit = 10000): array
    {
        return $this->paginate($filter, ['sort' => 'subtotal'], 1, $limit)['rows'];
    }

    /** Detail pesanan seorang customer dalam rentang filter. */
    public function detail(ReportFilter $filter, string $username, int $limit = 100)
    {
        [$start, $end] = $filter->range();

        return \App\Models\SalesOrder::query()
            ->with(['shop:id,name', 'returns:id,sales_order_id,refund_total,refund_completed_at'])
            ->where('buyer_username', $username)
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->orderByDesc('order_created_at')
            ->limit($limit)
            ->get();
    }
}
