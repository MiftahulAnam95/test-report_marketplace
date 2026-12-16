<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\RowBuffer;
use App\Services\ResultStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Upload CSV → parsing → hasil tersimpan di database lewat tabel
 * report_periods, uploads, upload_attempts, upload_columns, upload_rows,
 * upload_row_values, dan upload_events.
 */
final class UploadPersistenceTest extends TestCase
{
    public function test_csv_upload_is_parsed_and_stored_in_database(): void
    {
        $id = str_repeat('d', 32);
        $csv = "Nama,Umur\nBudi,30\nSiti,25\n,,\n";

        $response = $this->post('/api/upload', [
            'id' => $id,
            'period' => '2026-11',
            'uploader' => 'Operator A',
            'file' => UploadedFile::fake()->createWithContent('contoh.csv', $csv),
        ]);

        $response->assertOk();
        $body = $response->streamedContent();
        $this->assertStringContainsString('"type":"done"', $body);
        $this->assertStringContainsString('"ok":true', $body);

        $upload = DB::table('uploads')->where('upload_id', $id)->first();
        $this->assertNotNull($upload);
        $this->assertSame('contoh.csv', $upload->original_name);
        $this->assertSame(3, (int) $upload->total_rows);
        $this->assertSame('Operator A', $upload->uploaded_by);
        $this->assertSame('storage/app/uploads/'.$id.'.csv', $upload->storage_path);

        // Periode laporan bulanan dibuat otomatis dan terhubung ke upload.
        $period = DB::table('report_periods')->where('year', 2026)->where('month', 11)->first();
        $this->assertNotNull($period);
        $this->assertSame('November 2026', $period->label);
        $this->assertSame((int) $period->id, (int) $upload->period_id);

        $attempt = DB::table('upload_attempts')->where('upload_id', $id)->first();
        $this->assertNotNull($attempt);
        $this->assertSame('PARTIAL', $attempt->status);
        $this->assertNotNull($attempt->started_at);
        $this->assertNotNull($attempt->finished_at);

        $this->assertSame(2, DB::table('upload_rows')->where('upload_id', $id)->where('kind', 'success')->count());
        $this->assertSame(1, DB::table('upload_rows')->where('upload_id', $id)->where('kind', 'failed')->count());

        // Kode alasan gagal dipisah dari pesan bebas.
        $failed = DB::table('upload_rows')->where('upload_id', $id)->where('kind', 'failed')->first();
        $this->assertNotSame('', (string) $failed->reason_code);
        $this->assertMatchesRegularExpression('/^[A-Z_]+$/', (string) $failed->reason_code);

        // Katalog kolom + proyeksi nilai sel (hanya row sukses).
        $columns = DB::table('upload_columns')->where('upload_id', $id)->orderBy('position')->get();
        $this->assertCount(2, $columns);
        $this->assertSame(['Nama', 'Umur'], $columns->pluck('name')->all());
        $this->assertSame(['nama', 'umur'], $columns->pluck('normalized_name')->all());
        $this->assertSame('text', $columns[0]->inferred_type);
        $this->assertSame('integer', $columns[1]->inferred_type);

        $this->assertSame(4, DB::table('upload_row_values')->where('upload_id', $id)->count());

        $sum = DB::table('upload_row_values')
            ->where('upload_id', $id)
            ->where('column_id', $columns[1]->id)
            ->sum('value_num');
        $this->assertEquals(55, (float) $sum);

        // Audit trail tercatat di database.
        $events = DB::table('upload_events')->where('upload_id', $id)->pluck('event')->all();
        $this->assertContains('PARSE_STARTED', $events);
        $this->assertContains('PARSE_SUMMARY', $events);

        $rows = $this->getJson('/api/results?id='.$id.'&attempt='.$attempt->attempt.'&kind=success&page=1');
        $rows->assertOk();
        $rows->assertJsonPath('count', 2);
        $rows->assertJsonPath('rows.0.values.0', 'Budi');
        $rows->assertJsonPath('rows.1.values.1', '25');
    }

    public function test_repeated_upload_with_same_id_reuses_parsed_result(): void
    {
        $id = str_repeat('e', 32);
        $csv = "Nama\nBudi\n";

        foreach ([0, 1] as $_) {
            $response = $this->post('/api/upload', [
                'id' => $id,
                'file' => UploadedFile::fake()->createWithContent('ulang.csv', $csv),
            ]);

            $response->assertOk();
            // Respons streaming baru dijalankan saat isinya dibaca; baca dulu
            // agar parsing selesai sebelum assert berikutnya.
            $this->assertStringContainsString('"ok":true', (string) $response->streamedContent());
        }

        // Retry dengan ID yang sama tidak membuat attempt atau row baru.
        $this->assertSame(1, DB::table('upload_attempts')->where('upload_id', $id)->count());
        $this->assertSame(1, DB::table('upload_rows')->where('upload_id', $id)->count());
        $this->assertSame(1, DB::table('upload_row_values')->where('upload_id', $id)->count());
    }

    public function test_failed_row_is_archived_but_not_projected_to_values(): void
    {
        $id = str_repeat('f', 32);
        $store = app(ResultStore::class);
        $store->registerUpload($id, 'gagal.csv', 'csv', 10);
        $attempt = $store->createAttempt($id);
        $streams = $store->openStreams($id, $attempt);
        $store->appendRow($streams['failed'], [
            'row' => 2,
            'sheet' => 'Sheet1',
            'status' => 'FAILED',
            'reason' => 'EMPTY_ROW: baris kosong',
            'headers' => ['Nama', 'Nilai'],
            'values' => ['', ''],
        ]);
        $store->closeStreams($streams);

        $row = DB::table('upload_rows')->where('upload_id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame('EMPTY_ROW', $row->reason_code);
        $this->assertSame(0, DB::table('upload_row_values')->where('upload_id', $id)->count());
        $this->assertSame(0, DB::table('upload_columns')->where('upload_id', $id)->count());
    }

    public function test_wide_rows_are_split_into_multiple_statements_and_still_projected(): void
    {
        $id = str_repeat('a', 32);
        $store = app(ResultStore::class);
        $store->registerUpload($id, 'lebar.csv', 'csv', 10);
        $attempt = $store->createAttempt($id);
        $streams = $store->openStreams($id, $attempt);

        $big = str_repeat('x', 200 * 1024);
        for ($i = 0; $i < 24; $i++) {
            $store->appendRow($streams['success'], [
                'row' => $i + 2,
                'sheet' => 'Sheet1',
                'status' => 'SUCCESS',
                'reason' => 'Parsed & basic validation passed',
                'headers' => ['Catatan', 'Nilai'],
                'values' => [$big.$i, (string) ($i + 1)],
            ]);
        }
        $store->closeStreams($streams);

        $this->assertSame(24, DB::table('upload_rows')->where('upload_id', $id)->count());
        $this->assertEquals(300, (float) DB::table('upload_row_values')->where('upload_id', $id)->whereNotNull('value_num')->sum('value_num'));
        $this->assertSame(48, DB::table('upload_row_values')->where('upload_id', $id)->count());
    }

    public function test_forget_upload_removes_all_child_rows(): void
    {
        $id = str_repeat('9', 32);
        $store = app(ResultStore::class);
        $store->registerUpload($id, 'hapus.csv', 'csv', 10, null, ['period' => '2026-11']);
        $attempt = $store->createAttempt($id);
        $streams = $store->openStreams($id, $attempt);
        $store->appendRow($streams['success'], [
            'row' => 2, 'sheet' => 'Sheet1', 'status' => 'SUCCESS',
            'reason' => 'Parsed & basic validation passed',
            'headers' => ['Nama'], 'values' => ['Budi'],
        ]);
        $store->closeStreams($streams);
        $store->recordEvent($id, $attempt, 'INFO', 'PARSE_STARTED', 'x');

        $store->forgetUpload($id);

        $this->assertNull(DB::table('uploads')->where('upload_id', $id)->first());
        $this->assertSame(0, DB::table('upload_attempts')->where('upload_id', $id)->count());
        $this->assertSame(0, DB::table('upload_rows')->where('upload_id', $id)->count());
        $this->assertSame(0, DB::table('upload_columns')->where('upload_id', $id)->count());
        $this->assertSame(0, DB::table('upload_row_values')->where('upload_id', $id)->count());
    }
}
