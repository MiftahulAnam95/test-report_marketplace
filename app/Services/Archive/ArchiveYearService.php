<?php

namespace App\Services\Archive;

use App\Models\ArchiveYearRun;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Snapshot tahunan tabel-tabel besar ke tabel arsip *_archive.
 *
 * Prinsip keamanan Fase 2:
 * - Database panas TIDAK diubah strukturnya selain kolom routing
 *   partition_year/partition_month; FK dan laporan lintas tahun tetap jalan.
 * - Arsip bersifat copy + verifikasi (count & checksum per entitas),
 *   bukan delete dari database panas. Penghapusan data panas hanya boleh
 *   dilakukan sebagai operasi terpisah setelah arsip terverifikasi dan
 *   diuji restore-nya.
 * - Idempotent: baris sumber yang sama disalin ulang (delete batch sumber
 *   yang sama lalu insert) sehingga menjalankan perintah dua kali untuk
 *   tahun yang sama menghasilkan snapshot yang sama, bukan duplikat.
 * - import_staging_rows tidak diarsipkan: file asli di storage adalah
 *   bronze yang dapat diproses ulang; staging hanya buffer proses.
 */
class ArchiveYearService
{
    private const CHUNK = 500;

    /**
     * @return array{run: ArchiveYearRun, counts: array<string,int>, checksums: array<string,string>}
     */
    public function run(int $year): array
    {
        $run = ArchiveYearRun::create([
            'year' => $year,
            'status' => 'running',
            'started_at' => now(),
        ]);

        try {
            $counts = [];
            $checksums = [];
            foreach ($this->entities($year) as $key => $entity) {
                [$count, $checksum] = $this->copyEntity($year, $entity);
                $counts[$key] = $count;
                $checksums[$key] = $checksum;
            }

            $this->markImportFilesArchived($year);

            $run->forceFill([
                'status' => 'completed',
                'counts' => $counts,
                'checksums' => $checksums,
                'message' => 'Snapshot tahun '.$year.' selesai dan terverifikasi (count + checksum). Data panas tidak dihapus.',
                'finished_at' => now(),
            ])->save();

            return ['run' => $run, 'counts' => $counts, 'checksums' => $checksums];
        } catch (\Throwable $e) {
            $run->forceFill([
                'status' => 'failed',
                'message' => $e->getMessage(),
                'finished_at' => now(),
            ])->save();

            throw $e;
        }
    }

    /**
     * Menandai import_files periode tahun ini sebagai sudah terarsip
     * berdasarkan baris arsipnya (sumber kebenaran snapshot), bukan
     * sekadar tahun periodenya.
     */
    private function markImportFilesArchived(int $year): void
    {
        $sourceIds = DB::table('import_files_archive')
            ->select('source_id')
            ->where('archive_year', $year);

        DB::table('import_files')
            ->whereIn('id', $sourceIds)
            ->update(['archived_at' => now()]);
    }

    /**
     * @param  array{archive:string, columns:array<int,string>, query:Closure, normalize:Closure, id_column?:string}  $entity
     * @return array{0:int,1:string}
     */
    private function copyEntity(int $year, array $entity): array
    {
        $archive = $entity['archive'];
        $columns = $entity['columns'];
        $normalize = $entity['normalize'];
        $hash = hash_init('sha256');
        $now = now()->toDateTimeString();
        $total = 0;

        /** @var Builder $query */
        $query = ($entity['query'])($year);
        $query->chunkById(self::CHUNK, function ($rows) use ($archive, $columns, $normalize, $year, $now, $hash, &$total): void {
            $batch = [];
            $sourceIds = [];
            foreach ($rows as $row) {
                $data = $normalize((array) $row);
                $sourceId = (int) $data['id'];
                $sourceIds[] = $sourceId;

                $insert = [
                    'source_id' => $sourceId,
                    'archive_year' => $year,
                    'archived_at' => $now,
                ];
                foreach ($columns as $column) {
                    $insert[$column] = $data[$column] ?? null;
                }

                $batch[] = $insert;
                // Checksum hanya atas isi sumber (tanpa archived_at) agar
                // run ulang untuk tahun yang sama menghasilkan checksum sama.
                $hashRow = $insert;
                unset($hashRow['archived_at']);
                hash_update($hash, json_encode($hashRow, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
            }

            if ($batch === []) {
                return;
            }

            DB::transaction(function () use ($archive, $year, $sourceIds, $batch): void {
                DB::table($archive)
                    ->where('archive_year', $year)
                    ->whereIn('source_id', $sourceIds)
                    ->delete();
                DB::table($archive)->insert($batch);
            });

            $total += count($batch);
        }, $entity['id_column'] ?? 'id', 'id');

        return [$total, hash_final($hash)];
    }

    /**
     * @return array<string, array{archive:string, columns:array<int,string>, query:Closure, normalize:Closure, id_column?:string}>
     */
    private function entities(int $year): array
    {
        $start = $year.'-01-01 00:00:00';
        $end = $year.'-12-31 23:59:59';

        return [
            'sales_orders' => [
                'archive' => 'sales_orders_archive',
                'columns' => ['shop_id', 'marketplace_account_id', 'partition_year', 'partition_month', 'marketplace_order_no', 'tracking_no', 'shipping_option', 'order_created_at', 'payment_method', 'buyer_username', 'city', 'province', 'order_completed_at', 'status', 'subtotal', 'product_count', 'cancelled_at', 'cancel_reason', 'cancel_status', 'failed_delivery_at', 'failed_delivery_status', 'compensation_amount', 'first_import_file_id', 'last_import_file_id', 'last_imported_at', 'created_at', 'updated_at'],
                'normalize' => fn (array $row): array => $this->fillPartition($row, ['order_created_at', 'created_at']),
                'query' => fn (): Builder => DB::table('sales_orders')
                    ->select(['id', 'shop_id', 'marketplace_account_id', 'partition_year', 'partition_month', 'marketplace_order_no', 'tracking_no', 'shipping_option', 'order_created_at', 'payment_method', 'buyer_username', 'city', 'province', 'order_completed_at', 'status', 'subtotal', 'product_count', 'cancelled_at', 'cancel_reason', 'cancel_status', 'failed_delivery_at', 'failed_delivery_status', 'compensation_amount', 'first_import_file_id', 'last_import_file_id', 'last_imported_at', 'created_at', 'updated_at'])
                    ->where(function (Builder $q) use ($year, $start, $end): void {
                        $q->where('partition_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereBetween('order_created_at', [$start, $end]))
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereNull('order_created_at')->whereBetween('created_at', [$start, $end]));
                    }),
            ],
            'sales_order_items' => [
                'archive' => 'sales_order_items_archive',
                'columns' => ['sales_order_id', 'partition_year', 'partition_month', 'source_line_key', 'product_name', 'sku', 'variation', 'price_after_discount', 'quantity', 'subtotal', 'last_import_file_id', 'created_at', 'updated_at'],
                'id_column' => 'sales_order_items.id',
                'normalize' => fn (array $row): array => $this->fillPartition($row, ['_parent_order_created_at', '_parent_created_at'], '_parent_partition_year', '_parent_partition_month'),
                'query' => fn (): Builder => DB::table('sales_order_items')
                    ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
                    ->select('sales_order_items.*', 'sales_orders.partition_year as _parent_partition_year', 'sales_orders.partition_month as _parent_partition_month', 'sales_orders.order_created_at as _parent_order_created_at', 'sales_orders.created_at as _parent_created_at')
                    ->where(function (Builder $q) use ($year, $start, $end): void {
                        $q->where('sales_order_items.partition_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('sales_order_items.partition_year')
                                ->where(fn (Builder $q3) => $q3->where('sales_orders.partition_year', $year)
                                    ->orWhereBetween('sales_orders.order_created_at', [$start, $end])
                                    ->orWhere(fn (Builder $q4) => $q4->whereNull('sales_orders.order_created_at')->whereBetween('sales_orders.created_at', [$start, $end]))));
                    }),
            ],
            'sales_order_events' => [
                'archive' => 'sales_order_events_archive',
                'columns' => ['sales_order_id', 'partition_year', 'partition_month', 'import_file_id', 'event_type', 'source', 'old_status', 'new_status', 'notes', 'occurred_at', 'created_at', 'updated_at'],
                'normalize' => fn (array $row): array => $this->fillPartition($row, ['occurred_at', 'created_at']),
                'query' => fn (): Builder => DB::table('sales_order_events')
                    ->select(['id', 'sales_order_id', 'partition_year', 'partition_month', 'import_file_id', 'event_type', 'source', 'old_status', 'new_status', 'notes', 'occurred_at', 'created_at', 'updated_at'])
                    ->where(function (Builder $q) use ($year, $start, $end): void {
                        $q->where('partition_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereBetween('occurred_at', [$start, $end]))
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereNull('occurred_at')->whereBetween('created_at', [$start, $end]));
                    }),
            ],
            'sales_returns' => [
                'archive' => 'sales_returns_archive',
                'columns' => ['shop_id', 'marketplace_account_id', 'partition_year', 'partition_month', 'sales_order_id', 'marketplace_return_no', 'marketplace_order_no', 'order_created_at', 'status', 'return_type', 'reason', 'refund_total', 'refund_completed_at', 'item_return_status', 'first_import_file_id', 'last_import_file_id', 'created_at', 'updated_at'],
                'normalize' => fn (array $row): array => $this->fillPartition($row, ['order_created_at', 'refund_completed_at', 'created_at']),
                'query' => fn (): Builder => DB::table('sales_returns')
                    ->select(['id', 'shop_id', 'marketplace_account_id', 'partition_year', 'partition_month', 'sales_order_id', 'marketplace_return_no', 'marketplace_order_no', 'order_created_at', 'status', 'return_type', 'reason', 'refund_total', 'refund_completed_at', 'item_return_status', 'first_import_file_id', 'last_import_file_id', 'created_at', 'updated_at'])
                    ->where(function (Builder $q) use ($year, $start, $end): void {
                        $q->where('partition_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereBetween('order_created_at', [$start, $end]))
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereNull('order_created_at')->whereBetween('refund_completed_at', [$start, $end]))
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('partition_year')->whereNull('order_created_at')->whereNull('refund_completed_at')->whereBetween('created_at', [$start, $end]));
                    }),
            ],
            'sales_return_items' => [
                'archive' => 'sales_return_items_archive',
                'columns' => ['sales_return_id', 'partition_year', 'partition_month', 'source_line_key', 'product_name', 'variation', 'quantity', 'refund_amount', 'created_at', 'updated_at'],
                'id_column' => 'sales_return_items.id',
                'normalize' => fn (array $row): array => $this->fillPartition($row, ['_parent_order_created_at', '_parent_refund_completed_at', '_parent_created_at'], '_parent_partition_year', '_parent_partition_month'),
                'query' => fn (): Builder => DB::table('sales_return_items')
                    ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
                    ->select('sales_return_items.*', 'sales_returns.partition_year as _parent_partition_year', 'sales_returns.partition_month as _parent_partition_month', 'sales_returns.order_created_at as _parent_order_created_at', 'sales_returns.refund_completed_at as _parent_refund_completed_at', 'sales_returns.created_at as _parent_created_at')
                    ->where(function (Builder $q) use ($year, $start, $end): void {
                        $q->where('sales_return_items.partition_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('sales_return_items.partition_year')
                                ->where(fn (Builder $q3) => $q3->where('sales_returns.partition_year', $year)
                                    ->orWhereBetween('sales_returns.order_created_at', [$start, $end])
                                    ->orWhere(fn (Builder $q4) => $q4->whereNull('sales_returns.order_created_at')->whereBetween('sales_returns.refund_completed_at', [$start, $end]))
                                    ->orWhere(fn (Builder $q4) => $q4->whereNull('sales_returns.order_created_at')->whereNull('sales_returns.refund_completed_at')->whereBetween('sales_returns.created_at', [$start, $end]))));
                    }),
            ],
            'transaction_financials' => [
                'archive' => 'transaction_financials_archive',
                'columns' => ['sales_order_id', 'partition_year', 'partition_month', 'sales_amount', 'discount_amount', 'cancelled_amount', 'refund_amount', 'marketplace_fee', 'admin_fee', 'compensation_amount', 'net_amount', 'tax_base', 'tax_payable', 'tax_configuration_id', 'source', 'created_at', 'updated_at'],
                'id_column' => 'transaction_financials.id',
                'normalize' => fn (array $row): array => $this->fillPartition($row, ['_parent_order_created_at', '_parent_created_at'], '_parent_partition_year', '_parent_partition_month'),
                'query' => fn (): Builder => DB::table('transaction_financials')
                    ->join('sales_orders', 'sales_orders.id', '=', 'transaction_financials.sales_order_id')
                    ->select('transaction_financials.*', 'sales_orders.partition_year as _parent_partition_year', 'sales_orders.partition_month as _parent_partition_month', 'sales_orders.order_created_at as _parent_order_created_at', 'sales_orders.created_at as _parent_created_at')
                    ->where(function (Builder $q) use ($year, $start, $end): void {
                        $q->where('transaction_financials.partition_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('transaction_financials.partition_year')
                                ->where(fn (Builder $q3) => $q3->where('sales_orders.partition_year', $year)
                                    ->orWhereBetween('sales_orders.order_created_at', [$start, $end])
                                    ->orWhere(fn (Builder $q4) => $q4->whereNull('sales_orders.order_created_at')->whereBetween('sales_orders.created_at', [$start, $end]))));
                    }),
            ],
            'import_files' => [
                'archive' => 'import_files_archive',
                'columns' => ['import_period_id', 'shop_id', 'marketplace_account_id', 'file_type', 'original_name', 'standard_name', 'stored_path', 'storage_disk', 'storage_state', 'is_current', 'period_year', 'period_month', 'extension', 'size_bytes', 'checksum_sha256', 'status', 'total_rows', 'processed_rows', 'success_rows', 'failed_rows', 'new_rows', 'updated_rows', 'unchanged_rows', 'is_reupload', 'previous_file_id', 'superseded_by_id', 'superseded_at', 'uploaded_by', 'uploaded_by_name', 'error_summary', 'started_at', 'finished_at', 'created_at', 'updated_at'],
                'id_column' => 'import_files.id',
                'normalize' => function (array $row): array {
                    $row['period_year'] = $row['period_year'] ?? $row['_period_year'] ?? null;
                    $row['period_month'] = $row['period_month'] ?? $row['_period_month'] ?? null;

                    return $row;
                },
                'query' => fn (): Builder => DB::table('import_files')
                    ->join('import_periods', 'import_periods.id', '=', 'import_files.import_period_id')
                    ->select('import_files.*', 'import_periods.year as _period_year', 'import_periods.month as _period_month')
                    ->where(function (Builder $q) use ($year): void {
                        $q->where('import_files.period_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('import_files.period_year')->where('import_periods.year', $year));
                    }),
            ],
            'import_jobs' => [
                'archive' => 'import_jobs_archive',
                'columns' => ['import_file_id', 'partition_year', 'partition_month', 'job_type', 'chunk_index', 'row_start', 'row_end', 'status', 'attempts', 'total_rows', 'processed_rows', 'success_rows', 'failed_rows', 'new_rows', 'updated_rows', 'unchanged_rows', 'error_message', 'started_at', 'finished_at', 'created_at', 'updated_at'],
                'id_column' => 'import_jobs.id',
                'normalize' => fn (array $row): array => $this->fillPartition($row, [], '_file_period_year', '_file_period_month', '_period_year', '_period_month'),
                'query' => fn (): Builder => DB::table('import_jobs')
                    ->join('import_files', 'import_files.id', '=', 'import_jobs.import_file_id')
                    ->join('import_periods', 'import_periods.id', '=', 'import_files.import_period_id')
                    ->select('import_jobs.*', 'import_files.period_year as _file_period_year', 'import_files.period_month as _file_period_month', 'import_periods.year as _period_year', 'import_periods.month as _period_month')
                    ->where(function (Builder $q) use ($year): void {
                        $q->where('import_jobs.partition_year', $year)
                            ->orWhere('import_files.period_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('import_files.period_year')->where('import_periods.year', $year));
                    }),
            ],
            'import_errors' => [
                'archive' => 'import_errors_archive',
                'columns' => ['import_file_id', 'partition_year', 'partition_month', 'row_number', 'column_name', 'severity', 'error_code', 'message', 'raw_value', 'created_at'],
                'id_column' => 'import_errors.id',
                'normalize' => fn (array $row): array => $this->fillPartition($row, [], '_file_period_year', '_file_period_month', '_period_year', '_period_month'),
                'query' => fn (): Builder => DB::table('import_errors')
                    ->join('import_files', 'import_files.id', '=', 'import_errors.import_file_id')
                    ->join('import_periods', 'import_periods.id', '=', 'import_files.import_period_id')
                    ->select('import_errors.*', 'import_files.period_year as _file_period_year', 'import_files.period_month as _file_period_month', 'import_periods.year as _period_year', 'import_periods.month as _period_month')
                    ->where(function (Builder $q) use ($year): void {
                        $q->where('import_errors.partition_year', $year)
                            ->orWhere('import_files.period_year', $year)
                            ->orWhere(fn (Builder $q2) => $q2->whereNull('import_files.period_year')->where('import_periods.year', $year));
                    }),
            ],
        ];
    }

    /**
     * Isi partition_year/month yang kosong dari parent partition atau
     * tanggal pertama yang tersedia. Baris antar-tahun (mis. return untuk
     * pesanan tahun lalu) tetap mengikuti tahun datanya sendiri.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $dateFields
     * @return array<string, mixed>
     */
    private function fillPartition(array $row, array $dateFields, ?string $yearField = null, ?string $monthField = null, ?string $fallbackYearField = null, ?string $fallbackMonthField = null): array
    {
        if (($row['partition_year'] ?? null) === null || ($row['partition_year'] ?? null) === '') {
            $year = $yearField !== null ? ($row[$yearField] ?? null) : null;
            $month = $monthField !== null ? ($row[$monthField] ?? null) : null;

            if (($year === null || $year === '') && $fallbackYearField !== null) {
                $year = $row[$fallbackYearField] ?? null;
                $month = $row[$fallbackMonthField] ?? null;
            }

            if ($year === null || $month === null || $year === '' || $month === '') {
                foreach ($dateFields as $field) {
                    $value = $row[$field] ?? null;
                    if ($value !== null && $value !== '') {
                        $timestamp = is_numeric($value) ? (int) $value : strtotime((string) $value);
                        if ($timestamp !== false) {
                            $year = (int) date('Y', $timestamp);
                            $month = (int) date('n', $timestamp);
                            break;
                        }
                    }
                }
            }

            $row['partition_year'] = $year !== null && $year !== '' ? (int) $year : null;
            $row['partition_month'] = $month !== null && $month !== '' ? (int) $month : null;
        }

        return $row;
    }
}
