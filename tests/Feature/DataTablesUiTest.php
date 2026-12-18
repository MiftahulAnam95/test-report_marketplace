<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * Semua tabel data memakai DataTables (client-side): aset dimuat di layout,
 * inisialisasi otomatis untuk table-mkt, dan paginasi server diganti
 * (partials.pagination dihapus — kontrol pindah ke DataTables).
 */
class DataTablesUiTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin-dt@example.test');
    }

    public function test_layout_memuat_aset_datatables(): void
    {
        $html = $this->actingAs($this->admin)->get('/transaksi')->assertOk()->getContent();

        $this->assertStringContainsString('assets/vendor/datatables/dataTables.min.js', $html);
        $this->assertStringContainsString('assets/vendor/datatables/dataTables.bootstrap5.min.css', $html);
        $this->assertStringContainsString('assets/vendor/datatables/dataTables.bootstrap5.min.js', $html);
        $this->assertStringContainsString('assets/js/datatables.js', $html);
        // Hook inisialisasi: tabel utama tetap memakai kelas table-mkt.
        $this->assertStringContainsString('table-mkt', $html);
    }

    public function test_daftar_file_hasil_parsing_tanpa_paginasi_server(): void
    {
        $html = $this->actingAs($this->admin)->get('/hasil-parsing')->assertOk()->getContent();

        $this->assertStringNotContainsString('pagination-mkt', $html);
        $this->assertStringNotContainsString('partials.pagination', $html);
    }
}
