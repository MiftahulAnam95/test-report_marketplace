<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesReturn;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Menghapus satu periode penuh untuk satu toko + satu akun marketplace:
 * semua file pada periode tersebut (semua jenis: Order All, Cancel,
 * Failed Delivery, Return) beserta data transaksinya.
 *
 * Periode pada tampilan Rekap adalah bulan dari Waktu Pesanan Dibuat,
 * jadi setelah semua file periode terhapus, pesanan dan return yang
 * partition_year/partition_month-nya sama dengan periode ikut disapu —
 * termasuk yang sempat disentuh file pendukung periode yang sama atau
 * file periode lain. Inilah yang membuat "hapus 1 periode" benar-benar
 * bersih, bukan hanya file yang diklik.
 *
 * Implementasi: seluruh langkah dilakukan set-based untuk periode
 * sebagai satu kesatuan (penghapusan per batch atas daftar id file
 * periode, pengembalian status file pendukung secara massal, sapuan
 * partition, lalu hitung ulang pesanan bertahan lewat
 * `ImportFileDeleter::recomputeSurvivors()`). Cara lama — memanggil
 * deleter per file yang di dalamnya berputar per pesanan — membuat
 * hapus periode berisikan puluhan ribu query dan terasa sangat lama.
 */
class ImportPeriodDeleter
{
    use ChunkedDeletes;

    public function __construct(private readonly ImportFileDeleter $fileDeleter) {}

    /**
     * @return array{files:int, orders:int, returns:int}
     */
    public function deleteForFile(ImportFile $file): array
    {
        $period = $file->period;
        $year = (int) ($file->period_year ?? $period?->year ?? now()->year);
        $month = (int) ($file->period_month ?? $period?->month ?? now()->month);
        $periodStart = $period?->period_start !== null
            ? CarbonImmutable::parse($period->period_start)->startOfDay()
            : CarbonImmutable::create($year, $month, 1)->startOfDay();
        $periodEnd = $period?->period_end !== null
            ? CarbonImmutable::parse($period->period_end)->endOfDay()
            : $periodStart->endOfMonth()->endOfDay();

        $scopeFiles = ImportFile::query()
            ->where('shop_id', $file->shop_id)
            ->where('marketplace_account_id', $file->marketplace_account_id)
            ->where('import_period_id', $file->import_period_id)
            ->orderBy('id')
            ->get();

        $scopeIds = $scopeFiles->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $cancelIds = $scopeFiles->where('file_type', 'cancel')->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $failedIds = $scopeFiles->where('file_type', 'failed_delivery')->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $counts = ['files' => $scopeFiles->count(), 'orders' => 0, 'returns' => 0];
        $physical = []; // [disk, path] yang dihapus setelah commit
        foreach ($scopeFiles as $scopeFile) {
            if ($scopeFile->stored_path) {
                $physical[] = [$scopeFile->storageDiskName(), $scopeFile->stored_path];
            }
        }

        // Sapuan partition: return bulan periode (termasuk return yang
        // file asalnya periode lain tetapi pesanannya masuk periode ini).
        $returnSweep = function ($q) use ($file, $year, $month, $periodStart, $periodEnd) {
            return $q->where('shop_id', $file->shop_id)
                ->where('marketplace_account_id', $file->marketplace_account_id)
                ->where(function ($w) use ($year, $month, $periodStart, $periodEnd): void {
                    $w->where(fn ($q2) => $q2->where('partition_year', $year)->where('partition_month', $month))
                        ->orWhere(fn ($q2) => $q2->whereNull('partition_year')
                            ->where(fn ($q3) => $q3->whereBetween('order_created_at', [$periodStart, $periodEnd])
                                ->orWhere(fn ($q4) => $q4->whereNull('order_created_at')->whereBetween('refund_completed_at', [$periodStart, $periodEnd]))));
                });
        };

        // Sapuan partition: pesanan bulan periode beserta cascade-nya
        // (item, keuangan transaksi, event).
        $orderSweep = function ($q) use ($file, $year, $month, $periodStart, $periodEnd) {
            return $q->where('shop_id', $file->shop_id)
                ->where('marketplace_account_id', $file->marketplace_account_id)
                ->where(function ($w) use ($year, $month, $periodStart, $periodEnd): void {
                    $w->where(fn ($q2) => $q2->where('partition_year', $year)->where('partition_month', $month))
                        ->orWhere(fn ($q2) => $q2->whereNull('partition_year')
                            ->whereBetween('order_created_at', [$periodStart, $periodEnd]));
                });
        };

        DB::transaction(function () use ($scopeFiles, $scopeIds, $cancelIds, $failedIds, $file, $returnSweep, $orderSweep, &$counts): void {
            /** @var array<int, true> $affected pesanan yang perlu dihitung ulang bila bertahan */
            $affected = [];

            // Pesanan bertahan yang terhubung ke return partition periode
            // (termasuk return dari file periode lain) — keuangan dihitung ulang.
            $linkedQuery = SalesReturn::query()->whereNotNull('sales_order_id');
            $returnSweep($linkedQuery);
            $linkedOrderIds = $linkedQuery->pluck('sales_order_id');
            foreach ($linkedOrderIds as $oid) {
                $affected[(int) $oid] = true;
            }

            // Return yang hanya berasal dari file-file periode ini.
            $exclusiveReturnOrderIds = SalesReturn::query()
                ->whereIn('first_import_file_id', $scopeIds)
                ->whereIn('last_import_file_id', $scopeIds)
                ->whereColumn('first_import_file_id', 'last_import_file_id')
                ->whereNotNull('sales_order_id')
                ->pluck('sales_order_id');
            foreach ($exclusiveReturnOrderIds as $oid) {
                $affected[(int) $oid] = true;
            }
            $this->deleteChunked('sales_returns', fn ($q) => $q
                ->whereIn('first_import_file_id', $scopeIds)
                ->whereIn('last_import_file_id', $scopeIds)
                ->whereColumn('first_import_file_id', 'last_import_file_id'));

            // Item yang terakhir disentuh file-file periode ini (termasuk
            // pada pesanan bersama yang bertahan dari periode lain).
            $itemOrderIds = DB::table('sales_order_items')
                ->whereIn('last_import_file_id', $scopeIds)
                ->distinct()
                ->pluck('sales_order_id');
            foreach ($itemOrderIds as $oid) {
                $affected[(int) $oid] = true;
            }
            $this->deleteChunked('sales_order_items', fn ($q) => $q->whereIn('last_import_file_id', $scopeIds));

            // Pesanan eksklusif file-file periode ini (hanya untuk
            // pengecualian pengembalian status pendukung).
            $exclusiveOrderIds = SalesOrder::query()
                ->whereIn('first_import_file_id', $scopeIds)
                ->whereIn('last_import_file_id', $scopeIds)
                ->whereColumn('first_import_file_id', 'last_import_file_id')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            // File pendukung periode: kembalikan status pesanan yang
            // terakhir disentuhnya (sebelum event periode ikut dihapus).
            foreach ($this->fileDeleter->revertSupportingStatuses($cancelIds, $failedIds, $exclusiveOrderIds) as $oid) {
                $affected[$oid] = true;
            }

            // Event yang tercatat dari file-file periode ini.
            $this->deleteChunked('sales_order_events', fn ($q) => $q->whereIn('import_file_id', $scopeIds));

            // Pesanan eksklusif file-file periode ini (cascade item/keuangan/event).
            $this->deleteChunked('sales_orders', fn ($q) => $q
                ->whereIn('first_import_file_id', $scopeIds)
                ->whereIn('last_import_file_id', $scopeIds)
                ->whereColumn('first_import_file_id', 'last_import_file_id'));

            // Sapu return & pesanan berdasarkan partition periode.
            // (Jumlah inilah yang dilaporkan pada pesan hasil hapus.)
            $counts['returns'] = $this->deleteChunked('sales_returns', $returnSweep);
            $counts['orders'] = $this->deleteChunked('sales_orders', $orderSweep);

            // Record import periode: staging, error, job.
            $this->deleteChunked('import_staging_rows', fn ($q) => $q->whereIn('import_file_id', $scopeIds));
            $this->deleteChunked('import_errors', fn ($q) => $q->whereIn('import_file_id', $scopeIds));
            $this->deleteChunked('import_jobs', fn ($q) => $q->whereIn('import_file_id', $scopeIds));

            // Terakhir: file periode dihapus (FK nullOnDelete menormalkan
            // sisa referensi first/last_import_file_id pada baris yang bertahan).
            DB::table('import_files')->whereIn('id', $scopeIds)->delete();

            foreach ($scopeFiles as $scopeFile) {
                ActivityLogger::log('data_change', 'Menghapus record import #'.$scopeFile->id.' ('.$scopeFile->original_name.') beserta data transaksi yang berasal darinya.', ImportFile::class, $scopeFile->id);
            }

            // Pesanan bertahan yang terdampak: hitung ulang ringkasan + keuangan.
            $this->fileDeleter->recomputeSurvivors(array_keys($affected));
        });

        foreach ($physical as [$diskName, $path]) {
            $disk = Storage::disk($diskName);
            if ($disk->exists($path)) {
                $disk->delete($path);
            }
        }

        return $counts;
    }
}
