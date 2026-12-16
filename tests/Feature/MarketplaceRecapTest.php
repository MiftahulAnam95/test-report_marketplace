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
        $dashboard->assertSee('Rekap Data Per File', false);
        $dashboard->assertSee('Rekap Data Per Customer', false);
        $dashboard->assertSee('Rekap Data File Bertamed', false);
        $dashboard->assertSee('Rekap Data CS Saimed', false);
        $dashboard->assertSee('Log Aktivitas', false);
        $dashboard->assertSee('Sistem Manajemen Transaksi Marketplace', false);

        $file = $this->get('/rekap-file/bertamed');
        $file->assertOk();
        $file->assertSee('Rekap Data File Bertamed', false);
        $file->assertSee('data-marketplace="bertamed"', false);

        $customer = $this->get('/rekap-customer/saimed');
        $customer->assertOk();
        $customer->assertSee('Rekap Data CS Saimed', false);
        $customer->assertSee('data-cs-column="cs"', false);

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
}
