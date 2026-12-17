<?php

namespace Tests\Feature;

use App\Models\TaxConfiguration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Upgrade database lama: 000006 bisa terekam sebelum tabel/kolom pajak ada,
 * sehingga `php artisan migrate` tidak pernah membuatnya — upload file gagal
 * massal "tax_configurations doesn't exist". 000007 menjalankan ulang 000006
 * yang kini idempoten untuk melengkapi skema yang kurang.
 */
class TaxConfigUpgradeTest extends TestCase
{
    private function upgrade(): object
    {
        return require base_path('database/migrations/2026_01_01_000007_upgrade_support_tables_pajak.php');
    }

    public function test_migrasi_upgrade_membuat_tabel_pajak_bila_hilang_dan_idempoten(): void
    {
        // Skenario database lama: transaction_financials & tax_configurations tidak ada.
        Schema::drop('transaction_financials');
        Schema::drop('tax_configurations');
        $this->assertFalse(Schema::hasTable('tax_configurations'));

        $this->upgrade()->up();

        $this->assertTrue(Schema::hasTable('tax_configurations'));
        $this->assertTrue(Schema::hasColumn('transaction_financials', 'tax_configuration_id'));
        $this->assertTrue(Schema::hasColumn('transaction_financials', 'source'));
        TaxConfiguration::create(['name' => 'PPN', 'tax_type' => 'ppn', 'rate' => 11]);

        // Idempoten: dijalankan lagi tidak melempar apa pun dan tidak menggandakan data.
        $this->upgrade()->up();
        $this->assertSame(1, TaxConfiguration::count());
    }

    public function test_migrasi_upgrade_menambahkan_kolom_pajak_pada_transaction_financials_versi_lama(): void
    {
        // Database lama: transaction_financials ada TANPA kolom era pajak.
        Schema::drop('transaction_financials');
        Schema::create('transaction_financials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->unique()->constrained('sales_orders')->cascadeOnDelete();
            $table->decimal('sales_amount', 18, 2)->nullable();
            $table->decimal('discount_amount', 18, 2)->nullable();
            $table->decimal('cancelled_amount', 18, 2)->nullable();
            $table->decimal('refund_amount', 18, 2)->nullable();
            $table->decimal('marketplace_fee', 18, 2)->nullable();
            $table->decimal('admin_fee', 18, 2)->nullable();
            $table->decimal('compensation_amount', 18, 2)->nullable();
            $table->decimal('net_amount', 18, 2)->nullable();
            $table->decimal('tax_base', 18, 2)->nullable();
            $table->decimal('tax_payable', 18, 2)->nullable();
            $table->timestamps();
        });
        $this->assertFalse(Schema::hasColumn('transaction_financials', 'tax_configuration_id'));

        $this->upgrade()->up();

        $this->assertTrue(Schema::hasTable('tax_configurations'));
        $this->assertTrue(Schema::hasColumn('transaction_financials', 'tax_configuration_id'));
        $this->assertTrue(Schema::hasColumn('transaction_financials', 'source'));
    }
}
