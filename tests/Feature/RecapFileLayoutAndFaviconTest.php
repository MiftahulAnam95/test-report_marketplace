<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

/**
 * Halaman Rekap Per File: urutan section sesuai desain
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

    public function test_sidebar_tanpa_tab_upload_dan_tombol_upload_prefill(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file?shop=bertamed&year=2026&month=10')->assertOk()->getContent();

        // Tab "Upload File" tidak ada di sidebar — akses lewat tombol kontekstual.
        $this->assertStringNotContainsString('Upload File</span>', $html);

        // Tombol "Upload File Sekarang" membawa toko + periode bulan terpilih (Bertamed – Oktober 2026).
        $this->assertStringContainsString('Upload File Sekarang', $html);
        $this->assertMatchesRegularExpression('/href="[^"]*\/upload\?[^"]*period_start=2026-10-01[^"]*period_end=2026-10-31[^"]*shop=bertamed/', $html);

        // Halaman upload: toko + periode mulai/akhir otomatis terpilih dari query.
        $upload = $this->actingAs($this->admin)->get('/upload?shop=bertamed&period_start=2026-10-01&period_end=2026-10-31')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<option value="bertamed"[^>]*selected/', $upload);
        $this->assertStringContainsString('id="period_start" name="period_start" value="2026-10-01"', $upload);
        $this->assertStringContainsString('id="period_end" name="period_end" value="2026-10-31"', $upload);
    }

    public function test_daftar_periode_upload_carousel_5_kartu_dengan_tombol(): void
    {
        $html = $this->actingAs($this->admin)->get('/rekap-file?year=2026&month=10')->assertOk()->getContent();

        // Tombol geser (‹ ›) di kiri/kanan track, prev mulai dalam keadaan disabled.
        $this->assertStringContainsString('type="button" id="monthsPrev"', $html);
        $this->assertStringContainsString('type="button" id="monthsNext"', $html);
        $this->assertMatchesRegularExpression('/id="monthsPrev"[^>]*disabled/', $html);
        $this->assertStringNotContainsString('id="monthsNext" disabled', $html);

        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        // Track horizontal scroll + kartu selebar 5 per layar (bukan grid 6/4/2).
        $this->assertMatchesRegularExpression('/\.months-track \{[^}]*overflow-x: auto/', $css);
        $this->assertMatchesRegularExpression('/\.months-track \.month-card \{[^}]*calc\(\(100% - 48px\) \/ 5\)/', $css);
        $this->assertStringContainsString('.months-track::-webkit-scrollbar', $css);
        $this->assertDoesNotMatchRegularExpression('/\.months-track \{[^}]*grid-template-columns/', $css);
        // flex-basis 0 agar track selalu muat di baris yang sama dengan tombol‹ ›
        // (bukan wrap: tombol jadi baris sendiri di atas/bawah kartu).
        $this->assertMatchesRegularExpression('/\.months-track \{[^}]*flex: 1 1 0/', $css);

        // Dropdown "Pilih Tahun Periode" di bawah teks panel: tahun sekarang ±3.
        $this->assertStringContainsString('Pilih Tahun Periode', $html);
        $this->assertStringContainsString('id="yearPeriod"', $html);
        $this->assertMatchesRegularExpression('/id="yearPeriod"[^>]*data-auto-submit/', $html);
        $yNow = (int) now()->year;
        $this->assertStringContainsString('value="' . ($yNow - 3) . '"', $html);
        $this->assertStringContainsString('value="' . ($yNow + 3) . '"', $html);
        $this->assertStringContainsString('value="' . $yNow . '" selected', $html);
        // Pilihan tahun (pill) lama dihapus dari bawah kartu.
        $this->assertStringNotContainsString('year-pill', $html);
        $this->assertStringNotContainsString('year-pills', $html);
        // Navigasi bulan tetap ada (prev/next month).
        $this->assertStringContainsString('months-nav', $html);

        // Logika geser ada di app.js (tanpa inline script — CSP).
        $js = (string) file_get_contents(public_path('assets/js/app.js'));
        $this->assertStringContainsString("getElementById('monthsPrev')", $js);
        $this->assertStringContainsString("getElementById('monthsNext')", $js);
        $this->assertStringContainsString('mTrack.scrollBy({ left: -mTrack.clientWidth', $js);
        $this->assertStringContainsString('mTrack.scrollBy({ left: mTrack.clientWidth', $js);
        // Auto-scroll ke kartu bulan terpilih saat halaman dibuka.
        $this->assertStringContainsString("querySelector('.month-card.is-active')", $js);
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
