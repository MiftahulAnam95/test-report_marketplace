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

    public function test_tabel_tanpa_overflow_horizontal(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/app.css'));

        // .table-wrap tidak lagi membuat scroll horizontal; sel & header wrap.
        $this->assertDoesNotMatchRegularExpression('/\.table-wrap\s*\{[^}]*overflow-x/', $css);
        $this->assertMatchesRegularExpression('/\.table-mkt tbody td\s*\{[^}]*overflow-wrap: anywhere/', $css);
        $this->assertMatchesRegularExpression('/\.table-mkt thead th\s*\{[^}]*overflow-wrap: anywhere/', $css);

        // Tabel modal transaksi tidak memakai .table-responsive (overflow-x bawaan Bootstrap).
        $this->assertStringNotContainsString('table-responsive', (string) file_get_contents(public_path('assets/js/transactions.js')));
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
        // Catatan: /rekap-file & /rekap-customer tidak lagi punya dropdown filter
        // toko (dihapus dari pojok kanan atas — pilih toko lewat sidebar Rekap …),
        // jadi opsi <option value="…"> tidak dirender di halaman itu; nama toko
        // tetap tampil di judul saat sidebar membawa ?shop=….
        foreach (['/', '/transaksi', '/laporan-pajak'] as $url) {
            $this->get($url)->assertOk()->assertSee('<option value="bertamed"', false)->assertSee('Saimed');
        }
        $this->get('/rekap-file')->assertOk()->assertSee('Rekap Data Saimed');
        $rc = $this->get('/rekap-customer?shop=bertamed')->assertOk()->getContent();
        $this->assertStringNotContainsString('id="f-shop"', $rc, 'Dropdown Toko dihapus dari rekap-customer');
        $this->assertStringContainsString('Rekapan Transaksi Per Customer Bertamed', $rc, 'Nama toko tetap tampil di judul');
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
        $this->assertStringContainsString('Rekap Data Per File', $html);
        $this->assertStringContainsString('Rekap Data Per CS', $html);
        $this->assertStringContainsString('Rekap Data Bertamed', $html);
        $this->assertStringContainsString('Rekap Data Saimed', $html);
        $this->assertStringContainsString('Rekap CS Bertamed', $html);
        $this->assertStringContainsString('Rekap CS Saimed', $html);

        // Anak memakai kode toko di URL (slug 'siamed' tetap untuk kompatibilitas data lama).
        $this->assertStringContainsString('href="'.route('recap.file', ['shop' => 'bertamed']).'"', $html);
        $this->assertStringContainsString('href="'.route('recap.file', ['shop' => 'siamed']).'"', $html);
        $this->assertStringContainsString('href="'.route('recap.customer', ['shop' => 'bertamed']).'"', $html);
        $this->assertStringContainsString('href="'.route('recap.customer', ['shop' => 'siamed']).'"', $html);

        // Nama tampilan toko: Saimed (bukan Siamed) — dari config lewat bootstrap.
        // Dropdown toko di pojok kanan atas sudah dihapus; nama tampil via link sidebar.
        $this->assertStringNotContainsString('Siamed', $html);
        $this->assertStringContainsString('Rekap Data Saimed</span>', $html);

        // Aktif: tanpa filter toko → induk menyala; dengan ?shop=siamed → anak menyala.
        $this->assertMatchesRegularExpression('/<button[^>]*app-nav-group-btn is-active[^>]*aria-expanded="true"/', $html);
        $this->assertStringContainsString('<span class="nav-txt">Rekap Data Per File</span>', $html);
        $filtered = $this->get('/rekap-file?shop=siamed')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/<a class="app-nav-sub-link is-active" href="[^"]*shop=siamed[^"]*">.*?Rekap Data Saimed<\/span>/s', $filtered);
        $this->assertStringNotContainsString('app-nav-group-btn is-active', $filtered);

        // Ikon pada anak grup (file untuk rekap file, users untuk rekap customer).
        $this->assertMatchesRegularExpression('/<a class="app-nav-sub-link[^"]*" href="[^"]*shop=bertamed[^"]*">\s*<span class="nav-ico"/', $html);
        $this->assertMatchesRegularExpression('/<a class="app-nav-sub-link[^"]*" href="[^"]*rekap-customer[^"]*shop=bertamed[^"]*">\s*<span class="nav-ico"/', $html);
        // Label induk tidak turun baris (nowrap) + ikon anak aktif putih.
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertMatchesRegularExpression('/\.app-nav-group-btn \.nav-txt \{[^}]*white-space: nowrap/', $css);
        $this->assertStringContainsString('.app-nav-sub-link.is-active .nav-ico svg', $css);

        // Fitur buka/tutup dropdown submenu: tombol toggle + aria + sub tersembunyi saat tertutup.
        $this->assertStringContainsString('data-nav-toggle', $html);
        $this->assertStringContainsString('id="nav-sub-recap-file"', $html);
        $this->assertStringContainsString('app-nav-sub is-open', $html); // terbuka di halaman rekap
        $this->assertMatchesRegularExpression('/\.app-nav-sub \{[^}]*display: none/', $css);
        $this->assertStringContainsString('.app-nav-sub.is-open {', $css);
        $js = (string) file_get_contents(public_path('assets/js/app.js'));
        $this->assertStringContainsString("querySelectorAll('[data-nav-toggle]')", $js);
        $jsHasToggle = "setAttribute('aria-expanded', open ? 'false' : 'true')";
        $this->assertStringContainsString($jsHasToggle, $js);

        // Di luar halaman rekap (Dashboard) grup tertutup.
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/app-nav-group-btn"\s+data-nav-toggle aria-expanded="false"/', $home);
        $this->assertStringNotContainsString('app-nav-sub is-open', $home);
    }

    public function test_sidebar_item_dihapus_dan_disembunyikan(): void
    {
        $home = $this->get('/')->assertOk()->getContent();

        // Dihapus dari sidebar (halaman tetap ada di URL): Hasil Parsing & Dashboard Transaksi.
        $this->assertStringNotContainsString('title="Hasil Parsing"', $home);
        $this->assertStringNotContainsString('title="Dashboard Transaksi"', $home);
        $this->assertStringNotContainsString('/dashboard-transaksi', $home);

        // Disembunyikan sementara (dikomentari, bukan dihapus): Mapping Produk & Pengaturan.
        $this->assertStringNotContainsString('title="Mapping Produk"', $home);
        $this->assertStringNotContainsString('title="Pengaturan"', $home);

        // Konten Dashboard Transaksi yang dipindah ke Dashboard utama:
        // grafik Tren Retur, Cancel & Failed Delivery (canvas chartExceptions).
        // Panel dirender pada cabang data tidak kosong, jadi diverifikasi dari sumber blade-nya.
        $dashboardBlade = (string) file_get_contents(resource_path('views/dashboard/index.blade.php'));
        $this->assertStringContainsString('Tren Retur, Cancel &amp; Failed Delivery', $dashboardBlade);
        $this->assertStringContainsString('id="chartExceptions"', $dashboardBlade);

        // Item tersembunyi memang dikomentari di blade (mudah dikembalikan).
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString("// ['key' => 'mapping'", $layout);
        $this->assertStringContainsString("// ['key' => 'settings'", $layout);
        $this->assertStringNotContainsString("['key' => 'imports'", $layout);
        $this->assertStringNotContainsString("['key' => 'transactions-dashboard'", $layout);
    }

    public function test_sidebar_tidak_menampilkan_teks_versi_laravel_mysql(): void
    {
        $home = $this->get('/')->assertOk()->getContent();

        // Footer versi (Laravel x · MySQL db) dihapus dari sidebar.
        $this->assertStringNotContainsString('app-sidebar-foot', $home);
        $this->assertStringNotContainsString('app-sidebar-spacer', $home);
        $this->assertStringNotContainsString('· MySQL', $home);

        // CSS mati ikut dibersihkan.
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringNotContainsString('app-sidebar-foot', $css);
        $this->assertStringNotContainsString('app-sidebar-spacer', $css);
    }

    public function test_sidebar_desktop_bisa_ditutup_dengan_logo_mini(): void
    {
        $home = $this->get('/')->assertOk()->getContent();

        // Tombol collapse + dua logo (penuh & mini) di sidebar-head.
        $this->assertStringContainsString('data-sidebar-collapse', $home);
        $this->assertStringContainsString('brand-logo-full', $home);
        $this->assertStringContainsString('brand-logo-mini', $home);
        $this->assertStringContainsString('assets/img/logo-icon.png', $home);
        $this->assertFileExists(public_path('assets/img/logo-icon.png'));

        // CSS: state collapsed mengubah lebar sidebar, logo mini tampil, teks disembunyikan.
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertMatchesRegularExpression('/\.app-shell\.sidebar-collapsed \{ --mkt-sidebar-w/', $css);
        $this->assertStringContainsString('.app-shell.sidebar-collapsed .app-brand img.brand-logo-mini', $css);

        // JS: tombol toggle + persistensi localStorage.
        $js = (string) file_get_contents(public_path('assets/js/app.js'));
        $this->assertStringContainsString("querySelectorAll('[data-sidebar-collapse]')", $js);
        $this->assertStringContainsString('msm-sidebar-collapsed', $js);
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

    public function test_filter_bar_dashboard_melebar_memenuhi_card(): void
    {
        // Halaman Dashboard memakai modifier filter-fill agar isi bar (kolom
        // filter) meregang memenuhi seluruh lebar card sampai tombol Terapkan.
        $home = $this->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<form class="filter-bar filter-fill"', $home);
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('.filter-bar.filter-fill .f-item { flex: 1 1 0;', $css);
    }

    public function test_panel_penjualan_per_toko_memenuhi_lebar_penuh(): void
    {
        // Panel "Penjualan per Toko" adalah item terakhir chart-grid; tanpa
        // span-2 cell kanannya kosong (tampil setengah lebar). Panel hanya
        // dirender pada cabang data tidak kosong — diverifikasi dari blade-nya.
        $blade = (string) file_get_contents(resource_path('views/dashboard/index.blade.php'));
        $this->assertMatchesRegularExpression(
            '/<div class="panel span-2">\s*<div class="panel-head">\s*<span class="panel-ico"><x-icon name="wallet" \/><\/span>\s*<div><h2 class="panel-title">Penjualan per Toko</',
            $blade,
            'Panel Penjualan per Toko harus memakai span-2 (lebar penuh)',
        );
    }

    public function test_chart_dashboard_mengisi_panel_tanpa_ruang_kosong(): void
    {
        // Panel chart pada chart-grid meregang mengisi tinggi baris grid (yang
        // mengikuti panel tertinggi, mis. tabel Customer Teratas) — tidak ada
        // ruang kosong di bawah chart dan chart tampil terpusat.
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('.chart-grid .panel { display: flex; flex-direction: column; }', $css);
        $this->assertStringContainsString('.chart-grid .panel > .panel-body { flex: 1;', $css);
        $this->assertStringContainsString('.chart-grid .panel > .panel-body > .chart-box { flex: 1; height: auto;', $css);
        $this->assertStringContainsString('.chart-grid .panel > .panel-body > .chart-box.sm { min-height: 220px; }', $css);
    }

    public function test_dashboard_mobile_stat_grid_filter_dan_tabel(): void
    {
        // Mobile (<=760px): 5 kartu statistik tidak boleh dipaksa 5 kolom oleh
        // inline style (inline mengalahkan media query) — grid 2 kolom + kartu
        // terakhir selebar penuh, kartu dipadatkan.
        $stats = (string) file_get_contents(resource_path('views/dashboard/partials/stats.blade.php'));
        $this->assertStringContainsString('class="stat-grid cols-5"', $stats);
        $this->assertStringNotContainsString('grid-template-columns:repeat(5', $stats, 'Inline 5 kolom dihapus dari partial stats');
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('.stat-grid.cols-5 { grid-template-columns: repeat(5, minmax(0, 1fr)); }', $css);
        $this->assertStringContainsString('.stat-grid, .stat-grid.cols-4, .stat-grid.cols-5, .stat-grid.cols-6 { grid-template-columns: repeat(2, minmax(0, 1fr)); }', $css);
        $this->assertStringContainsString('.stat-grid.cols-5 .stat-card:last-child { grid-column: span 2; }', $css);
        // Filter dashboard di mobile: 2 kolom + baris tombol selebar penuh.
        $this->assertStringContainsString('.filter-bar.filter-fill .f-item { flex: 1 1 calc(50% - 5px); min-width: 0; }', $css);
        $this->assertStringContainsString('.filter-bar.filter-fill > .d-flex { flex: 1 1 100%; }', $css);
        // Tabel lebar dashboard boleh digeser horizontal di mobile (bukan terjepit).
        $this->assertStringContainsString('.table-scroll-mobile { overflow-x: auto;', $css);
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt:not([data-dt-scroll-x]) { table-layout: auto !important; min-width: 640px !important; }', $css);
        $blade = (string) file_get_contents(resource_path('views/dashboard/index.blade.php'));
        $this->assertStringContainsString('table-wrap table-scroll-mobile', $blade);
        // Chart mobile: font & legend lebih kecil (dashboard.js).
        $js = (string) file_get_contents(public_path('assets/js/dashboard.js'));
        $this->assertStringContainsString('var isMobile = window.innerWidth <= 760;', $js);
        $this->assertStringContainsString('boxWidth: isMobile ? 10 : 14', $js);
    }

    public function test_tampilan_mobile_semua_halaman(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/app.css'));

        // Drawer sidebar mobile (<=1024px): lebar dibatasi viewport +
        // backdrop redup yang menutup drawer saat diklik.
        $this->assertStringContainsString('width: min(268px, 85vw);', $css);
        $this->assertStringContainsString('.sidebar-backdrop.is-visible { opacity: 1; pointer-events: auto; }', $css);
        $layout = (string) file_get_contents(resource_path('views/layouts/app.blade.php'));
        $this->assertStringContainsString('class="sidebar-backdrop" id="sidebarBackdrop"', $layout);
        $appJs = (string) file_get_contents(public_path('assets/js/app.js'));
        $this->assertStringContainsString('sidebarBackdrop', $appJs);
        $this->assertStringContainsString('setSidebarOpen', $appJs);
        // Tombol grup dropdown sidebar (mis. Rekap Data Per File) TIDAK boleh
        // menutup drawer saat membuka submenu — hanya tautan <a> yang menutup.
        $this->assertStringContainsString("a.app-nav-link, .app-nav-sub-link", $appJs);
        $this->assertStringNotContainsString("querySelectorAll('.app-nav-link, .app-nav-sub-link')", $appJs);

        // Nama/role user topbar: !important menimpa .d-block Bootstrap agar
        // benar-benar sembunyi di mobile; di tablet nama satu baris ellipsis.
        $this->assertStringContainsString('.topbar-user-name, .topbar-user-role { display: none !important; }', $css);
        $this->assertStringContainsString('.topbar-user-name { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 150px; }', $css);
        $this->assertStringContainsString('.topbar-user-role { display: none !important; }', $css);

        // Pencarian topbar tetap tampil & menyusut di mobile (bukan disembunyikan).
        $this->assertStringContainsString('.topbar-search { display: block; flex: 1 1 auto; min-width: 0; max-width: none; }', $css);

        // Input 16px di mobile mencegah zoom otomatis iOS saat fokus.
        $this->assertStringContainsString('.date-range-btn, .dr-date input { font-size: 16px; }', $css);
        // Target sentuh tombol utama lebih lega.
        $this->assertStringContainsString('.btn:not(.btn-sm) { min-height: 42px; }', $css);

        // Kartu filter Detail Rekap File bertumpuk satu kolom di mobile;
        // filter bar umum 2 kolom + tombol selebar penuh; kv satu kolom.
        $this->assertStringContainsString('.filter-card-row { grid-template-columns: 1fr; }', $css);
        $this->assertStringContainsString('.filter-bar .f-item { flex: 1 1 calc(50% - 5px); min-width: 0; }', $css);
        $this->assertStringContainsString('.kv { grid-template-columns: 1fr; }', $css);

        // Tabel lebar semua halaman bisa digeser horizontal di mobile
        // (kelas table-scroll-mobile; varian wide untuk 11–13 kolom).
        $this->assertStringContainsString('.table-scroll-mobile.wide .table-mkt:not([data-dt-scroll-x]) { min-width: 860px !important; }', $css);
        $this->assertStringContainsString('table-wrap table-scroll-mobile wide', (string) file_get_contents(resource_path('views/customers/index.blade.php')));
        $this->assertStringContainsString('table-wrap table-scroll-mobile wide', (string) file_get_contents(resource_path('views/imports/index.blade.php')));

        // Tabel customer mobile: lebar minimum eksplisit per kolom (13 kolom
        // Daftar Customer + 9 kolom Detail) agar kolom tidak terjepit tidak
        // rata oleh lebar inline DataTables; Total Nominal rata kanan di
        // mobile mengikuti isinya; tombol Aksi icon-only dengan label aksesibel.
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt.table-customer { table-layout: auto !important; min-width: 1060px !important; }', $css);
        $this->assertStringContainsString('.table-mkt.table-customer th:nth-child(3), .table-mkt.table-customer td:nth-child(3) { min-width: 104px; white-space: normal; overflow-wrap: normal; word-break: normal; }', $css);
        $this->assertStringContainsString('.table-mkt.table-customer th:nth-child(11), .table-mkt.table-customer td:nth-child(11) { min-width: 124px; text-align: right; white-space: nowrap; }', $css);
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt.table-detail-customer { table-layout: auto !important; min-width: 820px !important; }', $css);
        $this->assertStringContainsString('.table-mkt.table-detail-customer th:nth-child(2), .table-mkt.table-detail-customer td:nth-child(2) { min-width: 150px; white-space: nowrap; overflow-wrap: normal; word-break: normal; }', $css);
        $custIndexBlade = (string) file_get_contents(resource_path('views/customers/index.blade.php'));
        // Search Cari Username rata kiri khusus mobile (desktop tetap kanan
        // lewat margin-left:auto .panel-actions).
        $this->assertStringContainsString('.panel-actions-customer-search { margin-left: 0; justify-content: flex-start; }', $css);
        $this->assertStringContainsString('class="panel-actions panel-actions-customer-search"', $custIndexBlade);
        $this->assertStringContainsString('title="Detail customer"', $custIndexBlade);
        $this->assertStringContainsString('aria-label="Detail customer ', $custIndexBlade);
        $this->assertStringNotContainsString('<x-icon name="eye" /> Detail</a>', $custIndexBlade);
        $custDetailBlade = (string) file_get_contents(resource_path('views/customers/detail.blade.php'));
        $this->assertStringContainsString('title="Buka detail pesanan"', $custDetailBlade);
        $this->assertStringNotContainsString('>Buka</a>', $custDetailBlade);

        // Tabel Komponen Nilai Penjualan (Lapor Pajak) mobile: layout fixed
        // dengan lebar kolom eksplisit agar badge status yang panjang tidak
        // melebar berlebihan; badge boleh membungkus dua baris.
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt.table-tax-components { table-layout: fixed !important; min-width: 648px !important; }', $css);
        $this->assertStringContainsString('.table-mkt.table-tax-components th:nth-child(3), .table-mkt.table-tax-components td:nth-child(3) { width: 140px; text-align: right; white-space: nowrap; }', $css);
        $this->assertStringContainsString('.table-mkt.table-tax-components .badge-mkt { white-space: normal; max-width: 100%; }', $css);
        $this->assertStringContainsString('class="table-mkt table-tax-components"', (string) file_get_contents(resource_path('views/reports/tax.blade.php')));

        // Tabel Log Aktivitas mobile: layout fixed dengan lebar kolom
        // eksplisit agar kolom Keterangan yang panjang tidak mendominasi.
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt.table-activity-log { table-layout: fixed !important; min-width: 800px !important; }', $css);
        $this->assertStringContainsString('.table-mkt.table-activity-log th:nth-child(1), .table-mkt.table-activity-log td:nth-child(1) { width: 150px; white-space: nowrap; }', $css);
        $this->assertStringContainsString('.table-mkt.table-activity-log th:nth-child(5), .table-mkt.table-activity-log td:nth-child(5) { width: 136px; overflow-wrap: anywhere; }', $css);
        $this->assertStringContainsString('class="table-mkt table-activity-log"', (string) file_get_contents(resource_path('views/reports/activity.blade.php')));

        // Tabel File Terbaru (Dashboard) mobile: layout fixed lebar kolom
        // eksplisit; tombol aksi Rekap Per File ditumpuk vertikal center.
        $this->assertStringContainsString('.table-scroll-mobile .table-mkt.table-dashboard-files { table-layout: fixed !important; min-width: 860px !important; }', $css);
        $this->assertStringContainsString('.table-mkt.table-dashboard-files th:nth-child(2), .table-mkt.table-dashboard-files td:nth-child(2) { width: 124px; white-space: nowrap; }', $css);
        $this->assertStringContainsString('class="table-mkt table-dashboard-files"', (string) file_get_contents(resource_path('views/dashboard/index.blade.php')));
        $this->assertStringContainsString('table-wrap table-scroll-mobile', (string) file_get_contents(resource_path('views/reports/recap-file.blade.php')));
        $this->assertStringContainsString('table-wrap table-scroll-mobile', (string) file_get_contents(resource_path('views/reports/partials/file-history-table.blade.php')));
        $this->assertStringContainsString('table-wrap table-scroll-mobile', (string) file_get_contents(resource_path('views/transactions/index.blade.php')));
        $this->assertStringContainsString('table-scroll-mobile', (string) file_get_contents(public_path('assets/js/transactions.js')));

        // Audit menyeluruh: tidak ada lagi kartu statistik inline-style di
        // halaman lain (Customers & Detail Hasil Parsing).
        $custBlade = (string) file_get_contents(resource_path('views/customers/index.blade.php'));
        $this->assertStringContainsString('class="stat-grid cols-5"', $custBlade);
        $this->assertStringNotContainsString('grid-template-columns:repeat(5', $custBlade);
        $showBlade = (string) file_get_contents(resource_path('views/imports/show.blade.php'));
        $this->assertStringNotContainsString('grid-template-columns:repeat(6', $showBlade);
        $this->assertStringContainsString('class="stat-grid cols-6 mt-3 mb-0"', $showBlade);

        // Wrapper tabel yang sebelumnya polos kini ikut bisa digeser di mobile.
        $dashBlade = (string) file_get_contents(resource_path('views/dashboard/index.blade.php'));
        $this->assertGreaterThanOrEqual(3, substr_count($dashBlade, 'table-wrap table-scroll-mobile'));
        $this->assertGreaterThanOrEqual(2, substr_count((string) file_get_contents(resource_path('views/settings/index.blade.php')), 'table-wrap table-scroll-mobile'));
        $this->assertGreaterThanOrEqual(2, substr_count((string) file_get_contents(resource_path('views/reports/tax.blade.php')), 'table-wrap table-scroll-mobile'));

        // Halaman tidak bergeser horizontal: body dikunci overflow-x clip
        // (sticky topbar tetap jalan), chart tidak melebar melewati panel,
        // dan geseran horizontal di tabel tidak menyeret halaman.
        $this->assertStringContainsString('overflow-x: clip;', $css);
        $this->assertStringContainsString('.chart-grid { grid-template-columns: minmax(0, 1fr); }', $css);
        $this->assertStringContainsString('.chart-grid .panel { min-width: 0; }', $css);
        $this->assertStringContainsString('.chart-box canvas { max-width: 100%; }', $css);
        $this->assertStringContainsString('overscroll-behavior-x: contain;', $css);
    }

    public function test_page_head_dashboard_terpusat_vertikal(): void
    {
        // Ikon header Dashboard sejajar tengah terhadap blok judul+subjudul
        // (varian .page-head-center), bukan menempel di atas.
        $css = (string) file_get_contents(public_path('assets/css/app.css'));
        $this->assertStringContainsString('.page-head.page-head-center { align-items: center; }', $css);
        // Semua halaman: blok teks page-head menyusut di baris yang sama
        // dengan ikon (tidak turun baris di layar sempit).
        $this->assertStringContainsString('.page-head > div:not(.page-head-actions) { flex: 1 1 0; min-width: 0; }', $css);
        $blade = (string) file_get_contents(resource_path('views/dashboard/index.blade.php'));
        $this->assertStringContainsString('class="page-head page-head-center"', $blade);
        // Ikon + judul dikelompokkan satu flex row align-center agar ikon
        // selalu di tengah terhadap blok judul (seperti tombol aksi di
        // page-head-actions), bukan turun baris/menempel atas.
        $this->assertStringContainsString('.page-head-main { display: flex; align-items: center; gap: 14px; min-width: 0; }', $css);
        $this->assertStringContainsString('class="page-head-main"', $blade);
        $this->assertStringContainsString('class="page-head-text"', $blade);
    }
}
