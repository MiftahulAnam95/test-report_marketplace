<?php

namespace Tests\Feature;

use App\Models\MarketplaceAccount;
use App\Models\Shop;
use App\Support\Icons;
use Tests\TestCase;

/**
 * Dua perbaikan tampilan/data:
 *  1. Ikon <svg> di tombol & kartu bulan punya ukuran tetap (tanpa itu <svg>
 *     tampil 300x150 px dan tombol membesar seperti screenshot).
 *  2. Tabel `shops` diisi otomatis dari config bila kosong, sehingga pilihan
 *     Toko di form Upload / filter tidak kosong walau seeder belum pernah jalan.
 */
class ButtonIconsAndShopBootstrapTest extends TestCase
{
    public function test_svg_ikon_memiliki_ukuran_default_dan_atribut_stroke(): void
    {
        $svg = Icons::svg('upload');
        $this->assertStringStartsWith('<svg ', $svg);
        $this->assertStringContainsString('width="1em"', $svg);
        $this->assertStringContainsString('height="1em"', $svg);
        $this->assertStringContainsString('fill="none"', $svg);
        $this->assertStringContainsString('stroke="currentColor"', $svg);
        $this->assertStringContainsString('viewBox="0 0 24 24"', $svg);

        // Class opsional tetap dipasang.
        $this->assertStringContainsString('class="ico-x"', Icons::svg('check', 'ico-x'));
    }

    public function test_css_memberi_ukuran_ikon_pada_tombol_dan_kartu_bulan(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertMatchesRegularExpression('/\.btn svg \{[^}]*width: 16px;[^}]*height: 16px;/', $css);
        $this->assertMatchesRegularExpression('/\.btn-sm svg \{[^}]*width: 14px;[^}]*height: 14px;/', $css);
        $this->assertMatchesRegularExpression('/\.month-dot svg \{[^}]*width: 13px;[^}]*height: 13px;/', $css);
        $this->assertMatchesRegularExpression('/\.btn \{[^}]*display: inline-flex;[^}]*gap: 7px;/', $css);
    }

    public function test_upload_form_mengisi_toko_dari_config_bila_tabel_shops_kosong(): void
    {
        $this->assertSame(0, Shop::count());

        $response = $this->get('/upload');
        $response->assertOk();
        // Seeder config: Bertamed & Saimed muncul sebagai pilihan, bukan hanya "— Pilih toko —".
        $response->assertSee('<option value="bertamed"', false);
        $response->assertSee('<option value="siamed"', false);
        $response->assertSee('Bertamed');
        $response->assertSee('Saimed');
        $response->assertDontSee('Daftar toko belum tersedia');

        $this->assertSame(2, Shop::count());
        $this->assertSame(2, MarketplaceAccount::count());
        $this->assertDatabaseHas('marketplace_accounts', ['account_key' => 'bertamed-shopee', 'marketplace' => 'shopee']);
        $this->assertDatabaseHas('marketplace_accounts', ['account_key' => 'siamed-shopee', 'marketplace' => 'shopee']);
    }

    public function test_shops_yang_sudah_ada_tidak_ditimpa_atau_diduplikasi(): void
    {
        $this->seedBertamed();
        $this->assertSame(1, Shop::count());

        $this->get('/upload')->assertOk();

        // Toko kustom tetap satu-satunya; bootstrap tidak menambah apa pun bila tabel sudah terisi.
        $this->assertSame(1, Shop::count());
        $this->assertSame('Bertamed', Shop::first()->name);
        $this->assertSame(1, MarketplaceAccount::count());
    }

    public function test_filter_toko_di_halaman_laporan_ikut_terisi_walau_seeder_belum_jalan(): void
    {
        foreach (['/', '/rekap-file', '/rekap-customer', '/transaksi', '/laporan-pajak'] as $url) {
            $this->get($url)->assertOk()->assertSee('<option value="bertamed"', false)->assertSee('Saimed');
        }
        $this->assertSame(2, Shop::count());
    }

    public function test_halaman_pengaturan_menampilkan_toko_dari_bootstrap(): void
    {
        $this->get('/pengaturan')->assertOk()->assertSee('Bertamed')->assertSee('Saimed')->assertSee('Saimed — Shopee');
        $this->assertSame(2, Shop::count());
    }

    public function test_sidebar_rekap_dipisah_per_toko_dan_nama_toko_saimed(): void
    {
        $html = $this->get('/rekap-file')->assertOk()->getContent();

        // Grup induk + anak per toko (label dari config marketplace.shops).
        $this->assertStringContainsString('Rekap data per file', $html);
        $this->assertStringContainsString('Rekap data per Customer', $html);
        $this->assertStringContainsString('Rekap data file Bertamed', $html);
        $this->assertStringContainsString('Rekap data file Saimed', $html);
        $this->assertStringContainsString('Rekap data CS Bertamed', $html);
        $this->assertStringContainsString('Rekap data CS Saimed', $html);

        // Anak memakai kode toko di URL (slug 'siamed' tetap untuk kompatibilitas data lama).
        $this->assertStringContainsString('href="'.route('recap.file', ['shop' => 'bertamed']).'"', $html);
        $this->assertStringContainsString('href="'.route('recap.file', ['shop' => 'siamed']).'"', $html);
        $this->assertStringContainsString('href="'.route('recap.customer', ['shop' => 'bertamed']).'"', $html);
        $this->assertStringContainsString('href="'.route('recap.customer', ['shop' => 'siamed']).'"', $html);

        // Nama tampilan toko: Saimed (bukan Siamed) — dari config lewat bootstrap.
        $this->assertStringNotContainsString('Siamed', $html);
        $this->assertStringContainsString('>Saimed<', $html);

        // Aktif: tanpa filter toko → induk menyala; dengan ?shop=siamed → anak menyala.
        $this->assertMatchesRegularExpression('/<a class="app-nav-link is-active" href="[^"]*rekap-file[^"]*">.*?<span>Rekap data per file<\/span>/s', $html);
        $filtered = $this->get('/rekap-file?shop=siamed')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<a class="app-nav-sub-link is-active" href="[^"]*shop=siamed[^"]*">Rekap data file Saimed<\/a>/', $filtered);
        $this->assertDoesNotMatchRegularExpression('/<a class="app-nav-link is-active" href="[^"]*rekap-file[^"]*">.*?<span>Rekap data per file<\/span>/s', $filtered);
    }

    public function test_env_example_dan_seeder_toko_idempoten(): void
    {
        // Menjalankan seeder dua kali tidak menggandakan toko/akun.
        $seeder = new \Database\Seeders\ShopMarketplaceSeeder();
        $seeder->run();
        $seeder->run();
        $this->assertSame(2, Shop::count());
        $this->assertSame(2, MarketplaceAccount::count());
    }
}
