<?php

namespace App\Console\Commands;

use App\Services\Archive\ArchiveYearService;
use Illuminate\Console\Command;

/**
 * Membuat snapshot arsip per tahun (Fase 2).
 *
 * Contoh:
 *   php artisan imports:archive-year 2025
 *   php artisan imports:archive-year 2025 --dry-run
 *
 * Perintah ini TIDAK menghapus data panas. Hasilnya adalah tabel
 * *_archive + registry archive_year_runs + import_files.archived_at.
 * Dry-run hanya melaporkan perkiraan jumlah baris per tabel besar untuk
 * tahun tersebut.
 */
class ArchiveImportYear extends Command
{
    protected $signature = 'imports:archive-year {year : Tahun arsip, mis. 2025} {--dry-run : Hitung perkiraan baris tanpa menyalin}';

    protected $description = 'Snapshot arsip tahunan tabel transaksi/import ke tabel *_archive (tanpa menghapus data panas)';

    public function handle(ArchiveYearService $service): int
    {
        $year = (int) $this->argument('year');
        if ($year < 2000 || $year > 2100) {
            $this->error('Tahun tidak valid: '.$year);

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            foreach ($this->dryRunCounts($year) as $table => $count) {
                $this->line(sprintf('%-28s %10d', $table, $count));
            }
            $this->info('Dry-run selesai. Tidak ada data yang disalin.');

            return self::SUCCESS;
        }

        $this->info('Mengarsipkan tahun '.$year.' ...');
        $result = $service->run($year);

        foreach ($result['counts'] as $table => $count) {
            $this->line(sprintf('%-28s %10d  checksum %s', $table, $count, substr($result['checksums'][$table] ?? '', 0, 16)));
        }
        $this->info('Arsip tahun '.$year.' selesai. Data panas tidak dihapus.');

        return self::SUCCESS;
    }

    /** @return array<string,int> */
    private function dryRunCounts(int $year): array
    {
        $counts = [];
        foreach (['sales_orders', 'sales_order_items', 'sales_order_events', 'sales_returns', 'sales_return_items', 'transaction_financials', 'import_jobs', 'import_errors'] as $table) {
            $counts[$table] = \Illuminate\Support\Facades\DB::table($table)->where('partition_year', $year)->count();
        }
        $counts['import_files'] = \Illuminate\Support\Facades\DB::table('import_files')->where('period_year', $year)->count();

        return $counts;
    }
}
