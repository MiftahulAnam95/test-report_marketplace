<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\ImportStagingRow;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\Import\ImportService;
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

    private function uploadOneOrder(): ImportFile
    {
        return app(ImportService::class)->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('A1'),
        ], 'Order.all.xlsx'), [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);
    }

    public function test_halaman_rekap_per_file_punya_tombol_hapus_dan_menghapus_data_file(): void
    {
        $file = $this->uploadOneOrder();
        $storedPath = $file->stored_path;
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(1, SalesOrderItem::count());

        $this->actingAs($this->operator)
            ->get(route('recap.file', ['shop' => 'bertamed', 'year' => 2026, 'month' => 10]))
            ->assertOk()
            ->assertSee('Order.all.xlsx')
            ->assertSee('/rekap-file/'.$file->id, false)
            ->assertSee('Hapus', false);

        $this->actingAs($this->operator)
            ->delete(route('recap.file.destroy', $file))
            ->assertRedirect()
            ->assertSessionHas('status');

        // Record import + staging + berkas fisik hilang dari rekap...
        $this->assertDatabaseMissing('import_files', ['id' => $file->id]);
        $this->assertSame(0, ImportStagingRow::where('import_file_id', $file->id)->count());
        Storage::disk('local')->assertMissing($storedPath);

        // ...tetapi data transaksi yang sudah masuk TIDAK ikut terhapus
        // (konsisten dengan fungsi hapus di halaman Hasil Parsing).
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(1, SalesOrderItem::count());
    }

    public function test_file_yang_masih_diproses_tidak_bisa_dihapus_dari_rekap(): void
    {
        $file = $this->uploadOneOrder();
        $file->update(['status' => ImportFile::STATUS_PROCESSING]);

        $this->actingAs($this->operator)
            ->delete(route('recap.file.destroy', $file))
            ->assertSessionHasErrors('file');

        $this->assertDatabaseHas('import_files', ['id' => $file->id]);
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
