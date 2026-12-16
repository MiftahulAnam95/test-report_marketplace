<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name', 150);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('marketplace_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->string('marketplace', 32)->default('shopee');
            $table->string('account_key', 100);
            $table->string('label', 150);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'marketplace', 'account_key'], 'mkt_accounts_unique');
            $table->index(['marketplace', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_accounts');
        Schema::dropIfExists('shops');
    }
};
