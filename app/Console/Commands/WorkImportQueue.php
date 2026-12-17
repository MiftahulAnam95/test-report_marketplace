<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Menjalankan N worker antrean paralel (default dari config marketplace.import.workers).
 *
 *   php artisan import:work            → 3 worker sampai Ctrl+C
 *   php artisan import:work --once     → proses semua job yang ada lalu keluar
 *   php artisan import:work --workers=2 --once
 *
 * Dipakai oleh serve.php / serve.bat supaya user tidak perlu membuka jendela
 * terminal terpisah. Bila QUEUE_CONNECTION=sync, tidak ada yang perlu dijalankan.
 */
class WorkImportQueue extends Command
{
    protected $signature = 'import:work {--once : Proses semua job yang tersedia lalu berhenti} {--workers= : Jumlah worker paralel} {--stop-when-empty : Alias --once}';

    protected $description = 'Jalankan worker antrean import (default 3 worker paralel)';

    public function handle(): int
    {
        if (config('queue.default') === 'sync') {
            $this->info('QUEUE_CONNECTION=sync: import berjalan langsung saat upload, worker tidak diperlukan.');

            return self::SUCCESS;
        }

        $defaultWorkers = \App\Models\Setting::intValue('import.workers', (int) config('marketplace.import.workers', 3), 1, 16);
        $workers = max(1, min(16, (int) ($this->option('workers') ?: $defaultWorkers)));
        $once = (bool) ($this->option('once') || $this->option('stop-when-empty'));

        $isWindows = DIRECTORY_SEPARATOR === '\\';
        $php = PHP_BINARY;

        if (! $once) {
            // Singleton: hanya satu proses import:work yang hidup. flock otomatis
            // dilepas OS saat proses mati, jadi worker baru bisa mengambil alih.
            $lockHandle = @fopen(storage_path('framework/import-worker.lock'), 'c');
            if ($lockHandle === false || ! @flock($lockHandle, LOCK_EX | LOCK_NB)) {
                $this->info('Worker antrean import sudah berjalan di proses lain — keluar.');
                if (is_resource($lockHandle)) {
                    @fclose($lockHandle);
                }

                return self::SUCCESS;
            }
            // $lockHandle sengaja tidak ditutup: dipegang selama command hidup.
        }

        if ($once) {
            // Proses berurutan sampai antrean kosong (dipakai tes & satu kali jalan).
            $guard = 0;
            while ($guard < 400) {
                $guard++;
                if (! $this->hasPendingJobs()) {
                    break;
                }
                $next = $this->nextAvailableAt();
                if ($next !== null && $next > time()) {
                    sleep(min(5, max(1, $next - time())));
                }
                Artisan::call('queue:work', [
                    '--stop-when-empty' => true,
                    '--tries' => 3,
                    '--sleep' => 0,
                    '--timeout' => 1800,
                ]);
                $output = trim(Artisan::output());
                if ($output !== '' && $this->option('verbose')) {
                    $this->line($output);
                }
            }

            return self::SUCCESS;
        }

        $this->info('Menjalankan '.$workers.' worker antrean import (Ctrl+C untuk berhenti) ...');
        $commands = [];
        for ($i = 1; $i <= $workers; $i++) {
            $commands[] = escapeshellarg($php).' artisan queue:work --tries=3 --sleep=1 --timeout=1800';
        }
        if ($isWindows) {
            // start /B menjalankan tiap worker di latar belakang jendela yang sama.
            foreach ($commands as $cmd) {
                pclose(popen('start /B "" '.$cmd, 'r'));
                usleep(250000);
            }
            // Tunggu sampai Ctrl+C.
            while (true) {
                sleep(5);
                if (! $this->hasPendingJobs() && ! $this->hasReservedJobs()) {
                    // Tetap hidup agar job baru langsung ditangani; cukup tidur.
                }
            }
        }

        // Non-Windows: satu proses dengan beberapa worker via & dan wait.
        $joined = implode(' & ', $commands).' & wait';
        passthru($joined);

        return self::SUCCESS;
    }

    private function hasPendingJobs(): bool
    {
        try {
            return \Illuminate\Support\Facades\DB::table((string) config('queue.connections.database.table', 'jobs'))
                ->whereNull('reserved_at')
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private function nextAvailableAt(): ?int
    {
        try {
            $value = \Illuminate\Support\Facades\DB::table((string) config('queue.connections.database.table', 'jobs'))
                ->whereNull('reserved_at')
                ->min('available_at');

            return $value !== null ? (int) $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function hasReservedJobs(): bool
    {
        try {
            return \Illuminate\Support\Facades\DB::table((string) config('queue.connections.database.table', 'jobs'))
                ->whereNotNull('reserved_at')
                ->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
