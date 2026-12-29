<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\ImportStagingRow;
use App\Models\MarketplaceAccount;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Shop;
use App\Services\Reporting\FileRecapService;
use Tests\TestCase;

/**
 * fileStats() membaca kolom staging.order_no (bukan normalized_json):
 * statistik per file tetap benar untuk baris terapan, termasuk pesanan yang
 * disentuh dua file dan baris duplikat dalam satu file.
 */
class FileStatsOrderNoTest extends TestCase
{
    private int $shopId;

    private int $accountId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->shopId = Shop::first()->id;
        $this->accountId = MarketplaceAccount::first()->id;
    }

    private function makeFile(string $name): ImportFile
    {
        $period = ImportPeriod::firstOrCreate(
            ['shop_id' => $this->shopId, 'year' => 2026, 'month' => 10],
            ['period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'label' => 'Oktober 2026']
        );

        return ImportFile::create([
            'import_period_id' => $period->id,
            'shop_id' => $this->shopId,
            'marketplace_account_id' => $this->accountId,
            'file_type' => 'order_all',
            'original_name' => $name,
            'standard_name' => $name,
            'stored_path' => 'imports/'.$name,
            'extension' => 'xlsx', 'size_bytes' => 10,
            'status' => 'completed', 'total_rows' => 3,
        ]);
    }

    private function makeOrder(string $no): SalesOrder
    {
        return SalesOrder::create([
            'shop_id' => $this->shopId,
            'marketplace_account_id' => $this->accountId,
            'marketplace_order_no' => $no,
            'order_created_at' => '2026-10-05 08:00:00',
            'status' => 'completed',
        ]);
    }

    public function test_file_stats_counts_distinct_orders_per_file_from_order_no_column(): void
    {
        $fileA = $this->makeFile('a.xlsx');
        $fileB = $this->makeFile('b.xlsx');

        $orderX = $this->makeOrder('ORD-X');
        SalesOrderItem::create(['sales_order_id' => $orderX->id, 'product_name' => 'P1', 'quantity' => '1.00', 'subtotal' => '10000.00', 'source_line_key' => 'k1', 'last_import_file_id' => $fileB->id]);
        SalesOrderItem::create(['sales_order_id' => $orderX->id, 'product_name' => 'P2', 'quantity' => '2.00', 'subtotal' => '20000.00', 'source_line_key' => 'k2', 'last_import_file_id' => $fileB->id]);

        $orderY = $this->makeOrder('ORD-Y');
        SalesOrderItem::create(['sales_order_id' => $orderY->id, 'product_name' => 'P3', 'quantity' => '1.00', 'subtotal' => '7777.00', 'source_line_key' => 'k1', 'last_import_file_id' => $fileA->id]);

        // File A: dua baris applied untuk pesanan yang sama (duplikat dihitung
        // sekali), satu baris applied tanpa pesanan, satu baris pending ORD-Y.
        ImportStagingRow::create(['import_file_id' => $fileA->id, 'row_number' => 1, 'status' => 'applied', 'line_key' => 'k1', 'order_no' => 'ORD-X']);
        ImportStagingRow::create(['import_file_id' => $fileA->id, 'row_number' => 2, 'status' => 'applied', 'line_key' => 'k2', 'order_no' => 'ORD-X']);
        ImportStagingRow::create(['import_file_id' => $fileA->id, 'row_number' => 3, 'status' => 'applied', 'line_key' => 'k9', 'order_no' => 'ORD-HILANG']);
        ImportStagingRow::create(['import_file_id' => $fileA->id, 'row_number' => 4, 'status' => 'pending', 'line_key' => 'k1', 'order_no' => 'ORD-Y']);

        // File B: kolom order_no yang dipakai, normalized_json kosong.
        ImportStagingRow::create(['import_file_id' => $fileB->id, 'row_number' => 1, 'status' => 'applied', 'line_key' => 'k1', 'order_no' => 'ORD-X', 'normalized_json' => null]);

        $stats = app(FileRecapService::class)->fileStats(collect([$fileA, $fileB]));

        // File A: 1 pesanan unik, 2 item ORD-X (bukan terduplikasi), Rp30.000.
        // Baris pending ORD-Y dan nomor tak dikenal tidak ikut.
        $this->assertSame(1, $stats[$fileA->id]['orders']);
        $this->assertSame(2, $stats[$fileA->id]['items']);
        $this->assertSame(30000.0, $stats[$fileA->id]['amount']);

        // File B menyentuh pesanan yang sama → statistik itemnya sama.
        $this->assertSame(1, $stats[$fileB->id]['orders']);
        $this->assertSame(2, $stats[$fileB->id]['items']);
        $this->assertSame(30000.0, $stats[$fileB->id]['amount']);
    }
}
