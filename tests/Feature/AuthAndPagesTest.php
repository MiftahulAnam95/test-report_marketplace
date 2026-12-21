<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\MarketplaceAccount;
use App\Models\ProductMarketplaceMapping;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Login lokal sudah dihapus (menunggu SSO): aplikasi harus bisa dipakai tanpa
 * langkah login, tetapi role, tabel users, middleware EnsureRole, dan audit
 * log tetap berjalan dan siap dipakai SSO nanti.
 */
class AuthAndPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
    }

    public function test_tanpa_login_semua_halaman_internal_bisa_dibuka(): void
    {
        foreach (['/', '/upload', '/hasil-parsing', '/dashboard-transaksi', '/transaksi', '/rekap-file', '/rekap-customer', '/mapping-produk', '/laporan-pajak', '/log-aktivitas', '/pengaturan'] as $url) {
            $this->get($url)->assertOk();
        }
        // Pengguna lokal sementara tidak pernah disimpan ke database.
        $this->assertDatabaseCount('users', 0);
    }

    public function test_rute_login_dan_logout_sudah_dihapus(): void
    {
        $this->assertFalse(Route::has('login'));
        $this->assertFalse(Route::has('login.submit'));
        $this->assertFalse(Route::has('logout'));

        $this->get('/login')->assertNotFound();
        $this->post('/login', ['email' => 'admin@example.test', 'password' => 'rahasia123'])->assertNotFound();
        $this->post('/logout')->assertNotFound();
    }

    public function test_topbar_menampilkan_pengguna_lokal_tanpa_tombol_keluar(): void
    {
        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('Miftahul Anam');
        $response->assertDontSee('Keluar');
        $response->assertDontSee('action="'.url('/logout').'"', false);
        $response->assertSee('Login dinonaktifkan sementara');
    }

    public function test_pengguna_lokal_adalah_super_admin_dan_bisa_ubah_pengaturan_tanpa_login(): void
    {
        $this->put('/pengaturan/aplikasi', ['key' => 'import.note', 'value' => 'ok', 'group' => 'import'])
            ->assertRedirect();
        $this->assertDatabaseHas('settings', ['key' => 'import.note', 'value' => 'ok']);

        $this->post('/pengaturan/pengguna', [
            'name' => 'Staf Baru', 'email' => 'stafbaru@example.test', 'password' => 'rahasia123', 'role' => 'staff',
        ])->assertRedirect();
        $created = User::where('email', 'stafbaru@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_STAFF, $created->role);
        $this->assertDatabaseHas('activity_logs', ['action' => 'data_change', 'subject_id' => $created->id, 'user_id' => null, 'user_name' => 'Miftahul Anam']);
    }

    public function test_upload_lewat_http_tanpa_login_tercatat_atas_nama_pengguna_lokal(): void
    {
        $upload = $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('NL1')], 'Order.all.tanpa-login.xlsx');

        $response = $this->post('/upload', [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'file' => $upload,
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonStructure(['id', 'status', 'redirect']);
        $file = ImportFile::findOrFail($response->json('id'));
        $this->assertNull($file->uploaded_by);
        $this->assertSame('Miftahul Anam', $file->uploaded_by_name);
        $this->assertDatabaseHas('activity_logs', ['action' => 'upload_file', 'subject_id' => $file->id, 'user_id' => null, 'user_name' => 'Miftahul Anam']);
        $this->assertDatabaseHas('activity_logs', ['action' => 'import_completed', 'subject_id' => $file->id]);
    }

    public function test_mode_sso_tanpa_pengguna_menolak_akses(): void
    {
        config(['marketplace.auth.mode' => 'sso']);
        $this->get('/')->assertForbidden();
        $this->get('/', ['Accept' => 'application/json'])->assertUnauthorized();
    }

    public function test_pengguna_nonaktif_tetap_ditolak(): void
    {
        $staff = $this->makeUser(User::ROLE_STAFF, 'staff@example.test', false);
        $this->actingAs($staff)->get('/')->assertForbidden();
    }

    public function test_semua_role_bisa_membuka_halaman_baca(): void
    {
        $staff = $this->makeUser(User::ROLE_STAFF, 'staff@example.test');
        foreach (['/', '/upload', '/hasil-parsing', '/dashboard-transaksi', '/transaksi', '/rekap-file', '/rekap-customer', '/mapping-produk', '/laporan-pajak', '/log-aktivitas', '/pengaturan'] as $url) {
            $this->actingAs($staff)->get($url)->assertOk();
        }
    }

    public function test_staff_tidak_boleh_upload_ubah_mapping_atau_pengaturan(): void
    {
        $staff = $this->makeUser(User::ROLE_STAFF, 'staff@example.test');

        // Resource nyata agar route-model binding lewat dan yang diuji benar-benar otorisasi role.
        $mapping = ProductMarketplaceMapping::create([
            'marketplace_account_id' => MarketplaceAccount::first()->id,
            'product_key' => str_repeat('a', 40), 'product_name' => 'Produk A', 'status' => 'pending',
        ]);
        $file = ImportFile::create([
            'import_period_id' => \App\Models\ImportPeriod::create(['shop_id' => Shop::first()->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'label' => 'Oktober 2026', 'year' => 2026, 'month' => 10])->id,
            'shop_id' => Shop::first()->id,
            'marketplace_account_id' => MarketplaceAccount::first()->id,
            'file_type' => 'order_all', 'original_name' => 'x.xlsx', 'standard_name' => 'order_all_20261001_20261031.xlsx',
            'stored_path' => 'imports/x.xlsx', 'extension' => 'xlsx', 'size_bytes' => 10, 'status' => 'completed',
        ]);

        $this->actingAs($staff)->post('/upload', [])->assertForbidden();
        $this->actingAs($staff)->delete('/hasil-parsing/'.$file->id)->assertForbidden();
        $this->actingAs($staff)->put('/mapping-produk/'.$mapping->id, ['status' => 'matched'])->assertForbidden();
        $this->actingAs($staff)->post('/pengaturan/pengguna', [])->assertForbidden();
        $this->actingAs($staff)->post('/pengaturan/pajak', [])->assertForbidden();
        $this->actingAs($staff)->put('/pengaturan/aplikasi', ['key' => 'x', 'value' => 'y'])->assertForbidden();
    }

    public function test_admin_operasional_boleh_upload_mapping_pajak_tapi_tidak_kelola_pengguna(): void
    {
        $operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');

        $this->actingAs($operator)->put('/pengaturan/aplikasi', ['key' => 'import.note', 'value' => 'ok', 'group' => 'import'])
            ->assertRedirect();
        $this->assertDatabaseHas('settings', ['key' => 'import.note', 'value' => 'ok']);

        $this->actingAs($operator)->post('/pengaturan/pengguna', [
            'name' => 'X', 'email' => 'x@example.test', 'password' => 'rahasia123', 'role' => 'staff',
        ])->assertForbidden();
    }

    public function test_super_admin_bisa_menambah_dan_mengubah_pengguna(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');

        $this->actingAs($admin)->post('/pengaturan/pengguna', [
            'name' => 'Staf Baru', 'email' => 'stafbaru@example.test', 'password' => 'rahasia123', 'role' => 'staff',
        ])->assertRedirect();
        $created = User::where('email', 'stafbaru@example.test')->firstOrFail();
        $this->assertSame(User::ROLE_STAFF, $created->role);
        $this->assertDatabaseHas('activity_logs', ['action' => 'data_change', 'subject_id' => $created->id]);
        // Password di DB selalu hash, bukan plaintext.
        $this->assertNotSame('rahasia123', $created->getRawOriginal('password'));
        $this->assertStringStartsWith('$2y$', $created->getRawOriginal('password'));

        $this->actingAs($admin)->put('/pengaturan/pengguna/'.$created->id, ['role' => 'admin_operational', 'is_active' => 1])->assertRedirect();
        $this->assertSame(User::ROLE_ADMIN_OPERATIONAL, $created->fresh()->role);

        // Super admin tidak boleh menurunkan role dirinya sendiri.
        $this->actingAs($admin)->put('/pengaturan/pengguna/'.$admin->id, ['role' => 'staff', 'is_active' => 1])->assertSessionHasErrors('user');
        $this->assertSame(User::ROLE_SUPER_ADMIN, $admin->fresh()->role);
    }

    public function test_kepala_keamanan_header_dan_tidak_ada_data_sensitif_di_html(): void
    {
        $response = $this->get('/pengaturan');
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
        // Hash kata sandi pengguna tidak boleh bocor ke HTML.
        $this->makeUser(User::ROLE_SUPER_ADMIN, 'bocor@example.test');
        $this->get('/pengaturan')->assertOk()->assertDontSee('$2y$');
    }

    public function test_halaman_pengaturan_menampilkan_toko_dari_seeder_dan_form_pajak(): void
    {
        $this->get('/pengaturan')
            ->assertOk()
            ->assertSee('Bertamed')
            ->assertSee('Konfigurasi Pajak')
            ->assertDontSee('Pengguna &amp; Role', false) // bagian Pengguna & Role dihapus dari halaman
            ->assertDontSee('Sistem & Integrasi')          // bagian Sistem & Integrasi dihapus dari halaman
            ->assertDontSee('ShopMarketplaceSeeder')       // info penambahan toko via seeder dihapus
            ->assertDontSee('Menambah toko/akun Shopee baru');
    }
}
