<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ResultStore;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Riwayat upload tersimpan: /api/uploads + metadata periode/pengunggah.
 */
final class UploadHistoryTest extends TestCase
{
    public function test_results_are_paginated_from_database(): void
    {
        $id = str_repeat('b', 32);
        $store = app(ResultStore::class);
        $store->registerUpload($id, 'contoh.csv', 'csv', 12);
        $attempt = $store->createAttempt($id);
        $streams = $store->openStreams($id, $attempt);
        $store->appendRow($streams['success'], [
            'row' => 2,
            'sheet' => 'Sheet1',
            'status' => 'SUCCESS',
            'reason' => 'Parsed & basic validation passed',
            'headers' => ['Nama'],
            'values' => ['Budi'],
        ]);
        $store->appendRow($streams['success'], [
            'row' => 3,
            'sheet' => 'Sheet1',
            'status' => 'SUCCESS',
            'reason' => 'Parsed & basic validation passed',
            'headers' => ['Nama'],
            'values' => ['Siti'],
        ]);
        $store->closeStreams($streams);
        $store->writeSummary($id, $attempt, [
            'status' => 'SUCCESS',
            'total' => 2,
            'expected' => 2,
            'success' => 2,
            'failed' => 0,
            'complete' => true,
            'reason' => '',
            'attempt' => $attempt,
        ]);

        $this->assertSame(2, DB::table('upload_rows')->where('upload_id', $id)->count());

        $response = $this->getJson("/api/results?id={$id}&attempt={$attempt}&kind=success&page=1");

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('count', 2);
        $response->assertJsonPath('rows.0.values.0', 'Budi');
        $response->assertJsonPath('rows.1.values.0', 'Siti');
        $response->assertJsonPath('rows.0.reason_code', '');
    }

    public function test_history_lists_stored_uploads_with_period_and_uploader(): void
    {
        $store = app(ResultStore::class);

        $first = str_repeat('1', 32);
        $store->registerUpload($first, 'laporan-nov.csv', 'csv', 100, null, [
            'period' => '2026-11',
            'uploader' => 'Operator A',
        ]);
        $attempt = $store->createAttempt($first);
        $store->writeSummary($first, $attempt, [
            'status' => 'SUCCESS', 'total' => 5, 'expected' => 5, 'success' => 5,
            'failed' => 0, 'complete' => true, 'reason' => '',
        ]);

        $second = str_repeat('2', 32);
        $store->registerUpload($second, 'laporan-des.csv', 'csv', 200, null, ['period' => '2026-12']);

        $response = $this->getJson('/api/uploads?limit=10');
        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('uploads.0.id', $second);
        $response->assertJsonPath('uploads.0.period.label', 'Desember 2026');
        $response->assertJsonPath('uploads.1.id', $first);
        $response->assertJsonPath('uploads.1.uploader', 'Operator A');
        $response->assertJsonPath('uploads.1.attempt', $attempt);
        $response->assertJsonPath('uploads.1.total', 5);

        $filtered = $this->getJson('/api/uploads?period=2026-11');
        $filtered->assertOk();
        $this->assertCount(1, $filtered->json('uploads'));
        $filtered->assertJsonPath('uploads.0.id', $first);
    }

    public function test_history_rejects_bad_period_and_is_listed_in_dashboard(): void
    {
        $this->getJson('/api/uploads?period=2026-13')
            ->assertStatus(400)
            ->assertJsonPath('ok', false);

        $this->get('/')->assertOk()->assertSee('Riwayat upload tersimpan');
    }

    public function test_legacy_skipped_upload_has_no_attempt(): void
    {
        $id = str_repeat('3', 32);
        $store = app(ResultStore::class);
        $store->registerUpload($id, 'arsip.pdf', 'pdf', 300, null, ['period' => '2026-11']);
        $store->recordEvent($id, null, 'INFO', 'PARSE_SKIPPED', 'Format hanya disimpan.');

        $uploads = $store->recentUploads('2026-11');
        $this->assertSame($id, $uploads[0]['id']);
        $this->assertNull($uploads[0]['attempt']);
        $this->assertSame(1, DB::table('upload_events')->where('upload_id', $id)->count());
    }

    public function test_summary_endpoint_sums_a_column_per_period(): void
    {
        $store = app(ResultStore::class);

        foreach ([['2026-11', str_repeat('4', 32), '1.000', '250,5'], ['2026-12', str_repeat('5', 32), '2.000', '2.500']] as [$period, $id, $a, $b]) {
            $store->registerUpload($id, 'laporan.csv', 'csv', 10, null, ['period' => $period]);
            $attempt = $store->createAttempt($id);
            $streams = $store->openStreams($id, $attempt);
            foreach ([$a, $b] as $i => $value) {
                $store->appendRow($streams['success'], [
                    'row' => $i + 2,
                    'sheet' => 'Sheet1',
                    'status' => 'SUCCESS',
                    'reason' => 'Parsed & basic validation passed',
                    'headers' => ['Total Penjualan'],
                    'values' => [$value],
                ]);
            }
            $store->closeStreams($streams);
            $store->writeSummary($id, $attempt, [
                'status' => 'SUCCESS', 'total' => 2, 'expected' => 2, 'success' => 2,
                'failed' => 0, 'complete' => true, 'reason' => '', 'attempt' => $attempt,
            ]);
        }

        $response = $this->getJson('/api/summary?column=total%20penjualan&year=2026');

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonPath('periods.0.period', 'November 2026');
        $this->assertEquals(1250.5, $response->json('periods.0.value'));
        $response->assertJsonPath('periods.1.period', 'Desember 2026');
        $this->assertEquals(4500, $response->json('periods.1.value'));

        $this->getJson('/api/summary?column=&year=2026')->assertStatus(400);
        $this->getJson('/api/summary?column=Total&year=26')->assertStatus(400);
    }

    public function test_second_different_file_for_same_period_is_flagged(): void
    {
        $store = app(ResultStore::class);
        $a = str_repeat('6', 32);
        $b = str_repeat('7', 32);

        $store->registerUpload($a, 'nov-v1.csv', 'csv', 10, null, ['period' => '2026-11']);
        $store->registerUpload($b, 'nov-v2.csv', 'csv', 10, null, ['period' => '2026-11']);

        $this->assertSame(1, DB::table('upload_events')->where('upload_id', $b)->where('event', 'PERIOD_DUPLICATE')->count());
        $this->assertSame(0, DB::table('upload_events')->where('upload_id', $a)->where('event', 'PERIOD_DUPLICATE')->count());

        // Retry file yang sama (ID upload berbeda, nama sama) tidak dianggap dobel.
        $c = str_repeat('8', 32);
        $store->registerUpload($c, 'nov-v2.csv', 'csv', 10, null, ['period' => '2026-11']);
        $this->assertSame(0, DB::table('upload_events')->where('upload_id', $c)->where('event', 'PERIOD_DUPLICATE')->count());
    }
}
