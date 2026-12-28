<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesOrderEvent;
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
 */
class ImportFileDeleter
{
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

            $file->errors()->delete();
            $file->stagingRows()->delete();
            $file->jobs()->delete();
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
        SalesReturn::query()
            ->where('first_import_file_id', $file->id)
            ->where('last_import_file_id', $file->id)
            ->delete();

        // Item yang terakhir disentuh file ini (termasuk pada pesanan bersama).
        $itemOrderIds = DB::table('sales_order_items')
            ->where('last_import_file_id', $file->id)
            ->distinct()
            ->pluck('sales_order_id');
        foreach ($itemOrderIds as $oid) {
            $affected[(int) $oid] = true;
        }
        DB::table('sales_order_items')->where('last_import_file_id', $file->id)->delete();

        // Pesanan eksklusif file ini.
        $exclusiveIds = SalesOrder::query()
            ->where('first_import_file_id', $file->id)
            ->where('last_import_file_id', $file->id)
            ->pluck('id');

        // File pendukung hanya mengubah pesanan lama: kembalikan statusnya
        // menurut event terakhir dari file ini (sebelum event ikut dihapus).
        if (in_array($file->file_type, ['cancel', 'failed_delivery'], true)) {
            $this->revertSupportingFileChanges($file, $exclusiveIds->all(), $affected);
        }

        // Event yang tercatat dari file ini tidak lagi relevan.
        DB::table('sales_order_events')->where('import_file_id', $file->id)->delete();

        // Hapus pesanan eksklusif beserta cascade item/keuangan/event.
        if ($exclusiveIds->isNotEmpty()) {
            SalesOrder::query()->whereIn('id', $exclusiveIds)->delete();
        }

        // Pesanan bertahan yang terdampak: hitung ulang ringkasan + keuangan.
        foreach (array_keys($affected) as $orderId) {
            $order = SalesOrder::query()->find($orderId);
            if ($order === null) {
                continue; // termasuk pesanan eksklusif yang baru dihapus
            }
            $order->subtotal = number_format((float) DB::table('sales_order_items')->where('sales_order_id', $orderId)->sum('subtotal'), 2, '.', '');
            $order->product_count = number_format((float) DB::table('sales_order_items')->where('sales_order_id', $orderId)->sum('quantity'), 2, '.', '');
            $order->save();
            $this->finance->sync($order);
        }
    }

    /**
     * @param  array<int, int>  $exclusiveIds
     * @param  array<int, true>  $affected  diisi pesanan yang statusnya dikembalikan
     */
    private function revertSupportingFileChanges(ImportFile $file, array $exclusiveIds, array &$affected): void
    {
        $orders = SalesOrder::query()
            ->where('last_import_file_id', $file->id)
            ->when($exclusiveIds !== [], fn ($q) => $q->whereNotIn('id', $exclusiveIds))
            ->get();

        foreach ($orders as $order) {
            $event = SalesOrderEvent::query()
                ->where('sales_order_id', $order->id)
                ->where('import_file_id', $file->id)
                ->whereNotNull('old_status')
                ->where('new_status', $order->status)
                ->latest('id')
                ->first();
            if ($event === null) {
                continue;
            }

            $order->status = $event->old_status;
            if ($file->file_type === 'cancel') {
                $order->cancelled_at = null;
                $order->cancel_reason = null;
                $order->cancel_status = null;
            } else {
                $order->failed_delivery_at = null;
                $order->failed_delivery_status = null;
                // compensation_amount sengaja dibiarkan: nilai sebelumnya
                // tidak tercatat cukup untuk membedakannya dari file lain.
            }
            $order->save();
            $affected[(int) $order->id] = true;
        }
    }
}
