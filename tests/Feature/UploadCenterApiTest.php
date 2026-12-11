<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ExcelStatus;
use App\Services\ResultStore;
use App\Services\UploadLog;
use Tests\TestCase;

final class UploadCenterApiTest extends TestCase
{
    public function test_dashboard_renders_upload_form(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Upload Center');
        $response->assertSee('name="csrf-token"', false);
        $response->assertSee('id="uploadCenter"', false);
        $response->assertSee('assets/js/app.js', false);
    }

    public function test_health_endpoint_reports_excel_status(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $response->assertJsonStructure(['ok', 'excel' => ['ready', 'php', 'installed', 'missing', 'message']]);
        $this->assertTrue(app(ExcelStatus::class)->check()['ready']);
    }

    public function test_unknown_action_returns_404(): void
    {
        $this->getJson('/api/tidak-ada')->assertNotFound();
    }

    public function test_results_reject_invalid_parameters(): void
    {
        $this->getJson('/api/results?id=not-valid&attempt=zz&kind=success')
            ->assertStatus(400)
            ->assertJsonPath('ok', false);
    }

    public function test_results_are_paginated_from_result_store(): void
    {
        $id = str_repeat('b', 32);
        $store = app(ResultStore::class);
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
        fclose($streams['success']);
        fclose($streams['failed']);
        $store->writeSummary($id, $attempt, [
            'status' => 'SUCCESS',
            'total' => 1,
            'expected' => 1,
            'success' => 1,
            'failed' => 0,
            'complete' => true,
            'reason' => '',
            'attempt' => $attempt,
        ]);

        try {
            $response = $this->getJson("/api/results?id={$id}&attempt={$attempt}&kind=success&page=1");

            $response->assertOk();
            $response->assertJsonPath('ok', true);
            $response->assertJsonPath('count', 1);
            $response->assertJsonPath('pages', 1);
            $response->assertJsonPath('rows.0.values.0', 'Budi');
        } finally {
            @unlink($store->attemptDirectory($id, $attempt).'/success.jsonl');
            @unlink($store->attemptDirectory($id, $attempt).'/failed.jsonl');
            @unlink($store->attemptDirectory($id, $attempt).'/summary.json');
            @rmdir($store->attemptDirectory($id, $attempt));
            @rmdir(dirname($store->attemptDirectory($id, $attempt)));
        }
    }

    public function test_reject_endpoint_validates_payload(): void
    {
        $this->postJson('/api/reject', ['id' => 'x'])
            ->assertStatus(400)
            ->assertJsonPath('ok', false);
    }

    public function test_logs_endpoint_returns_tail(): void
    {
        $log = app(UploadLog::class);
        $log->append('INFO', 'TEST_EVENT', str_repeat('c', 32), 'contoh.csv', 12, 'baris uji');

        $response = $this->getJson('/api/logs');

        $response->assertOk();
        $response->assertJsonPath('ok', true);
        $this->assertStringContainsString('TEST_EVENT', (string) $response->json('log'));
    }

    public function test_download_endpoint_sends_plain_text(): void
    {
        $response = $this->get('/api/download');

        $response->assertOk();
        $this->assertStringContainsString('text/plain', (string) $response->headers->get('Content-Type'));
    }
}
