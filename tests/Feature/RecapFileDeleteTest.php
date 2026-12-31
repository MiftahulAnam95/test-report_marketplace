<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\ImportStagingRow;
use App\Models\MarketplaceAccount;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\Shop;
use App\Models\TransactionFinancial;
use App\Models\User;
use App\Services\Import\ImportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RecapFileDeleteTest extends TestCase
{
    private User $operator;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
        $this->staff = $this->makeUser(User::ROLE_STAFF, 'staff@example.test');
    }

    private function store(UploadedFile $upload, string $fileType, string $shop = 'bertamed', string $periodStart = '2026-10-01', string $periodEnd = '2026-10-31'): ImportFile
    {
        return app(ImportService::class)->store($upload, [
            'shop' => $shop, 'marketplace' => 'shopee', 'file_type' => $fileType,
            'period_start' => $periodStart, 'period_end' => $periodEnd,
        ], $this->operator);
    }

    private function uploadOneOrder(): ImportFile
    {
        return $this->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('A1'),
        ], 'Order.all.xlsx'), 'order_all');
    }

    public function test_halaman_rekap_per_file_punya_tombol_hapus_periode_dan_menghapus_data_file_beserta_transaksinya(): void
    {
        $file = $this->uploadOneOrder();
        $storedPath = $file->stored_path;
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(1, SalesOrderItem::count());
        $this->assertSame(1, TransactionFinancial::count());

        $this->actingAs($this->operator)
            ->get(route('recap.file', ['shop' => 'bertamed', 'year' => 2026, 'month' => 10]))
            ->assertOk()
            ->assertSee('Order.all.xlsx')
            ->assertSee('/rekap-file/'.$file->id, false)
            ->assertSee('aria-label="Hapus seluruh periode ini dari rekap"', false);

        $this->actingAs($this->operator)
            ->delete(route('recap.file.destroy', $file))
            ->assertRedirect()
            ->assertSessionHas('status');

        // Record import + staging + berkas fisik hilang...
        $this->assertDatabaseMissing('import_files', ['id' => $file->id]);
        $this->assertSame(0, ImportStagingRow::where('import_file_id', $file->id)->count());
        Storage::disk('local')->assertMissing($storedPath);

        // ...dan data transaksi yang berasal dari file itu ikut terhapus
        // (pesanan A1 hanya pernah disentuh file ini).
        $this->assertSame(0, SalesOrder::count());
        $this->assertSame(0, SalesOrderItem::count());
        $this->assertSame(0, TransactionFinancial::count());
    }

    public function test_file_yang_masih_diproses_boleh_dihapus_dari_rekap(): void
    {
        $file = $this->uploadOneOrder();
        $file->update(['status' => ImportFile::STATUS_PROCESSING]);

        $this->actingAs($this->operator)
            ->delete(route('recap.file.destroy', $file))
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertDatabaseMissing('import_files', ['id' => $file->id]);
    }

    public function test_hapus_satu_periode_menghapus_semua_file_dan_transaksi_periode_itu(): void
    {
        // Satu periode utuh: Order.all + Cancel + Return untuk pesanan yang sama.
        // Sebelumnya pesanan bertahan karena file Cancel terakhir menyentuhnya
        // (bukan eksklusif file Order.all) — keluhan "hapus 1 periode tapi data
        // masih ada".
        $orderFile = $this->uploadOneOrder();
        $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['A1', 'Batal', 'Pembeli mengajukan pembatalan', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', '50.000', '50.000'],
        ], 'Cancel.xlsx'), 'cancel');
        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Barang rusak', '25.000', '2026-11-02 10:00:00', 'Diterima'],
        ], 'return.xlsx'), 'return');

        $this->assertSame(3, ImportFile::count());
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(1, SalesReturn::count());

        $this->actingAs($this->operator)
            ->delete(route('recap.file.destroy', $orderFile))
            ->assertRedirect()
            ->assertSessionHas('status');

        // Seluruh periode bersih: semua file, pesanan, item, return, keuangan.
        $this->assertSame(0, ImportFile::count());
        $this->assertSame(0, SalesOrder::count());
        $this->assertSame(0, SalesOrderItem::count());
        $this->assertSame(0, SalesReturn::count());
        $this->assertSame(0, TransactionFinancial::count());
    }

    public function test_hapus_periode_tidak_menghapus_periode_atau_toko_lain(): void
    {
        $october = $this->uploadOneOrder();

        // Periode lain (November) untuk toko yang sama.
        $this->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('C1', [3 => '2026-11-10 08:15:00', 14 => '2026-11-12 10:00:00']),
        ], 'Order.all-nov.xlsx'), 'order_all', 'bertamed', '2026-11-01', '2026-11-30');

        // Toko lain pada periode yang sama.
        $siamed = Shop::create(['code' => 'siamed', 'name' => 'Saimed', 'is_active' => true]);
        MarketplaceAccount::create([
            'shop_id' => $siamed->id, 'marketplace' => 'shopee', 'account_key' => 'siamed-shopee',
            'label' => 'Saimed — Shopee', 'is_active' => true,
        ]);
        $this->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('S1'),
        ], 'Order.all-siamed.xlsx'), 'order_all', 'siamed');

        $this->actingAs($this->operator)
            ->delete(route('recap.file.destroy', $october))
            ->assertRedirect();

        $this->assertSame(1, ImportFile::where('shop_id', $siamed->id)->count());
        $this->assertDatabaseHas('sales_orders', ['marketplace_order_no' => 'S1']);
        $this->assertDatabaseHas('sales_orders', ['marketplace_order_no' => 'C1']);
        $this->assertDatabaseMissing('sales_orders', ['marketplace_order_no' => 'A1']);
        $this->assertSame(2, SalesOrder::count());
    }

    public function test_hapus_satu_file_dari_hasil_parsing_mempertahankan_pesanan_bersama_dari_file_lain(): void
    {
        $file1 = $this->uploadOneOrder();

        // Upload ulang pesanan yang sama: item Produk A direvisi + item Produk B baru.
        $file2 = $this->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('A1', [5 => 'Produk B', 6 => 'SKU-B', 7 => 'Biru M', 8 => '30.000', 9 => '2', 10 => '60.000']),
        ], 'Order.all-revisi.xlsx'), 'order_all');
        $this->assertSame(2, SalesOrderItem::count());

        $this->actingAs($this->operator)
            ->delete(route('imports.destroy', $file2))
            ->assertRedirect();

        // Pesanan A1 dibuat file1 sehingga tetap ada; item Produk B yang
        // terakhir disentuh file2 dibuang, item Produk A dari file1 (tidak
        // disentuh file2) tetap ada, dan subtotal dihitung ulang.
        $order = SalesOrder::where('marketplace_order_no', 'A1')->firstOrFail();
        $this->assertSame($file1->id, (int) $order->first_import_file_id);
        $this->assertSame(1, SalesOrderItem::where('sales_order_id', $order->id)->count());
        $this->assertSame('Produk A', SalesOrderItem::where('sales_order_id', $order->id)->value('product_name'));
        $this->assertSame('50.00', $order->fresh()->subtotal);
        $this->assertNotNull(TransactionFinancial::where('sales_order_id', $order->id)->first());
    }

    public function test_hapus_file_return_menghapus_return_dan_menghitung_ulang_keuangan(): void
    {
        $this->uploadOneOrder();
        $returnFile = $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Barang rusak', '25.000', '2026-11-02 10:00:00', 'Diterima'],
        ], 'return.xlsx'), 'return');
        $this->assertSame(1, SalesReturn::count());
        $this->assertSame('25.00', TransactionFinancial::firstOrFail()->refund_amount);

        $this->actingAs($this->operator)
            ->delete(route('imports.destroy', $returnFile))
            ->assertRedirect();

        $this->assertSame(0, SalesReturn::count());
        $this->assertSame(1, SalesOrder::count());
        $fin = TransactionFinancial::firstOrFail();
        $this->assertSame('0.00', $fin->refund_amount);
        $this->assertSame('50.00', $fin->net_amount);
    }

    public function test_hapus_file_cancel_mengembalikan_status_pesanan(): void
    {
        $this->uploadOneOrder();
        $cancelFile = $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['A1', 'Batal', 'Pembeli mengajukan pembatalan', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', '50.000', '50.000'],
        ], 'Cancel.xlsx'), 'cancel');
        $order = SalesOrder::where('marketplace_order_no', 'A1')->firstOrFail();
        $this->assertSame('cancelled', $order->status);

        $this->actingAs($this->operator)
            ->delete(route('imports.destroy', $cancelFile))
            ->assertRedirect();

        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertNull($order->cancel_reason);
        $this->assertNull($order->cancelled_at);
    }

    public function test_pengguna_tanpa_hak_tidak_bisa_hapus_dari_rekap(): void
    {
        $file = $this->uploadOneOrder();

        $this->actingAs($this->staff)
            ->delete(route('recap.file.destroy', $file))
            ->assertForbidden();

        $this->assertDatabaseHas('import_files', ['id' => $file->id]);

        // Tombol hapus juga tidak tampil untuk staff.
        $this->actingAs($this->staff)
            ->get(route('recap.file', ['shop' => 'bertamed', 'year' => 2026, 'month' => 10]))
            ->assertOk()
            ->assertDontSee('/rekap-file/'.$file->id);
    }
}
