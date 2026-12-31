<?php

namespace App\Services\Reporting;

use App\Models\SalesReturn;
use Illuminate\Support\Facades\DB;

/**
 * Rekap per customer (Username Pembeli) dengan pagination & sorting SQL,
 * filter provinsi / metode pengiriman / metode pembayaran, serta kolom
 * mayoritas yang dipakai tiap customer (provinsi, pengiriman, pembayaran).
 */
class CustomerReportService
{
    /**
     * @param  array{search?: ?string, sort?: ?string, dir?: ?string, province?: ?string, shipping?: ?string, payment?: ?string}  $opts
     * @return array{rows: array<int, array<string, mixed>>, total: int, page: int, per_page: int, last_page: int}
     */
    public function paginate(ReportFilter $filter, array $opts = [], int $page = 1, int $perPage = 25): array
    {
        [$start, $end] = $filter->range();
        $search = trim((string) ($opts['search'] ?? ''));
        $province = trim((string) ($opts['province'] ?? ''));
        $shipping = trim((string) ($opts['shipping'] ?? ''));
        $payment = trim((string) ($opts['payment'] ?? ''));

        $base = $this->baseQuery($filter, $opts)
            ->when($search !== '', fn ($q) => $q->where('buyer_username', 'like', '%'.addcslashes($search, '%_\\').'%'));

        // Sorting lewat SQL (menggantikan pengurutan klien DataTables).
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

        // Total baris kandidat (distinct customer) — bukan total order.
        $total = (int) (clone $base)->distinct()->count('buyer_username');

        $rows = $base->groupBy('buyer_username')->selectRaw("
                buyer_username,
                COUNT(*) as orders,
                COALESCE(SUM(product_count), 0) as items,
                COALESCE(SUM(subtotal), 0) as subtotal,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
                SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) as cancelled,
                SUM(CASE WHEN status = 'failed_delivery' THEN 1 ELSE 0 END) as failed,
                MAX(order_created_at) as last_order
            ")->orderBy($sort, $dir)->orderBy('buyer_username')->limit($perPage)->offset(max(0, $page - 1) * $perPage)->get();

        // Agregat retur untuk username di halaman ini saja (query terpisah, tanpa join
        // yang menggandakan baris) — plus filter provinsi/metode pada pesanannya.
        $names = $rows->pluck('buyer_username')->all();
        $returnAgg = [];
        if ($names !== []) {
            [$completedRefundSql, $completedRefundBindings] = SalesReturn::completedRefundCondition('r.status');
            $returnAgg = DB::table('sales_returns as r')
                ->join('sales_orders as o', 'o.id', '=', 'r.sales_order_id')
                ->whereIn('o.buyer_username', $names)
                ->where('r.order_created_at', '>=', $start)
                ->where('r.order_created_at', '<', $end)
                ->when($filter->shopId !== null, fn ($q) => $q->where('r.shop_id', $filter->shopId))
                ->tap(fn ($q) => $filter->applyMarketplace($q, 'r.marketplace_account_id'))
                ->when($province !== '', fn ($q) => $q->where('o.province', $province))
                ->when($shipping !== '', fn ($q) => $q->where('o.shipping_option', $shipping))
                ->when($payment !== '', fn ($q) => $q->where('o.payment_method', $payment))
                ->groupBy('o.buyer_username')
                ->selectRaw("o.buyer_username, COUNT(DISTINCT r.id) as returns, COALESCE(SUM(CASE WHEN {$completedRefundSql} THEN r.refund_total ELSE 0 END), 0) as refund", $completedRefundBindings)
                ->get()
                ->keyBy('buyer_username')
                ->all();
        }

        // Mayoritas provinsi / metode pengiriman / metode pembayaran per username.
        $modes = ['province' => [], 'shipping' => [], 'payment' => []];
        if ($names !== []) {
            $modes['province'] = $this->modeMap($filter, $opts, $names, 'province');
            $modes['shipping'] = $this->modeMap($filter, $opts, $names, 'shipping_option');
            $modes['payment'] = $this->modeMap($filter, $opts, $names, 'payment_method');
        }

        $out = [];
        foreach ($rows as $r) {
            $ret = $returnAgg[$r->buyer_username] ?? null;

            $out[] = [
                'buyer_username' => (string) $r->buyer_username,
                'province' => $modes['province'][$r->buyer_username] ?? null,
                'shipping' => $modes['shipping'][$r->buyer_username] ?? null,
                'payment' => $modes['payment'][$r->buyer_username] ?? null,
                'orders' => (int) $r->orders,
                'items' => (float) $r->items,
                'subtotal' => (float) $r->subtotal,
                'completed' => (int) $r->completed,
                'cancelled' => (int) $r->cancelled,
                'failed' => (int) $r->failed,
                'returns' => (int) ($ret->returns ?? 0),
                'refund' => (float) ($ret->refund ?? 0),
                'last_order' => $r->last_order,
            ];
        }

        $perPage = max(1, $perPage);

        return [
            'rows' => $out,
            'total' => $total,
            'page' => max(1, $page),
            'per_page' => $perPage,
            'last_page' => max(1, (int) ceil($total / $perPage)),
        ];
    }

    /** Ringkasan kartu statistik halaman (tanpa pencarian). */
    public function summary(ReportFilter $filter, array $opts = []): array
    {
        $base = $this->baseQuery($filter, $opts);

        $totals = (clone $base)
            ->selectRaw('COUNT(DISTINCT buyer_username) as customers, COUNT(*) as orders, COALESCE(SUM(subtotal), 0) as nominal')
            ->first();

        $top = (clone $base)
            ->groupBy('buyer_username')
            ->selectRaw('buyer_username, COUNT(*) as cnt')
            ->orderByDesc('cnt')
            ->orderBy('buyer_username')
            ->limit(1)
            ->first();

        $topProvince = (clone $base)
            ->whereNotNull('province')
            ->where('province', '!=', '')
            ->groupBy('province')
            ->selectRaw('province, COUNT(DISTINCT buyer_username) as cnt')
            ->orderByDesc('cnt')
            ->orderBy('province')
            ->limit(1)
            ->first();

        return [
            'customers' => (int) ($totals->customers ?? 0),
            'orders' => (int) ($totals->orders ?? 0),
            'nominal' => (float) ($totals->nominal ?? 0),
            'top_customer' => $top !== null
                ? ['username' => (string) $top->buyer_username, 'orders' => (int) $top->cnt]
                : null,
            'top_province' => $topProvince !== null
                ? ['province' => (string) $topProvince->province, 'customers' => (int) $topProvince->cnt]
                : null,
        ];
    }

    /**
     * Opsi filter provinsi / metode pengiriman / metode pembayaran dari data
     * toko+marketplace (tanpa batas periode — agar pilihan tetap stabil).
     *
     * @return array{provinces: array<int, string>, shippings: array<int, string>, payments: array<int, string>}
     */
    public function filterOptions(ReportFilter $filter): array
    {
        $make = fn () => DB::table('sales_orders')
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q));

        $base = $make();
        $pluck = function (string $col) use ($base): array {
            $q = (clone $base);

            return $q->whereNotNull($col)->where($col, '!=', '')
                ->distinct()->orderBy($col)->pluck($col)
                ->map(fn ($v): string => (string) $v)->all();
        };

        return [
            'provinces' => $pluck('province'),
            'shippings' => $pluck('shipping_option'),
            'payments' => $pluck('payment_method'),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public function all(ReportFilter $filter, int $limit = 10000, array $opts = []): array
    {
        return $this->paginate($filter, ['sort' => 'subtotal'] + $opts, 1, $limit)['rows'];
    }

    /** Detail pesanan seorang customer dalam rentang filter. */
    public function detail(ReportFilter $filter, string $username, int $limit = 100, array $opts = [])
    {
        $province = trim((string) ($opts['province'] ?? ''));
        $shipping = trim((string) ($opts['shipping'] ?? ''));
        $payment = trim((string) ($opts['payment'] ?? ''));
        [$start, $end] = $filter->range();

        return \App\Models\SalesOrder::query()
            ->with(['shop:id,name', 'returns:id,sales_order_id,status,refund_total,refund_completed_at'])
            ->where('buyer_username', $username)
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->when($province !== '', fn ($q) => $q->where('province', $province))
            ->when($shipping !== '', fn ($q) => $q->where('shipping_option', $shipping))
            ->when($payment !== '', fn ($q) => $q->where('payment_method', $payment))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->orderByDesc('order_created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Basis query bersama: pesanan customer pada periode+toko+marketplace,
     * dengan filter level order (provinsi / pengiriman / pembayaran).
     *
     * @param  array{province?: ?string, shipping?: ?string, payment?: ?string}  $opts
     * @return \Illuminate\Database\Query\Builder
     */
    private function baseQuery(ReportFilter $filter, array $opts)
    {
        [$start, $end] = $filter->range();
        $province = trim((string) ($opts['province'] ?? ''));
        $shipping = trim((string) ($opts['shipping'] ?? ''));
        $payment = trim((string) ($opts['payment'] ?? ''));

        return DB::table('sales_orders')
            ->whereNotNull('buyer_username')
            ->where('buyer_username', '!=', '')
            ->where('order_created_at', '>=', $start)
            ->where('order_created_at', '<', $end)
            ->when($filter->shopId !== null, fn ($q) => $q->where('shop_id', $filter->shopId))
            ->tap(fn ($q) => $filter->applyMarketplace($q))
            ->when($province !== '', fn ($q) => $q->where('province', $province))
            ->when($shipping !== '', fn ($q) => $q->where('shipping_option', $shipping))
            ->when($payment !== '', fn ($q) => $q->where('payment_method', $payment));
    }

    /**
     * Nilai mayoritas (mode) per username untuk satu kolom pesanan.
     * Seri dipecah: order terakhir dipakai menang, lalu alfabetis.
     *
     * @param  array<int, string>  $names
     * @return array<string, string>
     */
    private function modeMap(ReportFilter $filter, array $opts, array $names, string $column): array
    {
        $pairs = $this->baseQuery($filter, $opts)
            ->whereIn('buyer_username', $names)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->groupBy('buyer_username', $column)
            ->selectRaw("buyer_username, {$column} as val, COUNT(*) as cnt, MAX(order_created_at) as last_seen")
            ->get();

        $best = [];
        foreach ($pairs as $p) {
            $u = (string) $p->buyer_username;
            $cnt = (int) $p->cnt;
            $last = (string) $p->last_seen;
            $val = (string) $p->val;
            $cur = $best[$u] ?? null;
            if (
                $cur === null
                || $cnt > $cur['cnt']
                || ($cnt === $cur['cnt'] && $last > $cur['last'])
                || ($cnt === $cur['cnt'] && $last === $cur['last'] && $val < $cur['val'])
            ) {
                $best[$u] = ['val' => $val, 'cnt' => $cnt, 'last' => $last];
            }
        }

        $out = [];
        foreach ($best as $u => $b) {
            $out[$u] = $b['val'];
        }

        return $out;
    }
}
