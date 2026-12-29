<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Covering index untuk halaman Detail Rekap File:
 *
 * - (shop_id, order_created_at, shipping_option) dan
 *   (shop_id, order_created_at, payment_method): query opsi filter
 *   (SELECT DISTINCT shipping_option / payment_method per toko+periode)
 *   cukup membaca index tanpa menyentuh tabel sales_orders.
 * - (shop_id, order_created_at): daftar transaksi terbaru per toko
 *   (ORDER BY order_created_at DESC LIMIT) berjalan menelusuri index
 *   mundur dan berhenti setelah batas baris tercapai, bukan mengurutkan
 *   seluruh pesanan dalam satu bulan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->index(['shop_id', 'order_created_at', 'shipping_option'], 'so_shop_created_shipping_idx');
            $table->index(['shop_id', 'order_created_at', 'payment_method'], 'so_shop_created_payment_idx');
            $table->index(['shop_id', 'order_created_at'], 'so_shop_created_idx');
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table): void {
            $table->dropIndex('so_shop_created_shipping_idx');
            $table->dropIndex('so_shop_created_payment_idx');
            $table->dropIndex('so_shop_created_idx');
        });
    }
};
