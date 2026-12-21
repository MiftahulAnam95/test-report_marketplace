<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\Setting;
use App\Models\User;
use App\Services\Import\ImportService;
use Tests\TestCase;

class SettingsParamsTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
    }

    public function test_form_parameter_import_menyimpan_chunk_worker_dan_catatan(): void
    {
        $this->actingAs($this->admin)->put('/pengaturan/aplikasi', [
            'group' => 'import', 'import_chunk_size' => 250, 'import_workers' => 4, 'import_note' => 'Upload tiap tanggal 3',
        ])->assertRedirect();

        $this->assertSame('250', Setting::where('key', 'import.chunk_size')->value('value'));
        $this->assertSame('4', Setting::where('key', 'import.workers')->value('value'));
        $this->assertSame('Upload tiap tanggal 3', Setting::where('key', 'import.note')->value('value'));
        $this->assertSame(250, Setting::intValue('import.chunk_size', 500, 50, 5000));
        $this->assertSame(4, Setting::intValue('import.workers', 3, 1, 16));

        // Nilai tetap tersimpan & terpakai; UI form "Parameter Import" sudah
        // dihapus dari halaman Pengaturan (bagian Sistem & Integrasi dihapus).
        $this->actingAs($this->admin)->get('/pengaturan')->assertOk()->assertDontSee('Parameter Import');
    }

    public function test_validasi_batas_parameter_import_dan_fallback_nilai_tidak_valid(): void
    {
        $this->actingAs($this->admin)->put('/pengaturan/aplikasi', [
            'import_chunk_size' => 10, 'import_workers' => 2, 'import_note' => '',
        ])->assertSessionHasErrors('import_chunk_size');
        $this->actingAs($this->admin)->put('/pengaturan/aplikasi', [
            'import_chunk_size' => 500, 'import_workers' => 99, 'import_note' => '',
        ])->assertSessionHasErrors('import_workers');
        $this->assertSame(0, Setting::count());

        // Nilai di DB yang rusak/tidak valid jatuh ke default config.
        Setting::create(['key' => 'import.chunk_size', 'value' => 'bukan-angka', 'group' => 'import']);
        $this->assertSame(500, Setting::intValue('import.chunk_size', 500, 50, 5000));
        Setting::updateOrCreate(['key' => 'import.chunk_size'], ['value' => '999999', 'group' => 'import']);
        $this->assertSame(5000, Setting::intValue('import.chunk_size', 500, 50, 5000));
    }

    public function test_setting_chunk_size_dipakai_saat_import_berjalan(): void
    {
        Setting::create(['key' => 'import.chunk_size', 'value' => '50', 'group' => 'import']);

        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = $this->orderRow('SC'.$i);
        }
        $file = app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), $rows, 'Setting.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->admin,
        );

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        // 120 baris / chunk 50 dari setting = 3 chunk job.
        $this->assertSame(3, $file->jobs()->where('job_type', 'chunk')->count());
    }

    public function test_tombol_hapus_record_import_tampil_dan_form_konfirmasi_tanpa_inline_js(): void
    {
        $file = app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('H1')], 'Hapus.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->admin,
        );

        $html = $this->actingAs($this->admin)->get('/hasil-parsing/'.$file->id)->assertOk()->getContent();
        $this->assertStringContainsString('data-confirm=', $html);
        $this->assertStringContainsString('Hapus Record', $html);
        $this->assertStringNotContainsString('onclick=', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // Staff tidak melihat tombol hapus.
        $staff = $this->makeUser(User::ROLE_STAFF, 'staff@example.test');
        $this->actingAs($staff)->get('/hasil-parsing/'.$file->id)->assertOk()->assertDontSee('Hapus Record');
    }

    public function test_modal_mapping_punya_tombol_cari_adapter(): void
    {
        $html = $this->actingAs($this->admin)->get('/mapping-produk')->assertOk()->getContent();
        $this->assertStringContainsString('data-search-url=', $html);
        $this->assertStringContainsString('mmSearchBtn', $html);
        $this->assertStringNotContainsString('onclick=', $html);
    }
}
