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

    public function test_init_datatables_dilewati_untuk_baris_empty_state(): void
    {
        $js = file_get_contents(base_path('public/assets/js/datatables.js'));

        // Guard di initTables: baris empty-state (satu baris berisi satu sel
        // colspan penuh) tidak diinit sebagai data — mencegah alert
        // "Requested unknown parameter" (datatables.net/tn/4) dan info
        // "Menampilkan 1 data" yang keliru pada tabel kosong.
        $this->assertStringContainsString(
            "bodyRows[0].children[0].hasAttribute('colspan')",
            $js,
            'datatables.js harus melewati init untuk baris empty-state (colspan)',
        );
        $this->assertStringContainsString('datatables.net/tn/4', $js);

        // Halaman rekap customer tanpa data merender baris empty-state colspan=13
        // (13 kolom) — inilah pemicu alert sebelum adanya guard tersebut.
        $html = $this->actingAs($this->admin)->get('/rekap-customer')->assertOk()->getContent();
        $this->assertStringContainsString('<td colspan="13"', $html);
        $this->assertStringContainsString('Belum ada data customer pada filter ini.', $html);
    }

    public function test_pengaturan_tabel_tanpa_alert_datatables(): void
    {
        $html = $this->actingAs($this->admin)->get('/pengaturan')->assertOk()->getContent();

        // Tabel Toko (diisi ShopBootstrap dari config) + tabel Pajak kosong
        // memakai baris empty-state statis colspan — inilah yang membuat
        // datatables.js melewati init (tidak ada alert tn/4).
        $this->assertStringContainsString('Bertamed', $html);
        $this->assertStringContainsString('<td colspan="7"', $html);
        $this->assertStringContainsString('Belum ada konfigurasi pajak.', $html);

        // Baris empty-state tabel Toko (defensif bila config/shops kosong).
        $blade = file_get_contents(base_path('resources/views/settings/index.blade.php'));
        $this->assertStringContainsString('<td colspan="5">Belum ada toko/akun marketplace.</td>', $blade);

        // Tabel 0 baris yang tetap diinit menampilkan teks kosong Indonesia,
        // bukan bawaan Inggris "No data available in table".
        $js = file_get_contents(base_path('public/assets/js/datatables.js'));
        $this->assertStringContainsString("emptyTable: 'Tidak ada data'", $js);
    }

    public function test_daftar_file_hasil_parsing_tanpa_paginasi_server(): void
    {
        $html = $this->actingAs($this->admin)->get('/hasil-parsing')->assertOk()->getContent();

        $this->assertStringNotContainsString('pagination-mkt', $html);
        $this->assertStringNotContainsString('partials.pagination', $html);
    }
}
