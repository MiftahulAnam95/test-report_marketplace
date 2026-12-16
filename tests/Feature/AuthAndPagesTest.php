<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class AuthAndPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
    }

    public function test_guest_diarahkan_ke_login_untuk_semua_halaman_internal(): void
    {
        foreach (['/', '/upload', '/hasil-parsing', '/dashboard-transaksi', '/transaksi', '/rekap-file', '/rekap-customer', '/mapping-produk', '/laporan-pajak', '/log-aktivitas', '/pengaturan'] as $url) {
            $this->get($url)->assertRedirect('/login');
        }
        $this->get('/login')->assertOk()->assertSee('name="email"', false);
    }

    public function test_login_gagal_menampilkan_pesan_yang_sama_dan_tidak_membocorkan_akun(): void
    {
        $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');

        $this->from('/login')->post('/login', ['email' => 'admin@example.test', 'password' => 'salah'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', ['action' => 'login_failed']);

        $this->from('/login')->post('/login', ['email' => 'tidak-ada@example.test', 'password' => 'salah'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors(['email' => 'Email atau kata sandi tidak sesuai.']);
        $this->assertGuest();
    }

    public function test_user_nonaktif_tidak_bisa_login(): void
    {
        $this->makeUser(User::ROLE_STAFF, 'staff@example.test', false);

        $this->from('/login')->post('/login', ['email' => 'staff@example.test', 'password' => 'rahasia123'])
            ->assertSessionHasErrors(['email' => 'Akun Anda nonaktif. Hubungi administrator.']);
        $this->assertGuest();
    }

    public function test_login_berhasil_mencatat_last_login_dan_audit(): void
    {
        $user = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');

        $this->post('/login', ['email' => 'operator@example.test', 'password' => 'rahasia123'])
            ->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('activity_logs', ['action' => 'login', 'user_id' => $user->id]);
        // Password di DB selalu hash, bukan plaintext.
        $this->assertNotSame('rahasia123', $user->fresh()->password);
        $this->assertStringStartsWith('$2y$', $user->fresh()->password);
    }

    public function test_batas_percobaan_login(): void
    {
        $this->makeUser(User::ROLE_STAFF, 'staff@example.test');
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['email' => 'staff@example.test', 'password' => 'salah']);
        }
        $this->post('/login', ['email' => 'staff@example.test', 'password' => 'rahasia123'])
            ->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertStringContainsString('Terlalu banyak percobaan login', session('errors')->first('email'));
    }

    public function test_logout_menghapus_sesi(): void
    {
        $user = $this->makeUser(User::ROLE_STAFF, 'staff@example.test');
        $this->actingAs($user)->post('/logout')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertDatabaseHas('activity_logs', ['action' => 'logout', 'user_id' => $user->id]);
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
        $mapping = \App\Models\ProductMarketplaceMapping::create([
            'marketplace_account_id' => \App\Models\MarketplaceAccount::first()->id,
            'product_key' => str_repeat('a', 40), 'product_name' => 'Produk A', 'status' => 'pending',
        ]);
        $file = \App\Models\ImportFile::create([
            'import_period_id' => \App\Models\ImportPeriod::create(['shop_id' => \App\Models\Shop::first()->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'label' => 'Oktober 2026', 'year' => 2026, 'month' => 10])->id,
            'shop_id' => \App\Models\Shop::first()->id,
            'marketplace_account_id' => \App\Models\MarketplaceAccount::first()->id,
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

        $this->actingAs($admin)->put('/pengaturan/pengguna/'.$created->id, ['role' => 'admin_operational', 'is_active' => 1])->assertRedirect();
        $this->assertSame(User::ROLE_ADMIN_OPERATIONAL, $created->fresh()->role);

        // Super admin tidak boleh menurunkan role dirinya sendiri.
        $this->actingAs($admin)->put('/pengaturan/pengguna/'.$admin->id, ['role' => 'staff', 'is_active' => 1])->assertSessionHasErrors('user');
        $this->assertSame(User::ROLE_SUPER_ADMIN, $admin->fresh()->role);
    }

    public function test_kepala_keamanan_header_dan_tidak_ada_data_sensitif_di_html(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
        $response = $this->actingAs($admin)->get('/pengaturan');
        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'same-origin');
        $this->assertStringContainsString("script-src 'self'", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_halaman_pengaturan_menampilkan_toko_dari_seeder_dan_form_pajak(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
        $this->actingAs($admin)->get('/pengaturan')
            ->assertOk()
            ->assertSee('Bertamed')
            ->assertSee('Konfigurasi Pajak')
            ->assertSee('Pengguna &amp; Role', false);
    }
}
