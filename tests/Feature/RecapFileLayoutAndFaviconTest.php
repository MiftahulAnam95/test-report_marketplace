<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * Halaman Rekap per File: urutan section sesuai desain
 * (Daftar Periode Upload → kartu statistik → Rekap File Periode)
 * dan favicon memakai logo sistem.
 */
class RecapFileLayoutAndFaviconTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
    }

    public function test_urutan_section_rekap_file_daftar_periode_lalu_kartu_statistik(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10')->assertOk()->getContent();

        $posDaftar = strpos($html, 'Daftar Periode Upload');
        $posKartu = strpos($html, '<div class="stat-grid"');
        $posRekap = strpos($html, 'Rekap File Periode:');

        $this->assertNotFalse($posDaftar, 'panel Daftar Periode Upload harus tampil');
        $this->assertNotFalse($posKartu, 'kartu statistik (stat-grid) harus tampil');
        $this->assertNotFalse($posRekap, 'panel Rekap File Periode harus tampil');
        // Desain terbaru: kartu statistik pindah ke BAWAH Daftar Periode Upload,
        // tepat di atas panel Rekap File Periode.
        $this->assertLessThan($posKartu, $posDaftar, 'Daftar Periode Upload harus sebelum kartu statistik');
        $this->assertLessThan($posRekap, $posKartu, 'kartu statistik harus sebelum Rekap File Periode');

        // Kartu tetap memuat 5 statistik utama.
        foreach (['Total Transaksi', 'Success', 'Cancel', 'Return', 'Failed'] as $label) {
            $this->assertStringContainsString('stat-label">' . $label . '<', $html);
        }
    }

    public function test_favicon_memakai_logo_sistem(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file')->assertOk()->getContent();
        $this->assertStringContainsString('assets/img/favicon.png', $html);

        $path = public_path('assets/img/favicon.png');
        $this->assertFileExists($path);
        $bytes = (string) file_get_contents($path);
        $this->assertNotSame('', $bytes, 'favicon tidak boleh kosong');
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8), 'favicon harus berformat PNG');
        // Logo sistem (bukan ikon default lama yang hanya ~2 KB).
        $this->assertGreaterThan(5000, strlen($bytes), 'favicon harus berupa logo PNG yang sebenarnya');
    }
}
