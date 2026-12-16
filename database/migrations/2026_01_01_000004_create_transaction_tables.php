<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('marketplace_account_id')->constrained('marketplace_accounts')->cascadeOnDelete();
            $table->string('marketplace_order_no', 64);
            $table->string('tracking_no', 64)->nullable();
            $table->string('shipping_option', 150)->nullable();
            $table->dateTime('order_created_at')->nullable();
            $table->string('payment_method', 100)->nullable();
            $table->string('buyer_username', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('province', 100)->nullable();
            $table->dateTime('order_completed_at')->nullable();
            $table->string('status', 20)->default('unknown'); // completed|cancelled|failed_delivery|processing|unknown
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('product_count', 14, 2)->default(0);
            $table->dateTime('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->string('cancel_status', 100)->nullable();
            $table->dateTime('failed_delivery_at')->nullable();
            $table->string('failed_delivery_status', 150)->nullable();
            $table->decimal('compensation_amount', 18, 2)->default(0);
            $table->foreignId('first_import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->foreignId('last_import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->timestamp('last_imported_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'marketplace_account_id', 'marketplace_order_no'], 'sales_orders_unique');
            $table->index(['order_created_at', 'status'], 'sales_orders_created_status_idx');
            $table->index(['buyer_username', 'order_created_at'], 'sales_orders_buyer_idx');
            $table->index(['status', 'order_created_at'], 'sales_orders_status_idx');
            $table->index('tracking_no');
        });

        Schema::create('sales_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->string('source_line_key', 100);
            $table->string('product_name', 255)->nullable();
            $table->string('sku', 150)->nullable();
            $table->string('variation', 191)->nullable();
            $table->decimal('price_after_discount', 18, 2)->default(0);
            $table->decimal('quantity', 14, 2)->default(0);
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->foreignId('last_import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->timestamps();

            $table->unique(['sales_order_id', 'source_line_key'], 'sales_order_items_unique');
            $table->index('sku');
            $table->index('product_name');
        });

        Schema::create('sales_order_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->string('event_type', 32);          // created|updated|status_changed|cancelled|failed_delivery|return_recorded
            $table->string('source', 32);              // order_all|cancel|failed_delivery|return|system
            $table->string('old_status', 20)->nullable();
            $table->string('new_status', 20)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('occurred_at')->nullable();
            $table->timestamps();

            $table->index(['sales_order_id', 'occurred_at'], 'so_events_order_idx');
            $table->index(['event_type', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_events');
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
    }
};
