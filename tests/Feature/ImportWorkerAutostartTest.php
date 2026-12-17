<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Self-healing worker antrean: import:work bersifat singleton (flock), dan
 * endpoint progress menyalakan ulang worker bila tidak ada yang hidup —
 * komputer yang servernya dimulai tanpa serve.bat tidak macet di
 * "Menunggu antrean worker...".
 */
class ImportWorkerAutostartTest extends TestCase
{
    public function test_import_work_keluar_bila_worker_sudah_berjalan(): void
    {
        // Lolosi cek sync agar masuk jalur lock (di tes default QUEUE_CONNECTION=sync).
        config(['queue.default' => 'database']);

        $lockPath = storage_path('framework/import-worker.lock');
        @mkdir(dirname($lockPath), 0775, true);
        $fh = fopen($lockPath, 'c');
        $this->assertTrue(flock($fh, LOCK_EX | LOCK_NB), 'tes harus memegang lock dulu');

        try {
            Artisan::call('import:work');
            $out = Artisan::output();
            $this->assertStringContainsString('sudah berjalan', $out);
            $this->assertStringNotContainsString('Menjalankan', $out);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
            config(['queue.default' => 'sync']);
        }
    }

    public function test_import_work_sync_tidak_butuh_worker(): void
    {
        Artisan::call('import:work');
        $this->assertStringContainsString('sync', Artisan::output());
    }
}
