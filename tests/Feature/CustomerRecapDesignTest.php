<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\User;
use App\Services\Import\ImportService;
use Tests\TestCase;

/**
 * Halaman Rekap Data Per Customer sesuai desain: judul + subtitle, filter
 * periode/provinsi/metode (auto-submit), 5 kartu ringkasan, tombol Export Data,
 * panel Daftar Customer + Cari Username, tabel 13 kolom (termasuk kolom
 * mayoritas), dan footer DataTables kustom (page length 8).
 */
class CustomerRecapDesignTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    /** @param array<int, int|string|null> $overrides */
    private function upload(array $rows): ImportFile
    {
        return app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), $rows, 'Order.all.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
    }

    public function test_halaman_rekap_customer_sesuai_desain(): void
    {
        // budi_s: pesanan pertama SPX/COD, tetapi mayoritas (2 dari 3) J&T/Transfer Bank.
        $this->upload([
            $this->orderRow('C1', [2 => 'SPX Express', 4 => 'COD', 11 => 'budi_s']),
            $this->orderRow('C2', [2 => 'J&T Express', 4 => 'Transfer Bank', 11 => 'budi_s']),
            $this->orderRow('C3', [2 => 'J&T Express', 4 => 'Transfer Bank', 11 => 'budi_s']),
            $this->orderRow('C4', [2 => 'SPX Express', 4 => 'ShopeePay', 11 => 'siti_r', 13 => 'Bali']),
        ]);

        $html = $this->get('/rekap-customer?shop=bertamed&period=2026-10')
            ->assertOk()
            ->getContent();

        foreach ([
            // Judul + subtitle desain.
            'Rekapan Transaksi Per Customer Bertamed',
            'Merangkum performa customer berdasarkan username',
            // Filter bar desain (auto-submit, tanpa tombol Terapkan): periode kini
            // date-range preset (default Minggu ini); ?period=2026-10 (parameter
            // lama) tetap diterima → label tombol "Oktober 2026".
            '<label for="dateRangeBtn">Periode Transaksi</label>',
            'id="dateRangeLabel">Oktober 2026</span>',
            'data-preset="week"', 'Minggu ini', 'Bulan Kemarin', 'Pilih Tanggal',
            'id="f-from"', 'id="f-to"', 'dr-reset',
            'Semua Provinsi', 'Metode Pengiriman', 'Semua Pengiriman',
            'Metode Pembayaran', 'Semua Pembayaran',
            // 5 kartu ringkasan.
            'Total Customer Aktif', 'Total Transaksi', 'Total Nominal Transaksi',
            'Transaksi Customer Tertinggi', 'Provinsi Terbanyak',
            // Tombol export + panel + pencarian.
            'Export Data', 'Daftar Customer', 'Cari Username',
            // 13 kolom tabel desain.
            '<th>No.</th>', '<th>Provinsi</th>', '<th class="num">Total<br>Transaksi</th>',
            '<th class="num">Success</th>', '<th class="num">Cancel</th>',
            '<th class="num">Return</th>', '<th class="num">Failed</th>',
            '<th>Metode Pengiriman</th>', '<th>Metode Pembayaran</th>',
            '<th class="num">Total Nominal</th>', '<th>Transaksi Terakhir</th>', '<th>Aksi</th>',
            // Footer DataTables kustom (info, length, tanpa search bawaan).
            'data-dt-page-length="8"', 'data-dt-footer="1"',
            'data-dt-info-text="Menampilkan _START_–_END_ dari _TOTAL_ customer"',
            'data-dt-length-menu="Tampilkan _MENU_"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html, 'Gagal assert: '.$needle);
        }

        // Mayoritas: baris budi_s memakai J&T/Transfer Bank (bukan order pertama SPX/COD).
        $this->assertMatchesRegularExpression('/budi_s<\/td>(?:(?!<\/tr>).)*J&amp;T Express/s', $html);
        $this->assertDoesNotMatchRegularExpression('/budi_s<\/td>(?:(?!<\/tr>).)*SPX Express/s', $html);
        $this->assertMatchesRegularExpression('/budi_s<\/td>(?:(?!<\/tr>).)*Transfer Bank/s', $html);
        $this->assertDoesNotMatchRegularExpression('/budi_s<\/td>(?:(?!<\/tr>).)*>COD</s', $html);
        // Provinsi juga mayoritas (default Jawa Barat) & kolom tersedia.
        $this->assertMatchesRegularExpression('/siti_r<\/td>(?:(?!<\/tr>).)*Bali/s', $html);
    }

    public function test_filter_provinsi_pengiriman_pembayaran_level_order(): void
    {
        $this->upload([
            $this->orderRow('C1', [2 => 'J&T Express', 4 => 'Transfer Bank', 11 => 'budi_s']),
            $this->orderRow('C4', [2 => 'SPX Express', 4 => 'ShopeePay', 11 => 'siti_r', 13 => 'Bali']),
        ]);

        $this->get('/rekap-customer?period=2026-10&province=Bali')
            ->assertOk()->assertSee('siti_r')->assertDontSee('budi_s');

        $this->get('/rekap-customer?period=2026-10&shipping=J%26T%20Express')
            ->assertOk()->assertSee('budi_s')->assertDontSee('siti_r');

        $this->get('/rekap-customer?period=2026-10&payment=ShopeePay')
            ->assertOk()->assertSee('siti_r')->assertDontSee('budi_s');

        // Parameter lama (year/month) tetap diterima.
        $this->get('/rekap-customer?year=2026&month=10')
            ->assertOk()->assertSee('budi_s')->assertSee('siti_r');
    }

    public function test_kartu_ringkasan_dihitung_dari_data(): void
    {
        $this->upload([
            $this->orderRow('C1', [11 => 'budi_s']),
            $this->orderRow('C2', [11 => 'budi_s']),
            $this->orderRow('C3', [11 => 'siti_r', 13 => 'Bali']),
            $this->orderRow('C4', [11 => 'andi_s']),
        ]);

        $html = $this->get('/rekap-customer?period=2026-10')->assertOk()->getContent();

        // 3 customer aktif, 4 transaksi.
        $this->assertMatchesRegularExpression('/Total Customer Aktif<\/div>\s*<div class="stat-value">3</', $html);
        $this->assertMatchesRegularExpression('/Total Transaksi<\/div>\s*<div class="stat-value">4</', $html);
        // Customer tertinggi: budi_s (2 transaksi) — muncul sebagai note kartu.
        $this->assertMatchesRegularExpression('/Transaksi Customer Tertinggi.*?stat-note">budi_s</s', $html);
        // Provinsi terbanyak: Jawa Barat (2 customer) vs Bali (1).
        $this->assertMatchesRegularExpression('/Provinsi Terbanyak<\/div>\s*<div class="stat-value">Jawa Barat</', $html);
    }
}
