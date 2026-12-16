<?php

namespace Tests\Feature;

use App\Models\ProductMarketplaceMapping;
use App\Models\SalesOrder;
use App\Models\TaxConfiguration;
use App\Models\TransactionFinancial;
use App\Models\User;
use App\Services\Import\ImportService;
use App\Services\ProductMapping\ProductMappingService;
use App\Services\Transaction\FinanceService;
use Tests\TestCase;

class ProductMappingAndTaxTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    private function importOne(string $orderNo = 'A1', string $buyer = 'budi', string $createdAt = '2026-10-01 08:15:00'): void
    {
        app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [
                $this->orderRow($orderNo, [3 => $createdAt, 11 => $buyer]),
                $this->orderRow($orderNo, [3 => $createdAt, 5 => 'Produk B', 6 => 'SKU-B', 7 => 'Biru M', 8 => '30.000', 9 => '2', 10 => '60.000', 11 => $buyer]),
            ], 'Order.'.$orderNo.'.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
    }

    public function test_produk_dari_import_muncul_sebagai_mapping_pending_dan_bisa_dimapping_manual(): void
    {
        $this->importOne();
        $this->assertSame(2, ProductMarketplaceMapping::count());
        $mapping = ProductMarketplaceMapping::where('sku', 'SKU-A')->firstOrFail();
        $this->assertSame('pending', $mapping->status);
        $this->assertSame('Produk A', $mapping->product_name);
        $this->assertSame('Merah L', $mapping->variation);
        $this->assertNull($mapping->website_product_id);

        // Pending → matched dengan ID produk website (referensi sementara, tanpa FK).
        $this->actingAs($this->operator)->put('/mapping-produk/'.$mapping->id, [
            'status' => 'matched', 'website_product_id' => '991', 'website_product_label' => 'Produk Website A', 'notes' => 'cocok',
        ])->assertRedirect();
        $mapping->refresh();
        $this->assertSame('matched', $mapping->status);
        $this->assertSame('991', $mapping->website_product_id);
        $this->assertSame('Produk Website A', $mapping->website_product_label);
        $this->assertSame($this->operator->id, $mapping->mapped_by);
        $this->assertNotNull($mapping->mapped_at);
        $this->assertDatabaseHas('activity_logs', ['action' => 'product_mapping', 'subject_id' => $mapping->id]);

        // Matched wajib punya ID produk website.
        $this->actingAs($this->operator)->put('/mapping-produk/'.$mapping->id, ['status' => 'matched'])
            ->assertSessionHasErrors('website_product_id');

        // Rejected mengosongkan referensi website.
        $this->actingAs($this->operator)->put('/mapping-produk/'.$mapping->id, ['status' => 'rejected', 'notes' => 'tidak dipakai'])->assertRedirect();
        $mapping->refresh();
        $this->assertSame('rejected', $mapping->status);
        $this->assertNull($mapping->website_product_id);
        $this->assertNull($mapping->website_product_label);
    }

    public function test_upload_ulang_tidak_menimpa_status_mapping_yang_sudah_diatur(): void
    {
        $this->importOne();
        $mapping = ProductMarketplaceMapping::where('sku', 'SKU-A')->firstOrFail();
        $this->actingAs($this->operator)->put('/mapping-produk/'.$mapping->id, ['status' => 'matched', 'website_product_id' => '77'])->assertRedirect();

        // Revisi Order.all dengan produk yang sama (waktu pesanan berbeda → file berbeda).
        $this->importOne('A1', 'budi', '2026-10-01 08:20:00');
        $this->assertSame(2, ProductMarketplaceMapping::count());
        $this->assertSame('matched', $mapping->fresh()->status);
        $this->assertSame('77', $mapping->fresh()->website_product_id);
    }

    public function test_halaman_mapping_bisa_difilter_dicari_dan_diurutkan(): void
    {
        $this->importOne();
        $this->actingAs($this->operator)->get('/mapping-produk')->assertOk()->assertSee('Produk A')->assertSee('Produk B');
        $this->actingAs($this->operator)->get('/mapping-produk?status=pending')->assertOk()->assertSee('Produk A');
        $this->actingAs($this->operator)->get('/mapping-produk?q=SKU-B')->assertOk()->assertSee('Produk B');
        $this->actingAs($this->operator)->get('/mapping-produk?status=matched')->assertOk()->assertDontSee('data-mapping-modal', false);
        $this->actingAs($this->operator)->get('/mapping-produk/cari-produk?q=a')->assertOk()->assertJson(['available' => false, 'results' => []]);
    }

    public function test_adapter_master_produk_website_default_tidak_aktif(): void
    {
        $service = app(ProductMappingService::class);
        $adapter = $service->adapter();

        $this->assertFalse($adapter->isAvailable());
        $this->assertSame([], $adapter->search('apa saja'));
        $this->assertStringContainsString('belum terhubung', $adapter->statusMessage());
    }

    public function test_fondasi_pajak_tidak_mengisi_tarif_otomatis_sebelum_dikonfigurasi(): void
    {
        $this->importOne();

        // Tanpa konfigurasi pajak: tax_payable null, tidak ada tarif hard-code.
        $fin = TransactionFinancial::firstOrFail();
        $this->assertSame('110.00', $fin->sales_amount);
        $this->assertSame('110.00', $fin->net_amount);
        $this->assertSame('110.00', $fin->tax_base);
        $this->assertNull($fin->tax_payable);
        $this->assertNull($fin->tax_configuration_id);
        $this->assertNull($fin->discount_amount);
        $this->assertNull($fin->marketplace_fee);
        $this->assertNull($fin->admin_fee);
        $this->assertSame(0.0, (float) config('marketplace.tax.default_rate'));

        // Super admin mengatur konfigurasi pajak lewat halaman Pengaturan.
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
        $this->actingAs($admin)->post('/pengaturan/pajak', [
            'name' => 'PPN 11%', 'tax_type' => 'ppn', 'rate' => '11', 'base_component' => 'net_amount', 'effective_from' => '2026-01-01',
        ])->assertRedirect();
        $config = TaxConfiguration::firstOrFail();
        $this->assertTrue($config->is_active);
        $this->assertDatabaseHas('activity_logs', ['action' => 'data_change', 'subject_id' => $config->id]);

        // Sinkron ulang keuangan memakai tarif dari konfigurasi.
        $finance = app(FinanceService::class);
        foreach (SalesOrder::all() as $order) {
            $finance->sync($order);
        }
        $fin->refresh();
        $this->assertSame($config->id, $fin->tax_configuration_id);
        $this->assertSame('12.10', $fin->tax_payable); // 11% × 110

        // Halaman laporan pajak menampilkan komponen dari data nyata.
        $this->actingAs($admin)->get('/laporan-pajak?year=2026&month=10')
            ->assertOk()
            ->assertSee('PPN 11%');

        // Nonaktifkan konfigurasi → tidak lagi aktif.
        $this->actingAs($admin)->post('/pengaturan/pajak/'.$config->id.'/nonaktif')->assertRedirect();
        $this->assertFalse($config->fresh()->is_active);
    }

    public function test_konfigurasi_pajak_validasi_tarif_dan_dasar_pengenaan(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');

        $this->actingAs($admin)->post('/pengaturan/pajak', ['name' => 'X', 'tax_type' => 'ppn', 'rate' => '150', 'base_component' => 'net_amount'])
            ->assertSessionHasErrors('rate');
        $this->actingAs($admin)->post('/pengaturan/pajak', ['name' => 'X', 'tax_type' => 'ppn', 'rate' => '11', 'base_component' => 'lainnya'])
            ->assertSessionHasErrors('base_component');
        $this->assertSame(0, TaxConfiguration::count());
    }

    public function test_halaman_laporan_pajak_dan_log_aktivitas_tampil(): void
    {
        $this->importOne();
        $this->actingAs($this->operator)->get('/laporan-pajak?year=2026&month=10')
            ->assertOk()->assertSee('Nilai Penjualan', false);
        $this->actingAs($this->operator)->get('/log-aktivitas')
            ->assertOk()->assertSee('upload_file');
    }
}
