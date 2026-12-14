<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Upload CSV → parsing → hasil tersimpan di MySQL/SQLite lewat tabel uploads,
 * upload_attempts, dan upload_rows.
 */
final class UploadPersistenceTest extends TestCase
{
    public function test_csv_upload_is_parsed_and_stored_in_database(): void
    {
        $id = str_repeat('d', 32);
        $csv = "Nama,Umur\nBudi,30\nSiti,25\n,,\n";

        $response = $this->post('/api/upload', [
            'id' => $id,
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

        $attempt = DB::table('upload_attempts')->where('upload_id', $id)->first();
        $this->assertNotNull($attempt);
        $this->assertSame('PARTIAL', $attempt->status);

        $this->assertSame(2, DB::table('upload_rows')->where('upload_id', $id)->where('kind', 'success')->count());
        $this->assertSame(1, DB::table('upload_rows')->where('upload_id', $id)->where('kind', 'failed')->count());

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
    }
}
