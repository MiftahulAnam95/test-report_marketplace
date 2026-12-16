<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ResultStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Marketplace (Bertamed/Saimed) + halaman rekap sidebar:
 * Rekap Data Per File, Rekap Data CS per Customer, Log Aktivitas.
 */
final class MarketplaceRecapTest extends TestCase
{
    private function seedReport(string $id, string $marketplace, string $period, array $rows): string
    {
        $store = app(ResultStore::class);
        $store->registerUpload($id, 'laporan.csv', 'csv', 10, null, [
            'period' => $period,
            'marketplace' => $marketplace,
        ]);
        $attempt = $store->createAttempt($id);
        $streams = $store->openStreams($id, $attempt);
        foreach ($rows as $index => $values) {
            $store->appendRow($streams['success'], [
                'row' => $index + 2,
                'sheet' => 'Sheet1',
                'status' => 'SUCCESS',
                'reason' => 'Parsed & basic validation passed',
                'headers' => array_keys($values),
                'values' => array_values($values),
            ]);
        }
        $store->closeStreams($streams);
        $store->writeSummary($id, $attempt, [
            'status' => 'SUCCESS', 'total' => count($rows), 'expected' => count($rows),
            'success' => count($rows), 'failed' => 0, 'complete' => true, 'reason' => '', 'attempt' => $attempt,
        ]);

        return $attempt;
    }

    public function test_marketplace_is_saved_with_upload_and_filterable(): void
    {
        $id = str_repeat('a', 32);

        $response = $this->post('/api/upload', [
            'id' => $id,
            'period' => '2026-11',
            'marketplace' => 'bertamed',
            'uploader' => 'Operator A',
            'file' => UploadedFile::fake()->createWithContent('bertamed-nov.csv', "Nama,Total Penjualan\nBudi,1000\n"),
        ]);

        $response->assertOk();
        $this->assertStringContainsString('"ok":true', (string) $response->streamedContent());

        $upload = DB::table('uploads')->where('upload_id', $id)->first();
        $this->assertSame('bertamed', $upload->marketplace);

        $filtered = $this->getJson('/api/uploads?marketplace=bertamed');
        $filtered->assertOk();
        $this->assertCount(1, $filtered->json('uploads'));
        $filtered->assertJsonPath('uploads.0.marketplace', 'bertamed');

        $other = $this->getJson('/api/uploads?marketplace=saimed');
        $other->assertOk();
        $this->assertCount(0, $other->json('uploads'));

        $this->getJson('/api/uploads?marketplace=tidak-ada')->assertStatus(400);
    }

    public function test_unknown_marketplace_is_ignored_not_stored(): void
    {
        $id = str_repeat('b', 32);
        $this->post('/api/upload', [
            'id' => $id,
            'marketplace' => 'ngawur',
            'file' => UploadedFile::fake()->createWithContent('x.csv', "Nama\nBudi\n"),
        ])->assertOk();

        $this->assertNull(DB::table('uploads')->where('upload_id', $id)->value('marketplace'));
    }

    public function test_same_period_is_only_duplicate_within_the_same_marketplace(): void
    {
        $store = app(ResultStore::class);
        $a = str_repeat('1', 32);
        $b = str_repeat('2', 32);
        $c = str_repeat('3', 32);

        $store->registerUpload($a, 'bertamed-nov.csv', 'csv', 10, null, ['period' => '2026-11', 'marketplace' => 'bertamed']);
        $store->registerUpload($b, 'saimed-nov.csv', 'csv', 10, null, ['period' => '2026-11', 'marketplace' => 'saimed']);
        $store->registerUpload($c, 'bertamed-nov-v2.csv', 'csv', 10, null, ['period' => '2026-11', 'marketplace' => 'bertamed']);

        $this->assertSame(0, DB::table('upload_events')->where('upload_id', $b)->where('event', 'PERIOD_DUPLICATE')->count());
        $this->assertSame(1, DB::table('upload_events')->where('upload_id', $c)->where('event', 'PERIOD_DUPLICATE')->count());
    }

    public function test_recap_file_pages_render_with_sidebar_and_logo(): void
    {
        $dashboard = $this->get('/');
        $dashboard->assertOk();
        $dashboard->assertSee('app-sidebar', false);
        // Logo asli (gambar utuh: ikon + tulisan), bukan teks HTML.
        $dashboard->assertSee('assets/img/logo.png', false);
        $dashboard->assertDontSee('app-brand-text', false);
        $dashboard->assertSee('alt="Sistem Manajemen Transaksi Marketplace"', false);
        // Menu sidebar mengikuti desain baru (versi ringkas, tanpa fitur yang belum ada).
        $dashboard->assertSee('Dashboard', false);
        $dashboard->assertSee('Upload File', false);
        $dashboard->assertSee('Hasil Parsing', false);
        $dashboard->assertSee('Rekap per File', false);
        $dashboard->assertSee('Rekap per Customer', false);
        $dashboard->assertSee('Log Aktivitas', false);
        $dashboard->assertDontSee('Dashboard Transaksi', false);
        $dashboard->assertDontSee('Pengaturan', false);
        $dashboard->assertSee('Sistem Manajemen Transaksi Marketplace', false);
        // Font Roboto di semua halaman (CSS lokal, tanpa internet).
        $dashboard->assertSee('assets/css/roboto.css', false);
        $dashboard->assertSee('assets/css/layout.css', false);
        $roboto = (string) file_get_contents(public_path('assets/css/roboto.css'));
        $this->assertStringContainsString("font-family:'Roboto'", $roboto);
        $this->assertStringContainsString('roboto-latin-400-normal.woff2', $roboto);
        $this->assertFileExists(public_path('assets/vendor/fonts/roboto/roboto-latin-400-normal.woff2'));
        $layoutCss = (string) file_get_contents(public_path('assets/css/layout.css'));
        $this->assertMatchesRegularExpression("/font-family:'Roboto'/", $layoutCss);
        $this->assertStringContainsString('body.app-body', $layoutCss);

        // Halaman Rekap per File: semua marketplace & per marketplace.
        $all = $this->get('/rekap-file');
        $all->assertOk();
        $all->assertSee('Rekap per File (Periodik Bulanan)', false);
        $all->assertSee('Daftar Periode Upload', false);
        $all->assertSee('Upload File Periode Baru', false);
        $all->assertSee('Unduh Rekap (Excel)', false);
        $all->assertSee('Belum ada file yang diupload', false);
        $all->assertSee('data-marketplace=""', false);

        $file = $this->get('/rekap-file/bertamed');
        $file->assertOk();
        $file->assertSee('data-marketplace="bertamed"', false);
        $file->assertSee('Rekap File Periode:', false);
        $file->assertSee('Upload File Sekarang', false);
        $file->assertSee('Lihat Panduan Upload', false);

        $customer = $this->get('/rekap-customer/saimed');
        $customer->assertOk();
        $customer->assertSee('Rekap per Customer (CS)', false);
        $customer->assertSee('data-cs-column="cs"', false);
        $customer->assertSee('data-marketplace="saimed"', false);

        $this->get('/rekap-customer')->assertOk()->assertSee('Semua', false);
        $this->get('/log-aktivitas')->assertOk()->assertSee('Jejak audit database', false);
        $this->get('/rekap-file/tidak-ada')->assertNotFound();
        $this->get('/rekap-customer/tidak-ada')->assertNotFound();
    }

    public function test_summary_and_customer_recap_are_scoped_to_marketplace(): void
    {
        $this->seedReport(str_repeat('4', 32), 'bertamed', '2026-11', [
            ['CS' => 'Andi', 'Total Penjualan' => '1.000'],
            ['CS' => 'Budi', 'Total Penjualan' => '500,5'],
        ]);
        $this->seedReport(str_repeat('5', 32), 'saimed', '2026-11', [
            ['CS' => 'Citra', 'Total Penjualan' => '9.000'],
        ]);

        $bertamed = $this->getJson('/api/summary?column=Total%20Penjualan&year=2026&marketplace=bertamed');
        $bertamed->assertOk();
        $bertamed->assertJsonPath('marketplace', 'bertamed');
        $this->assertCount(1, $bertamed->json('periods'));
        $this->assertEquals(1500.5, $bertamed->json('periods.0.value'));

        $all = $this->getJson('/api/summary?column=Total%20Penjualan&year=2026');
        $all->assertOk();
        $this->assertEquals(10500.5, $all->json('periods.0.value'));

        $this->getJson('/api/summary?column=Total%20Penjualan&year=2026&marketplace=xx')->assertStatus(400);

        // Rekap per CS: kelompokkan kolom CS, jumlahkan kolom nominal.
        $cs = $this->getJson('/api/customer?category=cs&value=Total%20Penjualan&year=2026&marketplace=bertamed');
        $cs->assertOk();
        $cs->assertJsonPath('category', 'cs');
        $cs->assertJsonPath('value_column', 'Total Penjualan');
        $this->assertCount(2, $cs->json('rows'));
        $byLabel = collect($cs->json('rows'))->keyBy('label');
        $this->assertEquals(500.5, $byLabel['Budi']['value']);
        $this->assertSame(1, $byLabel['Budi']['rows']);
        $this->assertEquals(1000, $byLabel['Andi']['value']);

        // Tanpa kolom nominal: hanya jumlah baris per CS.
        $countOnly = $this->getJson('/api/customer?category=cs&marketplace=saimed');
        $countOnly->assertOk();
        $countOnly->assertJsonPath('rows.0.label', 'Citra');
        $countOnly->assertJsonPath('rows.0.rows', 1);
        $this->assertNull($countOnly->json('rows.0.value'));

        // category kosong (ConvertEmptyStringsToNull → null) memakai default kolom CS.
        $fallback = $this->getJson('/api/customer?marketplace=bertamed');
        $fallback->assertOk();
        $fallback->assertJsonPath('category', 'cs');
        $this->assertCount(2, $fallback->json('rows'));

        $this->getJson('/api/customer?category=cs&marketplace=xx')->assertStatus(400);
        $this->getJson('/api/customer?category=cs&year=26')->assertStatus(400);
    }

    public function test_columns_endpoint_lists_columns_per_marketplace(): void
    {
        $this->seedReport(str_repeat('6', 32), 'bertamed', '2026-11', [
            ['CS' => 'Andi', 'Total Penjualan' => '100'],
        ]);

        $response = $this->getJson('/api/columns?marketplace=bertamed&year=2026');
        $response->assertOk();
        $columns = $response->json('columns');
        $this->assertContains('cs', $columns);
        $this->assertContains('total penjualan', $columns);

        $this->getJson('/api/columns?marketplace=xx')->assertStatus(400);
    }

    public function test_events_endpoint_returns_audit_trail(): void
    {
        $store = app(ResultStore::class);
        $id = str_repeat('7', 32);
        $store->registerUpload($id, 'a.csv', 'csv', 1);
        $store->recordEvent($id, null, 'WARN', 'PERIOD_DUPLICATE', 'Periode sudah dipakai.');

        $response = $this->getJson('/api/events?limit=10');
        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('events.0.event', 'PERIOD_DUPLICATE');
        $response->assertJsonPath('events.0.level', 'WARN');
    }

    public function test_content_area_fills_available_width_without_max_width(): void
    {
        $css = (string) file_get_contents(public_path('assets/css/layout.css'));

        $this->assertMatchesRegularExpression('/\.app-content\{[^}]*max-width:\s*none/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.app-content\{[^}]*max-width:\s*\d/', $css);

        $this->get('/')
            ->assertOk()
            ->assertDontSee('class="container', false);
    }

    public function test_period_summary_groups_files_and_rows_per_month(): void
    {
        $store = app(ResultStore::class);
        $nov = str_repeat('b', 32);
        $des = str_repeat('c', 32);

        $store->registerUpload($nov, 'bertamed-nov.csv', 'csv', 100, null, ['period' => '2026-11', 'marketplace' => 'bertamed']);
        $attempt = $store->createAttempt($nov);
        $store->writeSummary($nov, $attempt, [
            'status' => 'PARTIAL', 'total' => 4, 'expected' => 4, 'success' => 3,
            'failed' => 1, 'complete' => true, 'reason' => '',
        ]);
        $store->registerUpload($des, 'saimed-des.csv', 'csv', 100, null, ['period' => '2026-12', 'marketplace' => 'saimed']);
        $store->registerUpload(str_repeat('d', 32), 'tanpa-periode.csv', 'csv', 100, null, ['marketplace' => 'bertamed']);

        $summary = $store->periodSummary('bertamed', 2026);
        $this->assertSame(2026, $summary['year']);
        $this->assertCount(1, $summary['periods']);
        $this->assertSame(11, $summary['periods'][0]['month']);
        $this->assertSame('November 2026', $summary['periods'][0]['label']);
        $this->assertSame(1, $summary['periods'][0]['files']);
        $this->assertSame(4, $summary['periods'][0]['total']);
        $this->assertSame(3, $summary['periods'][0]['success']);
        $this->assertSame(1, $summary['periods'][0]['failed']);
        $this->assertSame([2026], $summary['years']);
        $this->assertSame(1, $summary['unassigned']['files']);

        $all = $store->periodSummary(null, 2026);
        $this->assertCount(2, $all['periods']);

        $files = $store->periodUploads('bertamed', 2026, 11);
        $this->assertCount(1, $files);
        $this->assertSame($nov, $files[0]['id']);
        $this->assertSame('bertamed', $files[0]['marketplace']);

        $this->assertCount(0, $store->periodUploads('saimed', 2026, 11));
        $this->assertCount(1, $store->periodUploads(null, 2026, 12));
    }

    public function test_recap_file_page_shows_real_period_data_and_export_downloads_excel(): void
    {
        $store = app(ResultStore::class);
        $nov = str_repeat('e', 32);
        $store->registerUpload($nov, 'laporan-bertamed-nov.csv', 'csv', 100, null, [
            'period' => '2026-11', 'marketplace' => 'bertamed', 'uploader' => 'Operator A',
        ]);
        $attempt = $store->createAttempt($nov);
        $store->writeSummary($nov, $attempt, [
            'status' => 'PARTIAL', 'total' => 4, 'expected' => 4, 'success' => 3,
            'failed' => 1, 'complete' => true, 'reason' => '',
        ]);

        // Periode dipilih lewat query string → data nyata dirender server-side.
        $page = $this->get('/rekap-file/bertamed?period=2026-11');
        $page->assertOk();
        $page->assertSee('Rekap File Periode: November 2026', false);
        $page->assertSee('laporan-bertamed-nov.csv', false);
        $page->assertSee('Periode: 01 Nov 2026 – 30 Nov 2026', false);
        $page->assertSee('Total 1 file', false);
        $page->assertSee('Total 4 transaksi', false);
        $page->assertSee('Lihat hasil', false);
        $page->assertDontSee('Belum ada file yang diupload', false);

        // Bulan tanpa file pada tahun yang sama tetap muncul sebagai "Belum Upload".
        $page->assertSee('Belum Upload', false);
        $page->assertSee('Des 2026', false);
        // Kartu November aktif & berisi angka.
        $page->assertSee('data-period="2026-11"', false);
        $this->assertMatchesRegularExpression('/rf-month is-filled is-active"[^>]*data-period="2026-11"/', $page->getContent());

        // Tab marketplace: semua (memuat file) vs saimed (tidak ada).
        $this->get('/rekap-file?period=2026-11')->assertOk()->assertSee('laporan-bertamed-nov.csv', false);
        $this->get('/rekap-file/saimed?period=2026-11')->assertOk()->assertSee('Belum ada file yang diupload', false);

        // Tombol Unduh Rekap (Excel) → berkas .xls berisi data.
        $export = $this->get('/rekap-file/export?period=2026-11&marketplace=bertamed');
        $export->assertOk();
        $this->assertStringContainsString('application/vnd.ms-excel', (string) $export->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename="Rekap-File-bertamed-2026-11.xls"', (string) $export->headers->get('Content-Disposition'));
        $body = $export->getContent();
        $this->assertStringContainsString('laporan-bertamed-nov.csv', $body);
        $this->assertStringContainsString('November 2026', $body);
        $this->assertStringContainsString('Operator A', $body);
        $this->assertStringContainsString('Bertamed', $body);

        $this->get('/rekap-file/export?period=2026-13')->assertStatus(400);
        $this->get('/rekap-file/export?period=2026-11&marketplace=ngawur')->assertNotFound();
    }

    public function test_upload_page_prefills_period_and_marketplace_from_query(): void
    {
        $page = $this->get('/?period=2026-11&marketplace=bertamed');
        $page->assertOk();
        $page->assertSee('id="uploadPanel"', false);
        $page->assertSee('id="resultPanel"', false);
        $page->assertSee('value="2026-11"', false);
        $this->assertMatchesRegularExpression('/<option value="bertamed"\s+selected>/', $page->getContent());

        // Nilai tidak valid diabaikan (tidak bocor ke atribut).
        $bad = $this->get('/?period=2026-13&marketplace=ngawur');
        $bad->assertOk();
        $bad->assertDontSee('value="2026-13"', false);
        $bad->assertDontSee('value="ngawur"', false);
    }

    public function test_sidebar_links_are_real_routes(): void
    {
        $html = $this->get('/')->getContent();
        foreach (['/rekap-file', '/rekap-customer', '/log-aktivitas'] as $path) {
            $this->assertStringContainsString('href="'.url($path).'"', $html);
        }
        $this->assertStringContainsString('#uploadPanel', $html);
        $this->assertStringContainsString('#resultPanel', $html);
    }
}
