<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesReturn;
use App\Services\Transaction\FinanceService;
use App\Support\ActivityLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Menghapus satu file import beserta data yang berasal darinya.
 *
 * Cakupan penghapusan (semua dalam satu transaksi database):
 * - Record import, staging, error, job, dan berkas fisik file.
 * - Pesanan yang dibuat oleh file ini dan hanya disentuh file ini
 *   (first_import_file_id = last_import_file_id = file) — dihapus beserta
 *   item, keuangan, dan event-nya (FK cascade).
 * - Item yang terakhir disentuh file ini pada pesanan yang bertahan dari
 *   file lain — dihapus; subtotal pesanan & keuangannya dihitung ulang.
 * - Return yang dibuat oleh file ini dan hanya disentuh file ini —
 *   dihapus beserta itemnya; keuangan pesanan terkait dihitung ulang.
 * - Event transaksi yang tercatat dari file ini.
 * - Untuk file pendukung (Cancel/Failed Delivery): status pesanan yang
 *   terakhir disentuh file ini dikembalikan ke status sebelumnya menurut
 *   event terakhir dari file ini, dan kolom khas jenis file tersebut
 *   dikosongkan.
 *
 * Data yang juga disentuh file lain setelah file ini tetap dipertahankan
 * semaksimal mungkin: pesanan bersama tidak dihapus, hanya item yang
 * terakhir disentuh file ini yang dibuang. Nilai field pesanan yang
 * diperbarui file ini pada pesanan bersama (mis. tracker/buyer dari
 * Order.all lain) tidak dikembalikan ke nilai sebelumnya karena nilai
 * lama sudah tertimpa.
 *
 * File yang masih berstatus queued/processing BOLEH dihapus: record dan
 * staging-nya dibuang tegas, sehingga job antrean yang tersisa akan
 * berhenti sendiri karena file tidak ditemukan lagi.
 *
 * Seluruh operasi diimplementasikan set-based (bulk): penghapusan per
 * batch, pengembalian status pendukung dengan satu query join + UPDATE
 * CASE, dan hitung ulang pesanan bertahan dengan agregat terkelompok +
 * `FinanceService::syncMany()` — bukan lagi query per pesanan, yang
 * membuat penghapusan file besar (puluhan ribu pesanan) sangat lambat.
 */
class ImportFileDeleter
{
    use ChunkedDeletes;

    public function __construct(private readonly FinanceService $finance) {}

    /**
     * @param  bool  $deletePhysical  false bila berkas fisik akan dihapus
     *                               pemanggil setelah transaksi luar commit
     *                               (dipakai ImportPeriodDeleter)
     */
    public function delete(ImportFile $file, bool $deletePhysical = true): void
    {
        $diskName = $file->storageDiskName();
        $storedPath = $file->stored_path;
        $id = $file->id;
        $name = $file->original_name;

        DB::transaction(function () use ($file): void {
            $this->deleteTransactionData($file);

            $this->deleteChunked('import_errors', fn ($q) => $q->where('import_file_id', $file->id));
            $this->deleteChunked('import_staging_rows', fn ($q) => $q->where('import_file_id', $file->id));
            $this->deleteChunked('import_jobs', fn ($q) => $q->where('import_file_id', $file->id));
            // Terakhir: FK nullOnDelete menormalkan sisa referensi ke file
            // ini (first/last_import_file_id) pada baris yang bertahan.
            $file->delete();
        });

        if ($deletePhysical && $storedPath) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($storedPath)) {
                $disk->delete($storedPath);
            }
        }

        ActivityLogger::log('data_change', 'Menghapus record import #'.$id.' ('.$name.') beserta data transaksi yang berasal darinya.', ImportFile::class, $id);
    }

    private function deleteTransactionData(ImportFile $file): void
    {
        /** @var array<int, true> $affected pesanan bertahan yang perlu hitung ulang */
        $affected = [];

        // Return yang hanya berasal dari file ini (dibuat & tidak disentuh file lain).
        $returnOrderIds = SalesReturn::query()
            ->where('first_import_file_id', $file->id)
            ->where('last_import_file_id', $file->id)
            ->whereNotNull('sales_order_id')
            ->pluck('sales_order_id');
        foreach ($returnOrderIds as $oid) {
            $affected[(int) $oid] = true;
        }
        $this->deleteChunked('sales_returns', fn ($q) => $q
            ->where('first_import_file_id', $file->id)
            ->where('last_import_file_id', $file->id));

        // Item yang terakhir disentuh file ini (termasuk pada pesanan bersama).
        $itemOrderIds = DB::table('sales_order_items')
            ->where('last_import_file_id', $file->id)
            ->distinct()
            ->pluck('sales_order_id');
        foreach ($itemOrderIds as $oid) {
            $affected[(int) $oid] = true;
        }
        $this->deleteChunked('sales_order_items', fn ($q) => $q->where('last_import_file_id', $file->id));

        // Pesanan eksklusif file ini (hanya untuk pengecualian pengembalian
        // status pendukung; penghapusannya sendiri memakai kondisinya langsung).
        $exclusiveIds = SalesOrder::query()
            ->where('first_import_file_id', $file->id)
            ->where('last_import_file_id', $file->id)
            ->pluck('id')
            ->map(fn ($v): int => (int) $v)
            ->all();

        // File pendukung hanya mengubah pesanan lama: kembalikan statusnya
        // menurut event terakhir dari file ini (sebelum event ikut dihapus).
        if ($file->file_type === 'cancel') {
            $affected += array_fill_keys($this->revertSupportingStatuses([$file->id], [], $exclusiveIds), true);
        } elseif ($file->file_type === 'failed_delivery') {
            $affected += array_fill_keys($this->revertSupportingStatuses([], [$file->id], $exclusiveIds), true);
        }

        // Event yang tercatat dari file ini tidak lagi relevan.
        $this->deleteChunked('sales_order_events', fn ($q) => $q->where('import_file_id', $file->id));

        // Hapus pesanan eksklusif beserta cascade item/keuangan/event.
        $this->deleteChunked('sales_orders', fn ($q) => $q
            ->where('first_import_file_id', $file->id)
            ->where('last_import_file_id', $file->id));

        foreach ($exclusiveIds as $exclusiveId) {
            unset($affected[$exclusiveId]);
        }

        // Pesanan bertahan yang terdampak: hitung ulang ringkasan + keuangan.
        $this->recomputeSurvivors(array_keys($affected));
    }

    /**
     * Kembalikan status pesanan yang terakhir disentuh file pendukung
     * (Cancel / Failed Delivery) menurut event terakhirnya dari file-file
     * tersebut, sekaligus mengosongkan kolom khas jenis filenya.
     *
     * Dipakai bersama oleh ImportFileDeleter (satu file) dan
     * ImportPeriodDeleter (seluruh file pendukung dalam satu periode).
     *
     * @param  array<int, int>  $cancelFileIds
     * @param  array<int, int>  $failedFileIds
     * @param  array<int, int>  $excludeOrderIds  pesanan yang akan dihapus (tidak ikut dikembalikan)
     * @return array<int, int> id pesanan yang statusnya dikembalikan
     */
    public function revertSupportingStatuses(array $cancelFileIds, array $failedFileIds, array $excludeOrderIds = []): array
    {
        $changed = [];

        foreach ([['cancel', $cancelFileIds], ['failed_delivery', $failedFileIds]] as [$fileType, $fileIds]) {
            if ($fileIds === []) {
                continue;
            }

            $reverts = $this->fetchStatusReverts($fileIds, $excludeOrderIds);
            if ($reverts === []) {
                continue;
            }

            $this->applyStatusReverts($reverts, $fileType);
            $changed = array_merge($changed, array_keys($reverts));
        }

        return $changed;
    }

    /**
     * Satu query untuk semua pesanan yang perlu dikembalikan statusnya:
     * event terakhir (id terbesar) dari file-file pendukung untuk pesanan
     * yang `new_status`-nya masih sama dengan status pesanan saat ini.
     *
     * @param  array<int, int>  $fileIds
     * @param  array<int, int>  $excludeOrderIds
     * @return array<int, string> id pesanan => status sebelumnya (old_status)
     */
    private function fetchStatusReverts(array $fileIds, array $excludeOrderIds): array
    {
        $idList = implode(',', array_map('intval', $fileIds));

        $rows = DB::table('sales_orders as o')
            ->select(['o.id as order_id', 'e.old_status as old_status'])
            ->join('sales_order_events as e', 'e.id', '=', DB::raw(
                "(SELECT MAX(e2.id) FROM sales_order_events e2
                  WHERE e2.sales_order_id = o.id
                    AND e2.import_file_id IN ({$idList})
                    AND e2.old_status IS NOT NULL)"
            ))
            ->whereIn('o.last_import_file_id', $fileIds)
            ->whereColumn('e.new_status', 'o.status')
            ->when($excludeOrderIds !== [], fn ($q) => $q->whereNotIn('o.id', $excludeOrderIds))
            ->get();

        $reverts = [];
        foreach ($rows as $row) {
            $reverts[(int) $row->order_id] = (string) $row->old_status;
        }

        return $reverts;
    }

    /**
     * Terapkan pengembalian status secara massal: satu UPDATE dengan
     * `CASE id WHEN ... THEN ...` per batch 500 pesanan.
     *
     * @param  array<int, string>  $reverts  id pesanan => old_status
     */
    private function applyStatusReverts(array $reverts, string $fileType): void
    {
        $nulls = $fileType === 'cancel'
            ? 'cancelled_at = NULL, cancel_reason = NULL, cancel_status = NULL'
            : 'failed_delivery_at = NULL, failed_delivery_status = NULL';

        foreach (array_chunk($reverts, 500, true) as $chunk) {
            $cases = [];
            $bindings = [];
            foreach ($chunk as $orderId => $oldStatus) {
                $cases[] = 'WHEN ? THEN ?';
                $bindings[] = $orderId;
                $bindings[] = $oldStatus;
            }
            $bindings[] = now()->toDateTimeString();
            foreach (array_keys($chunk) as $orderId) {
                $bindings[] = $orderId;
            }

            DB::update(
                'UPDATE sales_orders SET status = CASE id '.implode(' ', $cases).' END, '.$nulls.', updated_at = ?'
                .' WHERE id IN ('.implode(',', array_fill(0, count($chunk), '?')).')',
                $bindings
            );
        }
    }

    /**
     * Hitung ulang subtotal + jumlah produk dan keuangan seluruh pesanan
     * yang masih ada dari daftar id yang diberikan (pesanan yang sudah
     * terhapus dilewati). Agregat dibaca sekali per kelompok 1.000 id,
     * subtotal ditulis massal, keuangan lewat `FinanceService::syncMany()`.
     *
     * @param  array<int, int|string>  $orderIds
     */
    public function recomputeSurvivors(array $orderIds): void
    {
        $orderIds = array_values(array_unique(array_filter(
            array_map('intval', $orderIds),
            static fn (int $id): bool => $id > 0
        )));

        if ($orderIds === []) {
            return;
        }

        foreach (array_chunk($orderIds, 1000) as $chunkIds) {
            // Status & field keuangan dibaca segar dari database (sudah
            // termasuk perubahan pengembalian status pendukung di atas).
            $orders = SalesOrder::query()->whereIn('id', $chunkIds)->get();
            if ($orders->isEmpty()) {
                continue;
            }

            $ids = $orders->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $totals = DB::table('sales_order_items')
                ->whereIn('sales_order_id', $ids)
                ->selectRaw('sales_order_id, SUM(subtotal) as subtotal_sum, SUM(quantity) as quantity_sum')
                ->groupBy('sales_order_id')
                ->get();

            /** @var array<int, array{0: string, 1: string}> $byOrder */
            $byOrder = [];
            foreach ($totals as $total) {
                $byOrder[(int) $total->sales_order_id] = [
                    number_format((float) $total->subtotal_sum, 2, '.', ''),
                    number_format((float) $total->quantity_sum, 2, '.', ''),
                ];
            }
            foreach ($ids as $id) {
                $byOrder[$id] ??= ['0.00', '0.00'];
            }

            foreach (array_chunk($byOrder, 500, true) as $chunk) {
                $subtotalCases = [];
                $quantityCases = [];
                $bindings = [];
                foreach ($chunk as $orderId => [$subtotal, $quantity]) {
                    $subtotalCases[] = 'WHEN ? THEN ?';
                    $quantityCases[] = 'WHEN ? THEN ?';
                    $bindings[] = $orderId;
                    $bindings[] = $subtotal;
                }
                foreach ($chunk as $orderId => [$subtotal, $quantity]) {
                    $bindings[] = $orderId;
                    $bindings[] = $quantity;
                }
                $bindings[] = now()->toDateTimeString();
                foreach (array_keys($chunk) as $orderId) {
                    $bindings[] = $orderId;
                }

                DB::update(
                    'UPDATE sales_orders SET subtotal = CASE id '.implode(' ', $subtotalCases).' END,'
                    .' product_count = CASE id '.implode(' ', $quantityCases).' END, updated_at = ?'
                    .' WHERE id IN ('.implode(',', array_fill(0, count($chunk), '?')).')',
                    $bindings
                );
            }

            $this->finance->syncMany($orders->all());
        }
    }
}
