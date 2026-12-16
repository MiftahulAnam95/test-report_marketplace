<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('marketplace_account_id')->constrained('marketplace_accounts')->cascadeOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $table->string('marketplace_return_no', 64);
            $table->string('marketplace_order_no', 64);
            $table->dateTime('order_created_at')->nullable();
            $table->string('status', 100)->nullable();           // Status Pembatalan/Pengembalian
            $table->string('return_type', 100)->nullable();      // Tipe Pengembalian
            $table->string('reason', 255)->nullable();           // Alasan Pengembalian
            $table->decimal('refund_total', 18, 2)->default(0);  // Total Pengembalian Dana
            $table->dateTime('refund_completed_at')->nullable(); // Waktu Pengembalian Dana Selesai
            $table->string('item_return_status', 100)->nullable(); // Status Pengembalian Barang
            $table->foreignId('first_import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->foreignId('last_import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'marketplace_account_id', 'marketplace_return_no'], 'sales_returns_unique');
            $table->index(['marketplace_order_no']);
            $table->index(['order_created_at']);
            $table->index(['refund_completed_at']);
        });

        Schema::create('sales_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_return_id')->constrained('sales_returns')->cascadeOnDelete();
            $table->string('source_line_key', 100);
            $table->string('product_name', 255)->nullable();
            $table->string('variation', 191)->nullable();
            $table->decimal('quantity', 14, 2)->default(0);
            $table->decimal('refund_amount', 18, 2)->nullable();
            $table->timestamps();

            $table->unique(['sales_return_id', 'source_line_key'], 'sales_return_items_unique');
        });

        Schema::create('product_marketplace_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('marketplace_account_id')->constrained('marketplace_accounts')->cascadeOnDelete();
            $table->string('product_key', 191);                  // hash stabil dari nama + sku + variasi
            $table->string('product_name', 255);
            $table->string('sku', 150)->nullable();
            $table->string('variation', 191)->nullable();
            $table->string('website_product_id', 64)->nullable(); // referensi sementara (string: tanpa asumsi tipe ID website), tanpa FK
            $table->string('website_product_label', 255)->nullable();
            $table->string('status', 16)->default('pending');   // pending | matched | rejected
            $table->text('notes')->nullable();
            $table->foreignId('mapped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('mapped_at')->nullable();
            $table->timestamps();

            $table->unique(['marketplace_account_id', 'product_key'], 'product_mapping_unique');
            $table->index(['status', 'marketplace_account_id']);
            $table->index('sku');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_marketplace_mappings');
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
    }
};
