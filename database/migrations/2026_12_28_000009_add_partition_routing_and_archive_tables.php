<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 2 pemisahan data:
 *
 * 1. Kolom routing partition_year/partition_month pada tabel-tabel besar
 *    agar seleksi per bulan/tahun dapat dilakukan tanpa scan seluruh tabel
 *    dan agar snapshot tahunan dapat dipilih secara deterministik.
 * 2. Tabel arsip terpisah per entitas + registry archive_year_runs.
 *    Tabel arsip berada di database yang sama pada fase ini (database panas
 *    tetap utuh agar FK dan laporan lintas tahun tidak putus), tetapi):
 *    - tidak memiliki FK ke tabel panas;
 *    - setiap baris membawa archive_year + source_id;
 *    - dapat dipindah per tahun ke database arsip tersendiri nanti.
 * 3. import_files.archived_at menandai periode yang snapshot DB-nya
 *    sudah terverifikasi oleh imports:archive-year.
 *
 * import_staging_rows sengaja tidak diarsipkan: file asli di object/local
 * storage adalah bronze yang dapat diproses ulang, sedangkan staging hanya
 * buffer proses yang besar dan sementara.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'sales_orders',
            'sales_order_items',
            'sales_order_events',
            'sales_returns',
            'sales_return_items',
            'transaction_financials',
            'import_jobs',
            'import_staging_rows',
            'import_errors',
        ] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table): void {
                $t->unsignedSmallInteger('partition_year')->nullable();
                $t->unsignedTinyInteger('partition_month')->nullable();
                $t->index(['partition_year', 'partition_month'], $table.'_partition_idx');
            });
        }

        Schema::table('import_files', function (Blueprint $t): void {
            $t->timestamp('archived_at')->nullable()->after('finished_at');
            $t->index(['period_year', 'archived_at'], 'import_files_archive_idx');
        });

        $this->createArchiveTables();
        $this->backfillPartitionColumns();
    }

    public function down(): void
    {
        foreach ([
            'sales_orders_archive',
            'sales_order_items_archive',
            'sales_order_events_archive',
            'sales_returns_archive',
            'sales_return_items_archive',
            'transaction_financials_archive',
            'import_files_archive',
            'import_jobs_archive',
            'import_errors_archive',
            'archive_year_runs',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('import_files', function (Blueprint $t): void {
            $t->dropIndex('import_files_archive_idx');
            $t->dropColumn('archived_at');
        });

        foreach ([
            'sales_orders',
            'sales_order_items',
            'sales_order_events',
            'sales_returns',
            'sales_return_items',
            'transaction_financials',
            'import_jobs',
            'import_staging_rows',
            'import_errors',
        ] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table): void {
                $t->dropIndex($table.'_partition_idx');
                $t->dropColumn(['partition_year', 'partition_month']);
            });
        }
    }

    private function createArchiveTables(): void
    {
        Schema::create('archive_year_runs', function (Blueprint $t): void {
            $t->id();
            $t->unsignedSmallInteger('year')->index('archive_runs_year_idx');
            $t->string('status', 16)->default('running'); // running|completed|failed
            $t->json('counts')->nullable();
            $t->json('checksums')->nullable();
            $t->text('message')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        $this->createArchiveTable('sales_orders_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('marketplace_account_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->string('marketplace_order_no', 64);
            $t->string('tracking_no', 64)->nullable();
            $t->string('shipping_option', 150)->nullable();
            $t->dateTime('order_created_at')->nullable();
            $t->string('payment_method', 100)->nullable();
            $t->string('buyer_username', 100)->nullable();
            $t->string('city', 100)->nullable();
            $t->string('province', 100)->nullable();
            $t->dateTime('order_completed_at')->nullable();
            $t->string('status', 20)->default('unknown');
            $t->decimal('subtotal', 18, 2)->default(0);
            $t->decimal('product_count', 14, 2)->default(0);
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->string('cancel_status', 100)->nullable();
            $t->dateTime('failed_delivery_at')->nullable();
            $t->string('failed_delivery_status', 150)->nullable();
            $t->decimal('compensation_amount', 18, 2)->default(0);
            $t->unsignedBigInteger('first_import_file_id')->nullable();
            $t->unsignedBigInteger('last_import_file_id')->nullable();
            $t->timestamp('last_imported_at')->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'so_archive_partition_idx');
            $t->index(['archive_year', 'shop_id', 'marketplace_account_id', 'marketplace_order_no'], 'so_archive_natural_idx');
        });

        $this->createArchiveTable('sales_order_items_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('sales_order_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->string('source_line_key', 100);
            $t->string('product_name', 255)->nullable();
            $t->string('sku', 150)->nullable();
            $t->string('variation', 191)->nullable();
            $t->decimal('price_after_discount', 18, 2)->default(0);
            $t->decimal('quantity', 14, 2)->default(0);
            $t->decimal('subtotal', 18, 2)->default(0);
            $t->unsignedBigInteger('last_import_file_id')->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'soi_archive_partition_idx');
            $t->unique(['archive_year', 'sales_order_id', 'source_line_key'], 'soi_archive_natural_unique');
        });

        $this->createArchiveTable('sales_order_events_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('sales_order_id')->nullable();
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->unsignedBigInteger('import_file_id')->nullable();
            $t->string('event_type', 32);
            $t->string('source', 32);
            $t->string('old_status', 20)->nullable();
            $t->string('new_status', 20)->nullable();
            $t->text('notes')->nullable();
            $t->timestamp('occurred_at')->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'soe_archive_partition_idx');
            $t->index(['archive_year', 'sales_order_id', 'occurred_at'], 'soe_archive_order_idx');
        });

        $this->createArchiveTable('sales_returns_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('marketplace_account_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->unsignedBigInteger('sales_order_id')->nullable();
            $t->string('marketplace_return_no', 64);
            $t->string('marketplace_order_no', 64);
            $t->dateTime('order_created_at')->nullable();
            $t->string('status', 100)->nullable();
            $t->string('return_type', 100)->nullable();
            $t->string('reason', 255)->nullable();
            $t->decimal('refund_total', 18, 2)->default(0);
            $t->dateTime('refund_completed_at')->nullable();
            $t->string('item_return_status', 100)->nullable();
            $t->unsignedBigInteger('first_import_file_id')->nullable();
            $t->unsignedBigInteger('last_import_file_id')->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'sr_archive_partition_idx');
            $t->unique(['archive_year', 'shop_id', 'marketplace_account_id', 'marketplace_return_no'], 'sr_archive_natural_unique');
        });

        $this->createArchiveTable('sales_return_items_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('sales_return_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->string('source_line_key', 100);
            $t->string('product_name', 255)->nullable();
            $t->string('variation', 191)->nullable();
            $t->decimal('quantity', 14, 2)->default(0);
            $t->decimal('refund_amount', 18, 2)->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'sri_archive_partition_idx');
            $t->unique(['archive_year', 'sales_return_id', 'source_line_key'], 'sri_archive_natural_unique');
        });

        $this->createArchiveTable('transaction_financials_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('sales_order_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->decimal('sales_amount', 18, 2)->nullable();
            $t->decimal('discount_amount', 18, 2)->nullable();
            $t->decimal('cancelled_amount', 18, 2)->nullable();
            $t->decimal('refund_amount', 18, 2)->nullable();
            $t->decimal('marketplace_fee', 18, 2)->nullable();
            $t->decimal('admin_fee', 18, 2)->nullable();
            $t->decimal('compensation_amount', 18, 2)->nullable();
            $t->decimal('net_amount', 18, 2)->nullable();
            $t->decimal('tax_base', 18, 2)->nullable();
            $t->decimal('tax_payable', 18, 2)->nullable();
            $t->unsignedBigInteger('tax_configuration_id')->nullable();
            $t->string('source', 32)->default('calculated');
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'tf_archive_partition_idx');
            $t->unique(['archive_year', 'sales_order_id'], 'tf_archive_order_unique');
        });

        $this->createArchiveTable('import_files_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('import_period_id');
            $t->unsignedBigInteger('shop_id');
            $t->unsignedBigInteger('marketplace_account_id');
            $t->string('file_type', 32);
            $t->string('original_name', 255);
            $t->string('standard_name', 191);
            $t->string('stored_path', 255);
            $t->string('storage_disk', 32)->default('local');
            $t->string('storage_state', 16)->default('staging');
            $t->boolean('is_current')->default(false);
            $t->unsignedSmallInteger('period_year')->nullable();
            $t->unsignedTinyInteger('period_month')->nullable();
            $t->string('extension', 10);
            $t->unsignedBigInteger('size_bytes')->default(0);
            $t->char('checksum_sha256', 64)->nullable();
            $t->string('status', 16)->default('queued');
            $t->unsignedInteger('total_rows')->default(0);
            $t->unsignedInteger('processed_rows')->default(0);
            $t->unsignedInteger('success_rows')->default(0);
            $t->unsignedInteger('failed_rows')->default(0);
            $t->unsignedInteger('new_rows')->default(0);
            $t->unsignedInteger('updated_rows')->default(0);
            $t->unsignedInteger('unchanged_rows')->default(0);
            $t->boolean('is_reupload')->default(false);
            $t->unsignedBigInteger('previous_file_id')->nullable();
            $t->unsignedBigInteger('superseded_by_id')->nullable();
            $t->timestamp('superseded_at')->nullable();
            $t->unsignedBigInteger('uploaded_by')->nullable();
            $t->string('uploaded_by_name', 150)->nullable();
            $t->text('error_summary')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'period_year', 'period_month'], 'if_archive_partition_idx');
        });

        $this->createArchiveTable('import_jobs_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('import_file_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->string('job_type', 16);
            $t->unsignedInteger('chunk_index')->default(0);
            $t->unsignedInteger('row_start')->default(0);
            $t->unsignedInteger('row_end')->default(0);
            $t->string('status', 16)->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('total_rows')->default(0);
            $t->unsignedInteger('processed_rows')->default(0);
            $t->unsignedInteger('success_rows')->default(0);
            $t->unsignedInteger('failed_rows')->default(0);
            $t->unsignedInteger('new_rows')->default(0);
            $t->unsignedInteger('updated_rows')->default(0);
            $t->unsignedInteger('unchanged_rows')->default(0);
            $t->longText('error_message')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'ij_archive_partition_idx');
            $t->unique(['archive_year', 'import_file_id', 'job_type', 'chunk_index'], 'ij_archive_natural_unique');
        });

        $this->createArchiveTable('import_errors_archive', function (Blueprint $t): void {
            $t->unsignedBigInteger('import_file_id');
            $t->unsignedSmallInteger('partition_year')->nullable();
            $t->unsignedTinyInteger('partition_month')->nullable();
            $t->unsignedInteger('row_number')->nullable();
            $t->string('column_name', 150)->nullable();
            $t->string('severity', 10)->default('error');
            $t->string('error_code', 50);
            $t->text('message');
            $t->text('raw_value')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['archive_year', 'partition_year', 'partition_month'], 'ie_archive_partition_idx');
        });
    }

    private function createArchiveTable(string $table, callable $define): void
    {
        Schema::create($table, function (Blueprint $t) use ($table, $define): void {
            $t->id();
            $t->unsignedBigInteger('source_id');
            $t->unsignedSmallInteger('archive_year');
            $t->timestamp('archived_at')->nullable();
            $define($t);
            $t->unique(['archive_year', 'source_id'], $table.'_year_source_unique');
            $t->index(['archive_year', 'source_id'], $table.'_year_source_idx');
        });
    }

    private function backfillPartitionColumns(): void
    {
        DB::table('sales_orders')
            ->select(['id', 'order_created_at', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    [$year, $month] = $this->yearMonth($row->order_created_at ?? $row->created_at);
                    DB::table('sales_orders')->where('id', $row->id)->update([
                        'partition_year' => $year,
                        'partition_month' => $month,
                    ]);
                }
            });

        $this->copyPartitionFromOrders('sales_order_items');
        $this->copyPartitionFromOrders('transaction_financials');

        DB::table('sales_order_events')
            ->select(['id', 'occurred_at', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    [$year, $month] = $this->yearMonth($row->occurred_at ?? $row->created_at);
                    DB::table('sales_order_events')->where('id', $row->id)->update([
                        'partition_year' => $year,
                        'partition_month' => $month,
                    ]);
                }
            });

        DB::table('sales_returns')
            ->select(['id', 'order_created_at', 'refund_completed_at', 'created_at'])
            ->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    [$year, $month] = $this->yearMonth(
                        $row->order_created_at ?? $row->refund_completed_at ?? $row->created_at
                    );
                    DB::table('sales_returns')->where('id', $row->id)->update([
                        'partition_year' => $year,
                        'partition_month' => $month,
                    ]);
                }
            });

        DB::table('sales_return_items as i')
            ->join('sales_returns as r', 'r.id', '=', 'i.sales_return_id')
            ->select(['i.id', 'r.partition_year', 'r.partition_month'])
            ->orderBy('i.id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('sales_return_items')->where('id', $row->id)->update([
                        'partition_year' => $row->partition_year,
                        'partition_month' => $row->partition_month,
                    ]);
                }
            }, 'i.id', 'id');

        foreach (['import_jobs', 'import_staging_rows', 'import_errors'] as $table) {
            DB::table($table.' as child')
                ->join('import_files as f', 'f.id', '=', 'child.import_file_id')
                ->join('import_periods as p', 'p.id', '=', 'f.import_period_id')
                ->select([
                    'child.id',
                    'f.period_year',
                    'f.period_month',
                    'p.year as period_fallback_year',
                    'p.month as period_fallback_month',
                ])
                ->orderBy('child.id')
                ->chunkById(500, function ($rows) use ($table): void {
                    foreach ($rows as $row) {
                        DB::table($table)->where('id', $row->id)->update([
                            'partition_year' => $row->period_year ?? $row->period_fallback_year,
                            'partition_month' => $row->period_month ?? $row->period_fallback_month,
                        ]);
                    }
                }, 'child.id', 'id');
        }
    }

    private function copyPartitionFromOrders(string $table): void
    {
        DB::table($table.' as child')
            ->join('sales_orders as o', 'o.id', '=', 'child.sales_order_id')
            ->select(['child.id', 'o.partition_year', 'o.partition_month'])
            ->orderBy('child.id')
            ->chunkById(500, function ($rows) use ($table): void {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row->id)->update([
                        'partition_year' => $row->partition_year,
                        'partition_month' => $row->partition_month,
                    ]);
                }
            }, 'child.id', 'id');
    }

    /** @return array{0:?int,1:?int} */
    private function yearMonth(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [null, null];
        }

        $timestamp = is_numeric($value) ? (int) $value : strtotime((string) $value);
        if ($timestamp === false) {
            return [null, null];
        }

        return [(int) date('Y', $timestamp), (int) date('n', $timestamp)];
    }
};
