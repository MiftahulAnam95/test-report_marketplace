<?php

namespace App\Jobs;

use App\Models\ImportFile;
use App\Models\ImportJob;
use App\Services\Import\ImportStorageService;
use App\Services\Import\ProgressStream;
use App\Services\Transaction\FinanceService;
use App\Support\ActivityLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tahap 3: sinkronkan ringkasan file & status akhir setelah semua chunk selesai.
 * Bila masih ada chunk yang belum selesai, finalisasi ditunda (retry) — tidak
 * pernah menandai file selesai sebelum progress nyata mencapai 100%.
 */
class FinalizeImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $importFileId) {}

    public function handle(ImportStorageService $storage): void
    {
        $file = ImportFile::find($this->importFileId);
        if ($file === null || in_array($file->status, [ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PARTIAL, ImportFile::STATUS_FAILED], true)) {
            return;
        }

        $chunkJobs = ImportJob::query()
            ->where('import_file_id', $file->id)
            ->where('job_type', 'chunk')
            ->get();

        $pending = $chunkJobs->whereIn('status', ['pending', 'running'])->count();
        if ($pending > 0) {
            // Masih ada chunk berjalan. Pada antrean async, jadwalkan finalisasi
            // ulang; pada driver sync, chunk dijalankan inline oleh ProcessImportFile
            // yang akan memanggil finalize lagi setelah semua chunk selesai.
            if (config('queue.default') !== 'sync') {
                self::dispatch($file->id)->delay(now()->addSeconds(3));
            }

            return;
        }

        $failedJobs = $chunkJobs->where('status', 'failed')->count();
        $sumProcessed = (int) $chunkJobs->sum('processed_rows');
        $sumSuccess = (int) $chunkJobs->sum('success_rows');
        $sumFailed = (int) $chunkJobs->sum('failed_rows');
        $sumNew = (int) $chunkJobs->sum('new_rows');
        $sumUpdated = (int) $chunkJobs->sum('updated_rows');
        $sumUnchanged = (int) $chunkJobs->sum('unchanged_rows');

        // Baris rusak saat parse = staging invalid tanpa fingerprint (line_key null).
        $parseInvalid = (int) \App\Models\ImportStagingRow::query()
            ->where('import_file_id', $file->id)
            ->where('status', 'invalid')
            ->whereNull('fingerprint')
            ->count();

        $processed = $parseInvalid + $sumProcessed;
        $failed = $parseInvalid + $sumFailed;
        $success = $sumSuccess;

        $status = match (true) {
            $failedJobs > 0 && $success === 0 => ImportFile::STATUS_FAILED,
            $file->total_rows === 0 => ImportFile::STATUS_FAILED,
            $failed > 0 && $success > 0 => ImportFile::STATUS_PARTIAL,
            $failed > 0 && $success === 0 => ImportFile::STATUS_FAILED,
            default => ImportFile::STATUS_COMPLETED,
        };

        $summary = null;
        if ($status === ImportFile::STATUS_FAILED) {
            $summary = $failedJobs > 0
                ? 'Sebagian chunk gagal diproses. Periksa import_errors dan job yang gagal.'
                : ($file->total_rows === 0 ? 'Tidak ada baris data yang bisa diproses di dalam file.' : $failed.' baris gagal dan tidak ada baris yang berhasil diproses.');
        } elseif ($status === ImportFile::STATUS_PARTIAL) {
            $summary = $failed.' dari '.$file->total_rows.' baris gagal; baris valid tetap diproses. Lihat daftar error untuk detail.';
        }

        // Lifecycle storage mengikuti hasil akhir. Transisi dilakukan
        // sebelum status terminal ditulis agar kegagalan pemindahan file
        // tidak menyisakan record sukses yang masih berada di staging.
        if (in_array($status, [ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PARTIAL], true)) {
            $storage->transitionToActive($file);
        } else {
            $storage->transitionToFailed($file);
        }

        $file->update([
            'status' => $status,
            'processed_rows' => $processed,
            'success_rows' => $success,
            'failed_rows' => $failed,
            'new_rows' => $sumNew,
            'updated_rows' => $sumUpdated,
            'unchanged_rows' => $sumUnchanged,
            'error_summary' => $summary,
            'finished_at' => now(),
        ]);
        ProgressStream::emit($file);

        ActivityLogger::log(
            $status === ImportFile::STATUS_FAILED ? 'import_failed' : 'import_completed',
            'Import '.$file->fileTypeLabel().' "'.$file->original_name.'" selesai: '.$sumNew.' baru, '.$sumUpdated.' diperbarui, '.$sumUnchanged.' tidak berubah, '.$failed.' gagal.',
            ImportFile::class,
            $file->id,
            ['status' => $status, 'total' => $file->total_rows, 'new' => $sumNew, 'updated' => $sumUpdated, 'unchanged' => $sumUnchanged, 'failed' => $failed],
        );
    }
}
