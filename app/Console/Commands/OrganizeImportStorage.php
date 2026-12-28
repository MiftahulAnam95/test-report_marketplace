<?php

namespace App\Console\Commands;

use App\Models\ImportFile;
use App\Services\Import\ImportStorageService;
use Illuminate\Console\Command;

/**
 * Menata file import lama ke struktur periode/active/history/failed.
 *
 * Versi berhasil terbaru untuk setiap toko + akun + periode + jenis file
 * menjadi active. Versi berhasil sebelumnya masuk history dan ditandai
 * superseded oleh versi sesudahnya. File gagal masuk history/failed,
 * sedangkan file yang masih queued/processing masuk staging.
 */
class OrganizeImportStorage extends Command
{
    protected $signature = 'imports:organize-storage {--dry-run : Tampilkan ringkasan tanpa memindahkan file atau mengubah database}';

    protected $description = 'Tata file import lama ke folder periode/active/history/failed berdasarkan registry database';

    public function handle(ImportStorageService $storage): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $minimal = ImportFile::query()
            ->select([
                'id', 'shop_id', 'marketplace_account_id', 'import_period_id',
                'file_type', 'status', 'created_at', 'finished_at',
            ])
            ->orderBy('id')
            ->get();

        $plans = [];

        foreach ($minimal as $row) {
            $plans[$row->id] = match ($row->status) {
                ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PARTIAL => [
                    'state' => ImportFile::STORAGE_HISTORY,
                    'current' => false,
                    'superseded_by_id' => null,
                    'superseded_at' => null,
                ],
                ImportFile::STATUS_FAILED => [
                    'state' => ImportFile::STORAGE_FAILED,
                    'current' => false,
                    'superseded_by_id' => null,
                    'superseded_at' => null,
                ],
                default => [
                    'state' => ImportFile::STORAGE_STAGING,
                    'current' => false,
                    'superseded_by_id' => null,
                    'superseded_at' => null,
                ],
            };
        }

        $successfulGroups = [];
        foreach ($minimal as $row) {
            if (! in_array($row->status, [ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PARTIAL], true)) {
                continue;
            }

            $key = implode('|', [
                $row->shop_id,
                $row->marketplace_account_id,
                $row->import_period_id,
                $row->file_type,
            ]);
            $successfulGroups[$key][] = $row;
        }

        foreach ($successfulGroups as $group) {
            $ordered = collect($group)->sortBy('id')->values();

            foreach ($ordered as $index => $row) {
                $isLatest = $index === $ordered->count() - 1;
                $successor = $isLatest ? null : $ordered[$index + 1];

                $plans[$row->id] = [
                    'state' => $isLatest ? ImportFile::STORAGE_ACTIVE : ImportFile::STORAGE_HISTORY,
                    'current' => $isLatest,
                    'superseded_by_id' => $successor?->id,
                    'superseded_at' => $successor
                        ? ($successor->finished_at ?? $successor->created_at)
                        : null,
                ];
            }
        }

        $counts = [
            'total' => 0,
            'planned' => 0,
            'already' => 0,
            'missing' => 0,
        ];

        ImportFile::query()
            ->with(['shop', 'account', 'period'])
            ->orderBy('id')
            ->chunkById(500, function ($files) use ($storage, $plans, $dryRun, &$counts): void {
                foreach ($files as $file) {
                    $plan = $plans[$file->id] ?? [
                        'state' => ImportFile::STORAGE_STAGING,
                        'current' => false,
                        'superseded_by_id' => null,
                        'superseded_at' => null,
                    ];

                    $counts['total']++;
                    $target = $storage->targetPathForState($file, $plan['state']);
                    $exists = (string) $file->stored_path !== ''
                        && $storage->diskFor($file)->exists($file->stored_path);

                    if (! $exists) {
                        $counts['missing']++;
                    }

                    if ((string) $file->stored_path === $target) {
                        $counts['already']++;
                    } else {
                        $counts['planned']++;
                    }

                    if ($this->output->isVerbose()) {
                        $this->line(sprintf(
                            '%s #%d [%s] %s -> %s',
                            $dryRun ? 'DRY-RUN' : 'ORGANIZE',
                            $file->id,
                            $plan['state'],
                            $file->stored_path ?: '(kosong)',
                            $target
                        ));
                    }

                    if (! $dryRun) {
                        $storage->organizeExistingFile(
                            $file,
                            $plan['state'],
                            (bool) $plan['current'],
                            $plan['superseded_by_id'] !== null ? (int) $plan['superseded_by_id'] : null,
                            $plan['superseded_at'],
                        );
                    }
                }
            });

        $this->info($dryRun
            ? 'Dry-run selesai. Tidak ada file yang dipindahkan dan tidak ada database yang diubah.'
            : 'Penataan storage import selesai.');

        $this->table(
            ['Total record', 'Perlu dipindahkan', 'Sudah sesuai', 'File tidak ditemukan di disk'],
            [[
                $counts['total'],
                $counts['planned'],
                $counts['already'],
                $counts['missing'],
            ]]
        );

        return self::SUCCESS;
    }
}
