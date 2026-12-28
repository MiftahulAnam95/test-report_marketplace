<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\MarketplaceAccount;
use App\Models\Shop;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Penyimpanan file import berdasarkan lifecycle versi.
 *
 * Struktur path selalu mengikuti periode laporan:
 *   imports/{YYYY}/{YYYY-MM}/{staging|active|history|history/failed}/
 *          {marketplace}/{shop_code}/{filename}
 *
 * Database `import_files` adalah registry/penunjuk kebenaran untuk versi
 * aktif. Folder hanya cerminan fisiknya, sehingga disk dapat diganti dari
 * local ke S3/MinIO tanpa mengubah alur bisnis.
 */
class ImportStorageService
{
    public function diskName(): string
    {
        return (string) config('marketplace.import.disk', 'local');
    }

    public function disk(): Filesystem
    {
        return Storage::disk($this->diskName());
    }

    public function diskFor(ImportFile $file): Filesystem
    {
        return Storage::disk($file->storageDiskName());
    }

    public function stagingPath(Shop $shop, MarketplaceAccount $account, string $periodStart, string $filename): string
    {
        $year = substr($periodStart, 0, 4);
        $month = substr($periodStart, 5, 2);

        return implode('/', [
            'imports',
            $year,
            $year.'-'.$month,
            ImportFile::STORAGE_STAGING,
            $this->segment($account->marketplace),
            $this->segment($shop->code),
            ltrim($filename, '/'),
        ]);
    }

    public function targetPathForState(ImportFile $file, string $state): string
    {
        $file->loadMissing(['shop', 'account', 'period']);

        return match ($state) {
            ImportFile::STORAGE_ACTIVE => $this->buildPath($file, ImportFile::STORAGE_ACTIVE),
            ImportFile::STORAGE_HISTORY => $this->historyTarget($file, false),
            ImportFile::STORAGE_FAILED => $this->historyTarget($file, true),
            ImportFile::STORAGE_ARCHIVED => $this->buildPath($file, ImportFile::STORAGE_ARCHIVED),
            default => $this->buildPath($file, ImportFile::STORAGE_STAGING),
        };
    }

    /**
     * Jadikan file ini satu-satunya versi aktif untuk kunci alami
     * toko + akun + periode + jenis file. Versi aktif sebelumnya
     * dipindahkan ke history sebelum file baru masuk active.
     */
    public function transitionToActive(ImportFile $file): ImportFile
    {
        $result = null;

        DB::transaction(function () use ($file, &$result): void {
            $locked = ImportFile::query()
                ->whereKey($file->id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->loadMissing(['shop', 'account', 'period']);

            // Kunci baris periode agar promosi dua upload bersamaan untuk
            // toko + akun + periode + jenis file yang sama terserialisasi.
            if ($locked->import_period_id) {
                ImportPeriod::query()->whereKey($locked->import_period_id)->lockForUpdate()->first();
            }

            $currents = ImportFile::query()
                ->where('shop_id', $locked->shop_id)
                ->where('marketplace_account_id', $locked->marketplace_account_id)
                ->where('import_period_id', $locked->import_period_id)
                ->where('file_type', $locked->file_type)
                ->whereKeyNot($locked->id)
                ->where('is_current', true)
                ->lockForUpdate()
                ->orderByDesc('id')
                ->get();

            $disk = $this->diskFor($locked);
            $moved = [];

            try {
                foreach ($currents as $current) {
                    $current->loadMissing(['shop', 'account', 'period']);
                    $historyPath = $this->moveTo($disk, (string) $current->stored_path, $this->historyTarget($current, false), $moved);

                    $current->update([
                        'storage_disk' => $this->diskName(),
                        'storage_state' => ImportFile::STORAGE_HISTORY,
                        'is_current' => false,
                        'stored_path' => $historyPath,
                        'superseded_by_id' => $locked->id,
                        'superseded_at' => now(),
                    ]);
                }

                $activePath = $this->moveTo(
                    $disk,
                    (string) $locked->stored_path,
                    $this->targetPathForState($locked, ImportFile::STORAGE_ACTIVE),
                    $moved
                );

                $locked->update([
                    'storage_disk' => $this->diskName(),
                    'storage_state' => ImportFile::STORAGE_ACTIVE,
                    'is_current' => true,
                    'stored_path' => $activePath,
                    'superseded_by_id' => null,
                    'superseded_at' => null,
                ]);
            } catch (Throwable $e) {
                $this->rollbackMoves($disk, $moved);
                throw $e;
            }

            $result = $locked->fresh();
        });

        return $result;
    }

    /** Pindahkan file yang gagal ke history/failed tanpa mengubah versi aktif lain. */
    public function transitionToFailed(ImportFile $file): ImportFile
    {
        $result = null;

        DB::transaction(function () use ($file, &$result): void {
            $locked = ImportFile::query()
                ->whereKey($file->id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->loadMissing(['shop', 'account', 'period']);

            $currentPath = str_replace('\\', '/', (string) $locked->stored_path);
            if ($locked->storage_state === ImportFile::STORAGE_FAILED
                && str_contains($currentPath, '/history/failed/')) {
                $result = $locked->fresh();

                return;
            }

            $disk = $this->diskFor($locked);
            $moved = [];

            try {
                $failedPath = $this->moveTo(
                    $disk,
                    (string) $locked->stored_path,
                    $this->historyTarget($locked, true),
                    $moved
                );

                $locked->update([
                    'storage_disk' => $this->diskName(),
                    'storage_state' => ImportFile::STORAGE_FAILED,
                    'is_current' => false,
                    'stored_path' => $failedPath,
                    'superseded_by_id' => $locked->is_current ? null : $locked->superseded_by_id,
                    'superseded_at' => $locked->is_current ? now() : $locked->superseded_at,
                ]);
            } catch (Throwable $e) {
                $this->rollbackMoves($disk, $moved);
                throw $e;
            }

            $result = $locked->fresh();
        });

        return $result;
    }

    /**
     * Pindahkan satu record lama ke path/state yang ditentukan.
     * Dipakai perintah imports:organize-storage untuk penataan awal.
     */
    public function organizeExistingFile(
        ImportFile $file,
        string $state,
        bool $isCurrent = false,
        ?int $supersededById = null,
        mixed $supersededAt = null,
    ): ImportFile {
        $result = null;

        DB::transaction(function () use ($file, $state, $isCurrent, $supersededById, $supersededAt, &$result): void {
            $locked = ImportFile::query()
                ->whereKey($file->id)
                ->lockForUpdate()
                ->firstOrFail();
            $locked->loadMissing(['shop', 'account', 'period']);

            $disk = $this->diskFor($locked);
            $moved = [];
            [$year, $month] = $this->periodParts($locked);

            try {
                $targetPath = $this->moveTo(
                    $disk,
                    (string) $locked->stored_path,
                    $this->targetPathForState($locked, $state),
                    $moved
                );

                $locked->update([
                    'storage_disk' => $this->diskName(),
                    'storage_state' => $state,
                    'is_current' => $isCurrent,
                    'period_year' => $year,
                    'period_month' => $month,
                    'stored_path' => $targetPath,
                    'superseded_by_id' => $state === ImportFile::STORAGE_ACTIVE ? null : $supersededById,
                    'superseded_at' => $state === ImportFile::STORAGE_ACTIVE
                        ? null
                        : ($supersededAt ?? $locked->superseded_at ?? now()),
                ]);
            } catch (Throwable $e) {
                $this->rollbackMoves($disk, $moved);
                throw $e;
            }

            $result = $locked->fresh();
        });

        return $result;
    }

    public function delete(ImportFile $file): void
    {
        if ((string) $file->stored_path === '') {
            return;
        }

        $disk = $this->diskFor($file);
        if ($disk->exists($file->stored_path)) {
            $disk->delete($file->stored_path);
        }
    }

    private function buildPath(ImportFile $file, string $segment, ?string $filename = null): string
    {
        [$year, $month] = $this->periodParts($file);
        $basename = $filename
            ?? basename(str_replace('\\', '/', (string) ($file->stored_path ?: $file->standard_name)));

        return implode('/', [
            'imports',
            sprintf('%04d', $year),
            sprintf('%04d-%02d', $year, $month),
            $segment,
            $this->segment($file->account?->marketplace ?? 'marketplace'),
            $this->segment($file->shop?->code ?? ('shop-'.$file->shop_id)),
            ltrim($basename, '/'),
        ]);
    }

    private function historyTarget(ImportFile $file, bool $failed): string
    {
        $currentPath = str_replace('\\', '/', (string) $file->stored_path);

        if ($failed && str_contains($currentPath, '/history/failed/')) {
            return $currentPath;
        }

        if (! $failed
            && str_contains($currentPath, '/history/')
            && ! str_contains($currentPath, '/history/failed/')) {
            return $currentPath;
        }

        $basename = basename($currentPath !== '' ? $currentPath : (string) $file->standard_name);
        $filename = now()->format('Y-m-d_H-i-s').'_'.$basename;

        return $this->buildPath($file, $failed ? 'history/failed' : ImportFile::STORAGE_HISTORY, $filename);
    }

    /** @param array<int, array{from:string,to:string}> $moved */
    private function moveTo(Filesystem $disk, string $from, string $to, array &$moved): string
    {
        $from = ltrim(str_replace('\\', '/', $from), '/');
        $to = ltrim(str_replace('\\', '/', $to), '/');

        if ($from === $to) {
            return $to;
        }

        if ($disk->exists($to) && ! $disk->exists($from)) {
            return $to;
        }

        if ($disk->exists($to)) {
            $to = $this->uniqueDestination($to);
        }

        $directory = dirname($to);
        if ($directory !== '.' && $directory !== '') {
            $disk->makeDirectory($directory);
        }

        if ($from !== '' && $disk->exists($from)) {
            $disk->move($from, $to);
            $moved[] = ['from' => $from, 'to' => $to];
        }

        return $to;
    }

    /** @param array<int, array{from:string,to:string}> $moved */
    private function rollbackMoves(Filesystem $disk, array $moved): void
    {
        foreach (array_reverse($moved) as $move) {
            try {
                if ($disk->exists($move['to']) && ! $disk->exists($move['from'])) {
                    $disk->makeDirectory(dirname($move['from']));
                    $disk->move($move['to'], $move['from']);
                }
            } catch (Throwable) {
                // Rollback filesystem bersifat best-effort; error asli tetap dilempar pemanggil.
            }
        }
    }

    private function uniqueDestination(string $path): string
    {
        $directory = dirname($path);
        $filename = basename($path);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);
        $stem = pathinfo($filename, PATHINFO_FILENAME);
        $candidate = $stem.'_'.Str::lower(Str::random(8)).($extension !== '' ? '.'.$extension : '');

        return ($directory !== '.' && $directory !== '' ? $directory.'/' : '').$candidate;
    }

    /** @return array{0:int,1:int} */
    private function periodParts(ImportFile $file): array
    {
        $file->loadMissing(['period']);

        if ($file->period_year && $file->period_month) {
            return [(int) $file->period_year, (int) $file->period_month];
        }

        if ($file->period) {
            return [(int) $file->period->year, (int) $file->period->month];
        }

        $date = $file->created_at ?? now();

        return [(int) $date->format('Y'), (int) $date->format('n')];
    }

    private function segment(mixed $value): string
    {
        $segment = Str::lower(trim((string) $value));
        $segment = preg_replace('/[^a-z0-9._-]+/', '-', $segment) ?? '';
        $segment = trim($segment, '-.');

        return $segment !== '' ? $segment : 'unknown';
    }
}
