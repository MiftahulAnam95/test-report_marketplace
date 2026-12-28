<?php

namespace App\Services\Transaction;

use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Services\Import\RowInvalidException;
use Illuminate\Support\Facades\DB;

/**
 * Menerapkan satu baris ternormalisasi ke tabel transaksi utama.
 * Idempoten: memakai Unique key identitas (shop + akun + no pesanan) untuk
 * order dan (order + source_line_key) untuk item sehingga upload ulang tidak
 * pernah menghasilkan data ganda. Baris yang tidak ada di file baru tidak
 * dihapus.
 */
class RowApplier
{
    /**
     * Cache pesanan per chunk (satu query whereIn alih-alih satu query per
     * baris) + daftar pesanan yang sudah dipastikan belum ada.
     *
     * @var array<string, SalesOrder>
     */
    private array $orderCache = [];

    /** @var array<string, true> */
    private array $orderMissing = [];

    /**
     * Cache item pesanan per chunk: [sales_order_id][source_line_key] => item.
     * Fase 3: item dimuat sekali per chunk (batch) alih-alih satu query per
     * baris, dan ringkasan pesanan dihitung dari cache yang selalu mutakhir.
     *
     * @var array<int, array<string, SalesOrderItem>>
     */
    private array $itemCache = [];

    /** @var array<int, true> pesanan yang seluruh itemnya sudah ada di $itemCache */
    private array $itemsLoadedFor = [];

    /**
     * Cache item return per chunk: [sales_return_id][source_line_key] => item.
     *
     * @var array<int, array<string, \App\Models\SalesReturnItem>>
     */
    private array $returnItemCache = [];

    /** @var array<int, true> */
    private array $returnItemsLoadedFor = [];

    /** @var array<int, true> pesanan yang keuangan transaksinya disinkronkan ulang di akhir chunk */
    private array $financePending = [];

    /** @var array<int, array<string, mixed>> event yang ditulis massal setelah transaksi chunk commit */
    private array $pendingEvents = [];

    private bool $chunkActive = false;

    public function __construct(
        private readonly StatusResolver $statuses,
        private readonly \App\Services\ProductMapping\ProductMappingService $mappings,
        private readonly FinanceService $finance,
    ) {}

    /**
     * Mulai satu chunk: pindai sekali pesanan & produk yang sudah ada
     * (batch query), sehingga pemrosesan tiap baris tidak perlu query
     * pemeriksaan berulang. Diakhiri dengan endChunk().
     *
     * @param  iterable<int, array<string, mixed>>  $normalizedRows
     */
    public function beginChunk(ImportFile $file, iterable $normalizedRows): void
    {
        $this->orderCache = [];
        $this->orderMissing = [];
        $this->itemCache = [];
        $this->itemsLoadedFor = [];
        $this->returnItemCache = [];
        $this->returnItemsLoadedFor = [];
        $this->financePending = [];
        $this->pendingEvents = [];
        $this->chunkActive = true;

        $orderNos = [];
        $products = [];
        foreach ($normalizedRows as $row) {
            if (isset($row['order_no']) && is_string($row['order_no']) && $row['order_no'] !== '') {
                $orderNos[$row['order_no']] = true;
            }
            if (isset($row['product_name'])) {
                $products[] = [
                    'name' => $row['product_name'] ?? null,
                    'sku' => $row['sku'] ?? null,
                    'variation' => $row['variation'] ?? null,
                ];
            }
        }

        if ($orderNos !== []) {
            foreach (array_chunk(array_keys($orderNos), 500) as $batch) {
                $orders = SalesOrder::query()
                    ->where('shop_id', $file->shop_id)
                    ->where('marketplace_account_id', $file->marketplace_account_id)
                    ->whereIn('marketplace_order_no', $batch)
                    ->get();
                foreach ($orders as $order) {
                    $this->orderCache[(string) $order->marketplace_order_no] = $order;
                }
            }
        }

        // Fase 3: muat seluruh item pesanan dalam chunk sekaligus (batch),
        // sehingga tidak ada query item per baris.
        if ($this->orderCache !== []) {
            $orderIds = array_map(static fn (SalesOrder $o): int => (int) $o->id, array_values($this->orderCache));
            foreach (array_chunk($orderIds, 500) as $batch) {
                foreach (SalesOrderItem::query()->whereIn('sales_order_id', $batch)->get() as $item) {
                    $this->itemCache[(int) $item->sales_order_id][(string) $item->source_line_key] = $item;
                }
            }
            foreach ($orderIds as $oid) {
                $this->itemsLoadedFor[$oid] = true;
            }
        }

        $this->mappings->beginBatch($file->marketplace_account_id, $products);
        $this->finance->beginBatch();
    }

    /**
     * Buang cache pesanan setelah satu baris gagal dan transaksinya di-rollback.
     * Tanpa ini, baris berikutnya dengan pesanan sama memakai model dengan id
     * hasil rollback (0 baris ter-update) lalu INSERT item memicu FK 1452
     * yang menyesatkan — akar masalahnya bukan data, tapi cache basi.
     */
    public function invalidateOrderCache(): void
    {
        $this->orderCache = [];
        $this->orderMissing = [];
        $this->itemCache = [];
        $this->itemsLoadedFor = [];
        $this->returnItemCache = [];
        $this->returnItemsLoadedFor = [];
    }

    /** Akhiri chunk: tulis produk baru hasil discover secara massal + buang cache. */
    public function endChunk(): void
    {
        try {
            $this->mappings->endBatch();
        } finally {
            $this->finance->endBatch();
            $this->orderCache = [];
            $this->orderMissing = [];
            $this->itemCache = [];
            $this->itemsLoadedFor = [];
            $this->returnItemCache = [];
            $this->returnItemsLoadedFor = [];
            $this->financePending = [];
            $this->pendingEvents = [];
            $this->chunkActive = false;
        }
    }

    private function markFinancePending(SalesOrder $order): void
    {
        if ($order->id) {
            $this->financePending[(int) $order->id] = true;
        }
    }

    /**
     * Sinkronkan keuangan seluruh pesanan yang tersentuh chunk ini.
     * Dipanggil ProcessImportChunk SEBELUM commit transaksi chunk: bila
     * sinkronisasi gagal (mis. skema belum lengkap), chunk ikut ter-rollback
     * dan job gagal dengan pesan jelas — bukan data setengah jadi.
     */
    public function flushFinances(): void
    {
        if ($this->financePending === []) {
            return;
        }
        $ids = array_keys($this->financePending);
        $this->financePending = [];
        $orders = SalesOrder::query()->whereIn('id', $ids)->get()->all();
        $this->finance->syncMany($orders);
    }

    /** Muat seluruh item pesanan ke cache bila belum lengkap (mis. setelah invalidasi cache). */
    private function ensureItemsLoaded(SalesOrder $order): void
    {
        $oid = (int) $order->id;
        if ($oid === 0 || isset($this->itemsLoadedFor[$oid])) {
            return;
        }
        foreach ($order->items()->get() as $item) {
            $this->itemCache[$oid][(string) $item->source_line_key] = $item;
        }
        $this->itemsLoadedFor[$oid] = true;
    }

    private function ensureReturnItemsLoaded(SalesReturn $return): void
    {
        $rid = (int) $return->id;
        if ($rid === 0 || isset($this->returnItemsLoadedFor[$rid])) {
            return;
        }
        foreach ($return->items()->get() as $item) {
            $this->returnItemCache[$rid][(string) $item->source_line_key] = $item;
        }
        $this->returnItemsLoadedFor[$rid] = true;
    }

    /**
     * @param  array<string, mixed>  $row  hasil parser
     * @param  string  $lineKey  fingerprint stabil + nomor kemunculan (dari staging)
     * @return array{outcome: 'new'|'updated'|'unchanged', order_id: int|null, notes: string}
     */
    public function apply(ImportFile $file, string $fileType, array $row, string $lineKey, int $lineNo): array
    {
        return match ($fileType) {
            'order_all' => $this->applyOrderAll($file, $row, $lineKey, $lineNo),
            'cancel' => $this->applyCancel($file, $row, $lineNo),
            'failed_delivery' => $this->applyFailedDelivery($file, $row, $lineNo),
            'return' => $this->applyReturn($file, $row, $lineKey, $lineNo),
            default => throw new RowInvalidException('JENIS_TIDAK_DIKENAL', "Jenis file tidak dikenal: {$fileType}"),
        };
    }

    // ----------------------------------------------------------------- order_all

    private function applyOrderAll(ImportFile $file, array $row, string $lineKey, int $lineNo): array
    {
        $order = $this->findOrder($file, $row['order_no']);
        $targetStatus = $this->statuses->fromOrderAll($row['order_completed_at'] ?? null);
        $notes = '';

        if ($order === null) {
            [$initYear, $initMonth] = $this->partitionFromDate($row['order_created_at'] ?? null);
            if ($initYear === null) {
                $initYear = $file->period_year !== null ? (int) $file->period_year : null;
                $initMonth = $file->period_month !== null ? (int) $file->period_month : null;
            }
            $order = new SalesOrder([
                'shop_id' => $file->shop_id,
                'marketplace_account_id' => $file->marketplace_account_id,
                'marketplace_order_no' => $row['order_no'],
                'first_import_file_id' => $file->id,
                'partition_year' => $initYear,
                'partition_month' => $initMonth,
            ]);
            $this->rememberOrder($order);
            $statusBefore = null;
            $outcome = 'new';
        } else {
            $statusBefore = $order->status;
            $outcome = 'unchanged';
        }

        $changes = [];
        $assign = [
            'tracking_no' => $row['tracking_no'] ?? null,
            'shipping_option' => $row['shipping_option'] ?? null,
            'order_created_at' => $row['order_created_at'] ?? null,
            'payment_method' => $row['payment_method'] ?? null,
            'buyer_username' => $row['buyer_username'] ?? null,
            'city' => $row['city'] ?? null,
            'province' => $row['province'] ?? null,
            'order_completed_at' => $row['order_completed_at'] ?? null,
        ];
        foreach ($assign as $field => $value) {
            if ($value === null) {
                continue;
            }
            $current = $order->{$field};
            $currentStr = $current instanceof \DateTimeInterface ? $current->format('Y-m-d H:i:s') : $current;
            if ((string) $currentStr !== (string) $value) {
                if ($outcome !== 'new') {
                    $changes[$field] = [$currentStr, $value];
                }
                $order->{$field} = $value;
            }
        }

        [$partitionYear, $partitionMonth] = $this->partitionFromDate($row['order_created_at'] ?? null);
        if ($partitionYear !== null) {
            $order->partition_year = $partitionYear;
            $order->partition_month = $partitionMonth;
        }

        // Status hanya boleh naik prioritas (cancel/failed_delivery tidak ditimpa completed).
        $resolved = $this->statuses->resolve($statusBefore, $targetStatus);
        if ($resolved !== $statusBefore) {
            $order->status = $resolved;
        }
        $order->last_import_file_id = $file->id;
        $order->last_imported_at = now();

        $order->save();

        // Hitung ulang ringkasan pesanan dari seluruh item (setelah upsert item).
        $existingItem = null;
        if ($outcome !== 'new') {
            $this->ensureItemsLoaded($order);
            $existingItem = $this->itemCache[(int) $order->id][$lineKey] ?? null;
        } else {
            $this->itemsLoadedFor[(int) $order->id] = true;
            $this->itemCache[(int) $order->id] ??= [];
        }

        $itemData = [
            'partition_year' => $order->partition_year,
            'partition_month' => $order->partition_month,
            'product_name' => $row['product_name'],
            'sku' => $row['sku'] ?? null,
            'variation' => $row['variation'] ?? null,
            'price_after_discount' => $row['price_after_discount'],
            'quantity' => $row['quantity'],
            'subtotal' => $row['subtotal'] ?? '0.00',
            'last_import_file_id' => $file->id,
        ];

        if ($existingItem === null) {
            $created = $order->items()->create(array_merge($itemData, ['source_line_key' => $lineKey]));
            $this->itemCache[(int) $order->id][$lineKey] = $created;
            if ($outcome === 'unchanged') {
                $outcome = 'updated';
                $notes = 'item baru pada pesanan yang sudah ada';
            }
            $itemChanged = true;
        } else {
            $itemChanged = false;
            foreach ($itemData as $k => $v) {
                if ($k === 'last_import_file_id') {
                    continue; // metadata asal-usul, bukan perubahan data
                }
                $cur = $existingItem->{$k};
                $curStr = $cur instanceof \DateTimeInterface ? $cur->format('Y-m-d H:i:s') : (string) $cur;
                if ((string) $v !== $curStr) {
                    $itemChanged = true;
                    $existingItem->{$k} = $v;
                }
            }
            $existingItem->last_import_file_id = $file->id;
            $existingItem->save();
            if ($itemChanged && $outcome === 'unchanged') {
                $outcome = 'updated';
            }
        }

        $summary = $this->recalculateOrderSummary($order);
        if ($summary['changed'] && $outcome === 'unchanged') {
            $outcome = 'updated';
        }
        $this->markFinancePending($order);

        if ($outcome === 'new') {
            $this->event($order->id, $file->id, 'created', 'order_all', null, $order->status, 'Pesanan dibuat dari file Order.all baris '.$lineNo);
        } elseif ($statusBefore !== $order->status) {
            $this->event($order->id, $file->id, 'status_changed', 'order_all', $statusBefore, $order->status, 'Status berubah dari file Order.all baris '.$lineNo);
            if ($changes !== [] && $notes === '') {
                $notes = 'status '.$statusBefore.' → '.$order->status;
            }
        } elseif ($changes !== [] || $itemChanged) {
            $this->event($order->id, $file->id, 'updated', 'order_all', $statusBefore, $order->status, 'Data diperbarui dari file Order.all baris '.$lineNo, $changes);
        }

        $this->mappings->discover($file->marketplace_account_id, $row['product_name'], $row['sku'] ?? null, $row['variation'] ?? null);

        return ['outcome' => $outcome, 'order_id' => $order->id, 'notes' => $notes];
    }

    // ----------------------------------------------------------------- cancel

    private function applyCancel(ImportFile $file, array $row, int $lineNo): array
    {
        $order = $this->findOrder($file, $row['order_no']);
        if ($order === null) {
            throw new RowInvalidException('PESANAN_TIDAK_DITEMUKAN', "Pesanan {$row['order_no']} belum ada di data Order.all. Upload file Order.all untuk periode ini terlebih dahulu; baris cancel tidak membuat transaksi baru.", 'No. Pesanan', $row['order_no']);
        }

        $before = $order->status;
        $changes = [];
        foreach ([
            'cancel_reason' => $row['cancel_reason'] ?? null,
            'cancel_status' => $row['cancel_status'] ?? null,
        ] as $field => $value) {
            if ($value !== null && (string) $order->{$field} !== (string) $value) {
                $changes[$field] = [$order->{$field}, $value];
                $order->{$field} = $value;
            }
        }
        if ($order->cancelled_at === null) {
            $order->cancelled_at = $row['order_created_at'] ?? now()->format('Y-m-d H:i:s');
        }
        $resolved = $this->statuses->resolve($before, 'cancelled');
        $order->status = $resolved;
        $outcome = 'unchanged';
        if ($before !== $resolved) {
            $outcome = 'updated';
            $changes['status'] = [$before, $resolved];
            $this->event($order->id, $file->id, 'cancelled', 'cancel', $before, $resolved, 'Pembatalan dari file Cancel Order baris '.$lineNo, ['cancel_reason' => $row['cancel_reason'] ?? null]);
        } elseif ($changes !== []) {
            $outcome = 'updated';
            $this->event($order->id, $file->id, 'updated', 'cancel', $before, $resolved, 'Data pembatalan diperbarui dari file Cancel Order baris '.$lineNo, $changes);
        }
        if ($outcome === 'updated') {
            $order->last_import_file_id = $file->id;
            $order->last_imported_at = now();
            $order->save();
            $this->markFinancePending($order);
        }

        return ['outcome' => $outcome, 'order_id' => $order->id, 'notes' => $before !== $resolved ? 'status '.$before.' → '.$resolved : ''];
    }

    // ----------------------------------------------------------------- failed_delivery

    private function applyFailedDelivery(ImportFile $file, array $row, int $lineNo): array
    {
        $order = $this->findOrder($file, $row['order_no']);
        if ($order === null) {
            throw new RowInvalidException('PESANAN_TIDAK_DITEMUKAN', "Pesanan {$row['order_no']} belum ada di data Order.all. Upload file Order.all untuk periode ini terlebih dahulu; baris failed delivery tidak membuat transaksi baru.", 'No. Pesanan', $row['order_no']);
        }

        $before = $order->status;
        $changes = [];
        foreach ([
            'failed_delivery_status' => $row['failed_delivery_status'] ?? null,
            'tracking_no' => $row['tracking_no'] ?? null,
            'shipping_option' => $row['shipping_option'] ?? null,
        ] as $field => $value) {
            if ($value !== null && (string) $order->{$field} !== (string) $value) {
                $changes[$field] = [$order->{$field}, $value];
                $order->{$field} = $value;
            }
        }
        $compensation = (string) ($row['compensation_amount'] ?? '0.00');
        if ((float) $compensation > 0 && (string) $order->compensation_amount !== $compensation) {
            $changes['compensation_amount'] = [(string) $order->compensation_amount, $compensation];
            $order->compensation_amount = $compensation;
        }
        if ($order->failed_delivery_at === null) {
            $order->failed_delivery_at = $row['order_created_at'] ?? now()->format('Y-m-d H:i:s');
        }
        $resolved = $this->statuses->resolve($before, 'failed_delivery');
        $order->status = $resolved;
        $outcome = 'unchanged';
        if ($before !== $resolved) {
            $outcome = 'updated';
            $changes['status'] = [$before, $resolved];
            $this->event($order->id, $file->id, 'failed_delivery', 'failed_delivery', $before, $resolved, 'Gagal kirim dari file Failed Delivery baris '.$lineNo, $changes);
        } elseif ($changes !== []) {
            $outcome = 'updated';
            $this->event($order->id, $file->id, 'updated', 'failed_delivery', $before, $resolved, 'Data gagal kirim diperbarui dari file Failed Delivery baris '.$lineNo, $changes);
        }
        if ($outcome === 'updated') {
            $order->last_import_file_id = $file->id;
            $order->last_imported_at = now();
            $order->save();
            $this->markFinancePending($order);
        }

        return ['outcome' => $outcome, 'order_id' => $order->id, 'notes' => $before !== $resolved ? 'status '.$before.' → '.$resolved : ''];
    }

    // ----------------------------------------------------------------- return

    private function applyReturn(ImportFile $file, array $row, string $lineKey, int $lineNo): array
    {
        $order = $this->findOrder($file, $row['order_no']);

        $return = SalesReturn::query()
            ->where('shop_id', $file->shop_id)
            ->where('marketplace_account_id', $file->marketplace_account_id)
            ->where('marketplace_return_no', $row['return_no'])
            ->first();
        $isNew = $return === null;
        if ($isNew) {
            [$initYear, $initMonth] = $this->partitionFromDate($row['order_created_at'] ?? $row['refund_completed_at'] ?? null);
            if ($initYear === null) {
                $initYear = $file->period_year !== null ? (int) $file->period_year : null;
                $initMonth = $file->period_month !== null ? (int) $file->period_month : null;
            }
            $return = new SalesReturn([
                'shop_id' => $file->shop_id,
                'marketplace_account_id' => $file->marketplace_account_id,
                'marketplace_return_no' => $row['return_no'],
                'first_import_file_id' => $file->id,
                'partition_year' => $initYear,
                'partition_month' => $initMonth,
            ]);
        }
        $changes = [];
        $return->sales_order_id = $order?->id;
        $return->marketplace_order_no = $row['order_no'];
        foreach ([
            'order_created_at' => $row['order_created_at'] ?? null,
            'status' => $row['status'] ?? null,
            'return_type' => $row['return_type'] ?? null,
            'reason' => isset($row['reason']) ? mb_substr((string) $row['reason'], 0, 255) : null,
            'refund_completed_at' => $row['refund_completed_at'] ?? null,
            'item_return_status' => $row['item_return_status'] ?? null,
        ] as $field => $value) {
            $current = $return->{$field};
            $curStr = $current instanceof \DateTimeInterface ? $current->format('Y-m-d H:i:s') : $current;
            if ($value !== null && (string) $curStr !== (string) $value) {
                if (! $isNew) {
                    $changes[$field] = [$curStr, $value];
                }
                $return->{$field} = $value;
            }
        }
        [$returnYear, $returnMonth] = $this->partitionFromDate($row['order_created_at'] ?? $row['refund_completed_at'] ?? null);
        if ($returnYear !== null) {
            $return->partition_year = $returnYear;
            $return->partition_month = $returnMonth;
        }
        $return->last_import_file_id = $file->id;
        $return->save();

        $this->ensureReturnItemsLoaded($return);
        $item = $this->returnItemCache[(int) $return->id][$lineKey] ?? null;
        $itemData = [
            'partition_year' => $return->partition_year,
            'partition_month' => $return->partition_month,
            'product_name' => $row['product_name'],
            'variation' => $row['variation'] ?? null,
            'quantity' => $row['quantity'] ?? '0.00',
            'refund_amount' => isset($row['refund_total']) && (float) $row['refund_total'] > 0 ? $row['refund_total'] : null,
        ];
        $outcome = $isNew ? 'new' : 'unchanged';
        if ($item === null) {
            $createdReturnItem = $return->items()->create(array_merge($itemData, ['source_line_key' => $lineKey]));
            $this->returnItemCache[(int) $return->id][$lineKey] = $createdReturnItem;
            $this->returnItemsLoadedFor[(int) $return->id] = true;
            $itemChanged = true;
            if (! $isNew) {
                $outcome = 'updated';
            }
        } else {
            $itemChanged = false;
            foreach ($itemData as $k => $v) {
                if ((string) $item->{$k} !== (string) $v) {
                    $item->{$k} = $v;
                    $itemChanged = true;
                }
            }
            if ($itemChanged) {
                $item->save();
                if ($outcome === 'unchanged') {
                    $outcome = 'updated';
                }
            }
        }

        // refund_total: bila satu file berisi beberapa baris per No. Pengembalian,
        // nilai Total Pengembalian Dana biasanya sama per baris → pakai angka maksimum.
        $refund = (string) ($row['refund_total'] ?? '0.00');
        if ((float) $refund > (float) $return->refund_total) {
            $return->refund_total = $refund;
            $return->save();
            if ($outcome === 'unchanged') {
                $outcome = 'updated';
            }
        }

        if ($order !== null) {
            $this->markFinancePending($order);
        }

        if ($isNew) {
            $this->event($order?->id, $file->id, 'return_recorded', 'return', $order?->status, $order?->status, 'Pengembalian '.$row['return_no'].' dicatat dari file Return baris '.$lineNo, ['return_no' => $row['return_no']]);
        } elseif ($changes !== [] || $itemChanged) {
            $this->event($order?->id, $file->id, 'return_recorded', 'return', $order?->status, $order?->status, 'Pengembalian '.$row['return_no'].' diperbarui dari file Return baris '.$lineNo, $changes);
            if ($outcome === 'unchanged') {
                $outcome = 'updated';
            }
        }

        return ['outcome' => $outcome, 'order_id' => $order?->id, 'notes' => ''];
    }

    // ----------------------------------------------------------------- helpers

    /** @return array{0:?int,1:?int} */
    private function partitionFromDate(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [null, null];
        }

        $timestamp = $value instanceof \DateTimeInterface ? $value->getTimestamp() : (is_numeric($value) ? (int) $value : strtotime((string) $value));
        if ($timestamp === false) {
            return [null, null];
        }

        return [(int) date('Y', $timestamp), (int) date('n', $timestamp)];
    }

    private function findOrder(ImportFile $file, string $orderNo): ?SalesOrder
    {
        if ($this->chunkActive) {
            if (isset($this->orderCache[$orderNo])) {
                return $this->orderCache[$orderNo];
            }
            if (isset($this->orderMissing[$orderNo])) {
                return null;
            }
        }

        $order = SalesOrder::query()
            ->where('shop_id', $file->shop_id)
            ->where('marketplace_account_id', $file->marketplace_account_id)
            ->where('marketplace_order_no', $orderNo)
            ->first();

        if ($this->chunkActive) {
            if ($order !== null) {
                $this->orderCache[$orderNo] = $order;
            } else {
                $this->orderMissing[$orderNo] = true;
            }
        }

        return $order;
    }

    /** Daftarkan pesanan baru ke cache chunk agar baris berikutnya memakai objek yang sama. */
    private function rememberOrder(SalesOrder $order): void
    {
        if (! $this->chunkActive) {
            return;
        }
        unset($this->orderMissing[(string) $order->marketplace_order_no]);
        $this->orderCache[(string) $order->marketplace_order_no] = $order;
    }

    /** @return array{changed: bool, subtotal: string, product_count: string, sales: float} */
    private function recalculateOrderSummary(SalesOrder $order): array
    {
        // Fase 3: jumlah dari cache item chunk yang selalu mutakhir (setiap
        // upsert memperbaruinya) — tanpa query ulang per baris.
        $this->ensureItemsLoaded($order);
        $items = array_values($this->itemCache[(int) $order->id] ?? []);
        $subtotal = 0.0;
        $qty = 0.0;
        foreach ($items as $item) {
            $subtotal += (float) $item->subtotal;
            $qty += (float) $item->quantity;
        }
        $newSubtotal = number_format($subtotal, 2, '.', '');
        $newQty = number_format($qty, 2, '.', '');
        $changed = false;
        if ((string) $order->subtotal !== $newSubtotal) {
            $order->subtotal = $newSubtotal;
            $changed = true;
        }
        if ((string) $order->product_count !== $newQty) {
            $order->product_count = $newQty;
            $changed = true;
        }
        if ($changed) {
            $order->save();
        }

        return ['changed' => $changed, 'subtotal' => $newSubtotal, 'product_count' => $newQty, 'sales' => round($subtotal, 2)];
    }

    private function event(?int $orderId, int $fileId, string $type, string $source, ?string $old, ?string $new, string $notes, array $meta = []): void
    {
        if ($orderId === null) {
            return;
        }
        // Fase 3: event dikumpulkan dan ditulis massal oleh flushEvents()
        // setelah transaksi chunk commit — bukan satu INSERT per baris.
        $this->pendingEvents[] = [
            'sales_order_id' => $orderId,
            'import_file_id' => $fileId,
            'event_type' => $type,
            'source' => $source,
            'old_status' => $old,
            'new_status' => $new,
            'notes' => $notes,
            'occurred_at' => now()->toDateTimeString(),
            'partition_year' => (int) now()->format('Y'),
            'partition_month' => (int) now()->format('n'),
            'created_at' => now()->toDateTimeString(),
            'updated_at' => now()->toDateTimeString(),
        ];
    }

    /** Tulis seluruh event chunk yang tertunda secara massal (batch insert). */
    public function flushEvents(): void
    {
        if ($this->pendingEvents === []) {
            return;
        }
        $events = $this->pendingEvents;
        $this->pendingEvents = [];
        try {
            foreach (array_chunk($events, 500) as $batch) {
                DB::table('sales_order_events')->insert($batch);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
