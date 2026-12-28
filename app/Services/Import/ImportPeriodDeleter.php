<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesReturn;
use App\Services\Transaction\FinanceService;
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
 */
class ImportPeriodDeleter
{
    public function __construct(
        private readonly ImportFileDeleter $fileDeleter,
        private readonly FinanceService $finance,
    ) {}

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

        $counts = ['files' => 0, 'orders' => 0, 'returns' => 0];
        $physical = []; // [disk, path] yang dihapus setelah commit

        DB::transaction(function () use ($scopeFiles, $file, $year, $month, $periodStart, $periodEnd, &$counts, &$physical): void {
            foreach ($scopeFiles as $scopeFile) {
                if ($scopeFile->stored_path) {
                    $physical[] = [$scopeFile->storageDiskName(), $scopeFile->stored_path];
                }
                // Hapus per file (termasuk data transaksinya) tanpa berkas
                // fisik dulu — berkas dibuang setelah seluruh periode commit.
                $this->fileDeleter->delete($scopeFile, deletePhysical: false);
                $counts['files']++;
            }

            // Sapu return berdasarkan partition periode (termasuk return yang
            // file asalnya periode lain tetapi pesanannya masuk periode ini).
            $linkedOrderIds = SalesReturn::query()
                ->where('shop_id', $file->shop_id)
                ->where('marketplace_account_id', $file->marketplace_account_id)
                ->where(function ($q) use ($year, $month, $periodStart, $periodEnd): void {
                    $q->where(fn ($q2) => $q2->where('partition_year', $year)->where('partition_month', $month))
                        ->orWhere(fn ($q2) => $q2->whereNull('partition_year')
                            ->where(fn ($q3) => $q3->whereBetween('order_created_at', [$periodStart, $periodEnd])
                                ->orWhere(fn ($q4) => $q4->whereNull('order_created_at')->whereBetween('refund_completed_at', [$periodStart, $periodEnd]))));
                })
                ->whereNotNull('sales_order_id')
                ->pluck('sales_order_id');

            $counts['returns'] = SalesReturn::query()
                ->where('shop_id', $file->shop_id)
                ->where('marketplace_account_id', $file->marketplace_account_id)
                ->where(function ($q) use ($year, $month, $periodStart, $periodEnd): void {
                    $q->where(fn ($q2) => $q2->where('partition_year', $year)->where('partition_month', $month))
                        ->orWhere(fn ($q2) => $q2->whereNull('partition_year')
                            ->where(fn ($q3) => $q3->whereBetween('order_created_at', [$periodStart, $periodEnd])
                                ->orWhere(fn ($q4) => $q4->whereNull('order_created_at')->whereBetween('refund_completed_at', [$periodStart, $periodEnd]))));
                })
                ->delete();

            // Sapu pesanan berdasarkan partition periode beserta cascade-nya
            // (item, keuangan transaksi, event).
            $counts['orders'] = SalesOrder::query()
                ->where('shop_id', $file->shop_id)
                ->where('marketplace_account_id', $file->marketplace_account_id)
                ->where(function ($q) use ($year, $month, $periodStart, $periodEnd): void {
                    $q->where(fn ($q2) => $q2->where('partition_year', $year)->where('partition_month', $month))
                        ->orWhere(fn ($q2) => $q2->whereNull('partition_year')
                            ->whereBetween('order_created_at', [$periodStart, $periodEnd]));
                })
                ->delete();

            // Pesanan bertahan yang sempat terhubung ke return yang disapu
            // (partition berbeda) — keuangan dihitung ulang.
            foreach ($linkedOrderIds->unique() as $orderId) {
                $order = SalesOrder::query()->find($orderId);
                if ($order !== null) {
                    $this->finance->sync($order);
                }
            }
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
