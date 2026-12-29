<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Optimasi skema untuk data besar:
 *
 * - import_staging_rows.order_no: nomor pesanan per baris staging disalin dari
 *   normalized_json saat baris ditulis, supaya statistik per file di halaman
 *   Rekap tidak perlu menarik seluruh normalized_json ke PHP dan men-decode
 *   JSON satu per satu hanya untuk mengambil order_no.
 * - Covering index untuk sales_orders / sales_returns sesuai pola filter
 *   laporan: (toko, marketplace, order_created_at, status, nilai). Agregasi
 *   dashboard & rekap cukup membaca index tanpa menyentuh tabelnya.
 * - sales_order_items (last_import_file_id, sales_order_id, subtotal) untuk
 *   lookup item berdasarkan file asal (hapus file/periode + statistik file).
 * - import_files (shop_id, standard_name, created_at) untuk modal History.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_staging_rows', function (Blueprint $table): void {
            $table->string('order_no', 191)->nullable()->after('line_key');
            $table->index(['import_file_id', 'status', 'order_no'], 'staging_file_status_order_idx');
        });

        $this->backfillOrderNo();

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->index(
                ['shop_id', 'marketplace_account_id', 'order_created_at', 'status', 'subtotal', 'product_count'],
                'so_shop_mp_created_idx'
            );
            $table->index(
                ['marketplace_account_id', 'shop_id', 'order_created_at', 'status', 'subtotal', 'product_count'],
                'so_mp_shop_created_idx'
            );
        });

        Schema::table('sales_returns', function (Blueprint $table): void {
            $table->index(
                ['shop_id', 'marketplace_account_id', 'order_created_at', 'refund_total'],
                'sr_shop_mp_created_idx'
            );
            $table->index(
                ['marketplace_account_id', 'shop_id', 'order_created_at', 'refund_total'],
                'sr_mp_shop_created_idx'
            );
        });

        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->index(['last_import_file_id', 'sales_order_id', 'subtotal'], 'soi_last_file_idx');
        });

        Schema::table('import_files', function (Blueprint $table): void {
            $table->index(['shop_id', 'standard_name', 'created_at'], 'import_files_shop_name_idx');
        });
    }

    public function down(): void
    {
        Schema::table('import_files', function (Blueprint $table): void {
            $table->dropIndex('import_files_shop_name_idx');
        });

        Schema::table('sales_order_items', function (Blueprint $table): void {
            $table->dropIndex('soi_last_file_idx');
        });

        Schema::table('sales_returns', function (Blueprint $table): void {
            $table->dropIndex('sr_shop_mp_created_idx');
            $table->dropIndex('sr_mp_shop_created_idx');
        });

        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropIndex('so_shop_mp_created_idx');
            $table->dropIndex('so_mp_shop_created_idx');
        });

        Schema::table('import_staging_rows', function (Blueprint $table): void {
            $table->dropIndex('staging_file_status_order_idx');
            $table->dropColumn('order_no');
        });
    }

    /**
     * Isi order_no dari normalized_json untuk baris staging lama.
     * Jalur cepat memakai UPDATE dengan ekstraksi JSON per driver; sisa baris
     * (atau semua baris bila driver tidak mendukung) diisi dari PHP per chunk.
     */
    private function backfillOrderNo(): void
    {
        $driver = DB::connection()->getDriverName();

        try {
            if ($driver === 'mysql' || $driver === 'mariadb') {
                DB::statement(
                    "UPDATE import_staging_rows
                    SET order_no = JSON_UNQUOTE(JSON_EXTRACT(normalized_json, '\$.order_no'))
                    WHERE order_no IS NULL
                      AND normalized_json IS NOT NULL
                      AND JSON_TYPE(JSON_EXTRACT(normalized_json, '\$.order_no')) = 'STRING'"
                );
            } elseif ($driver === 'sqlite') {
                DB::statement(
                    "UPDATE import_staging_rows
                    SET order_no = json_extract(normalized_json, '\$.order_no')
                    WHERE order_no IS NULL
                      AND normalized_json IS NOT NULL
                      AND typeof(json_extract(normalized_json, '\$.order_no')) = 'text'"
                );
            } elseif ($driver === 'pgsql') {
                DB::statement(
                    "UPDATE import_staging_rows
                    SET order_no = normalized_json::jsonb ->> 'order_no'
                    WHERE order_no IS NULL
                      AND normalized_json IS NOT NULL
                      AND (normalized_json::jsonb ->> 'order_no') IS NOT NULL"
                );
            }
        } catch (Throwable) {
            // Abaikan: pengisian PHP di bawah akan menangani sisanya.
        }

        DB::table('import_staging_rows')
            ->whereNull('order_no')
            ->whereNotNull('normalized_json')
            ->orderBy('id')
            ->chunkById(1000, function ($rows): void {
                foreach ($rows as $row) {
                    $normalized = json_decode((string) $row->normalized_json, true);
                    $no = is_array($normalized) ? ($normalized['order_no'] ?? null) : null;
                    if (is_string($no) && $no !== '') {
                        DB::table('import_staging_rows')
                            ->where('id', $row->id)
                            ->update(['order_no' => $no]);
                    }
                }
            }, 'id');
    }
};
