<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom `marketplace` pada uploads: sumber data laporan.
 *
 * Nilai yang dikenal ada di config upload_center.marketplaces
 * (bertamed, saimed). Nullable agar upload lama tanpa marketplace tetap valid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uploads', function (Blueprint $table): void {
            $table->string('marketplace', 32)->nullable()->after('period_id');
            $table->index(['marketplace', 'created_at'], 'uploads_marketplace_index');
        });
    }

    public function down(): void
    {
        Schema::table('uploads', function (Blueprint $table): void {
            $table->dropIndex('uploads_marketplace_index');
            $table->dropColumn('marketplace');
        });
    }
};
