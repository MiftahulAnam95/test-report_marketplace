<?php

namespace App\Jobs;

use App\Imports\BaseImportParser;
use App\Models\ImportFile;
use App\Models\ImportJob;
use App\Models\ImportStagingRow;
use App\Services\Import\Fingerprint;
use App\Services\Import\ImportStorageService;
use App\Services\Import\ParserRegistry;
use App\Services\Import\ProgressStream;
use App\Services\Import\RowInvalidException;
use App\Services\Import\SpreadsheetReader;
use App\Support\ActivityLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tahap 1 (parse): baca file laporan secara bertahap, cari baris header,
 * normalisasi tiap baris → import_staging_rows (chunk), catat baris rusak ke
 * import_errors. Setelah selesai, dispatch ProcessImportChunk per chunk dan
 * FinalizeImport.
 */
class ProcessImportFile implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 1800;

    public function __construct(public int $importFileId) {}

    public function handle(ParserRegistry $registry, ImportStorageService $storage): void
    {
        $file = ImportFile::find($this->importFileId);
        if ($file === null) {
            return;
        }

        $job = ImportJob::firstOrCreate(
            ['import_file_id' => $file->id, 'job_type' => 'parse', 'chunk_index' => 0],
            ['status' => 'pending', 'partition_year' => $file->period_year, 'partition_month' => $file->period_month],
        );
        if ($job->status === 'completed') {
            // Parse sudah pernah selesai (mis. job diulang oleh worker) → lanjutkan chunk.
            $this->dispatchChunks($file);

            return;
        }
        if (! in_array($file->status, [ImportFile::STATUS_QUEUED, ImportFile::STATUS_PROCESSING], true)) {
            return;
        }

        $job->update(['status' => 'running', 'attempts' => $job->attempts + 1, 'started_at' => now()]);
        $file->update(['status' => ImportFile::STATUS_PROCESSING, 'started_at' => $file->started_at ?? now()]);

        try {
            $this->parse($file, $registry, $storage);
            $job->update(['status' => 'completed', 'finished_at' => now()]);
            $this->dispatchChunks($file);
        } catch (Throwable $e) {
            $job->update(['status' => 'failed', 'finished_at' => now(), 'error_message' => mb_substr($e->getMessage(), 0, 60000)]);
            $this->markFailed($file, $e, $storage);
        }
    }

    private function parse(ImportFile $file, ParserRegistry $registry, ImportStorageService $storage): void
    {
        $parser = $registry->for($file->file_type);
        $path = $storage->diskFor($file)->path($file->stored_path);
        $reader = new SpreadsheetReader($path);
        $chunkSize = $this->chunkSize();
        $maxRows = (int) config('marketplace.import.max_rows', 250000);
        $scanLimit = (int) config('marketplace.import.header_scan_rows', 10);

        // Bersihkan sisa percobaan sebelumnya (retry).
        ImportStagingRow::where('import_file_id', $file->id)->delete();
        DB::table('import_errors')->where('import_file_id', $file->id)->delete();

        // Fase 3 (single-pass): header dicari dalam iterasi yang sama dengan
        // parsing data — file tidak lagi dibaca dua kali di tahap ini.
        $header = null;

        $now = now()->format('Y-m-d H:i:s');
        $occurrences = [];
        $chunkIndex = 0;
        $buffer = [];
        $errors = [];
        $bufferCount = 0;
        $dataRow = 0;
        $chunkTotals = [];   // chunkIndex => ['rows' => n, 'invalid' => n]

        $flush = function () use (&$buffer, &$errors, &$bufferCount, &$chunkIndex, &$chunkTotals, $file, $now): void {
            if ($buffer === []) {
                return;
            }
            $ci = $chunkIndex;
            $rows = $buffer;
            $errs = $errors;
            $bufCount = $bufferCount;
            DB::transaction(function () use ($rows, $errs, $file, $now, $ci, $bufCount, &$chunkTotals): void {
                foreach (array_chunk($rows, 500) as $batch) {
                    ImportStagingRow::insert($batch);
                }
                foreach (array_chunk($errs, 500) as $batch) {
                    DB::table('import_errors')->insert($batch);
                }
                $stat = $chunkTotals[$ci] ?? ['rows' => 0, 'invalid' => 0];
                ImportJob::updateOrCreate(
                    ['import_file_id' => $file->id, 'job_type' => 'chunk', 'chunk_index' => $ci],
                    [
                        'status' => 'pending',
                        'partition_year' => $file->period_year,
                        'partition_month' => $file->period_month,
                        'row_start' => $ci * $this->chunkSize() + 1,
                        'row_end' => $ci * $this->chunkSize() + $bufCount,
                        'total_rows' => (int) ($stat['rows'] ?? 0),
                        'failed_rows' => (int) ($stat['invalid'] ?? 0),
                    ],
                );
            });
            $buffer = [];
            $errors = [];
            $bufferCount = 0;
            $chunkIndex++;
        };

        foreach ($reader->rows() as $i => $raw) {
            if ($header === null) {
                if ($i >= $scanLimit) {
                    break;
                }
                if (! is_array($raw) || $raw === []) {
                    continue;
                }
                $match = BaseImportParser::findHeaderRow($file->file_type, [$i => $raw]);
                if ($match !== null) {
                    $header = $match['map'];
                }

                continue;
            }
            if (! is_array($raw) || $parser->isEmptyRow($raw)) {
                continue;
            }
            if ($dataRow >= $maxRows) {
                throw new \RuntimeException('Jumlah baris melebihi batas '.$maxRows.' baris per file.');
            }
            $dataRow++;
            $lineNo = $dataRow;

            try {
                $normalized = $parser->parse($raw, $header);
                $fingerprint = Fingerprint::forRow($file->file_type, $normalized);
                $occurrences[$fingerprint] = ($occurrences[$fingerprint] ?? 0) + 1;
                $lineKey = Fingerprint::lineKey($fingerprint, $occurrences[$fingerprint]);
                $staging = [
                    'import_file_id' => $file->id,
                    'partition_year' => $file->period_year,
                    'partition_month' => $file->period_month,
                    'row_number' => $lineNo,
                    'chunk_index' => $chunkIndex,
                    'status' => 'pending',
                    'fingerprint' => $fingerprint,
                    'line_key' => $lineKey,
                    'order_no' => isset($normalized['order_no']) && is_scalar($normalized['order_no']) ? (string) $normalized['order_no'] : null,
                    'raw_json' => json_encode($this->rawMap($raw, $header), JSON_UNESCAPED_UNICODE),
                    'normalized_json' => json_encode($normalized, JSON_UNESCAPED_UNICODE),
                    'error_text' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $chunkTotals[$chunkIndex]['rows'] = ($chunkTotals[$chunkIndex]['rows'] ?? 0) + 1;
            } catch (RowInvalidException $e) {
                $staging = [
                    'import_file_id' => $file->id,
                    'partition_year' => $file->period_year,
                    'partition_month' => $file->period_month,
                    'row_number' => $lineNo,
                    'chunk_index' => $chunkIndex,
                    'status' => 'invalid',
                    'fingerprint' => null,
                    'line_key' => null,
                    'order_no' => null,
                    'raw_json' => json_encode($raw, JSON_UNESCAPED_UNICODE),
                    'normalized_json' => null,
                    'error_text' => $e->getMessage(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $errors[] = $this->errorRow($file->id, $lineNo, $e->columnName, $e->errorCode, $e->getMessage(), $e->rawValue, $now, $file->period_year !== null ? (int) $file->period_year : null, $file->period_month !== null ? (int) $file->period_month : null);
                $chunkTotals[$chunkIndex]['invalid'] = ($chunkTotals[$chunkIndex]['invalid'] ?? 0) + 1;
            } catch (Throwable $e) {
                $staging = [
                    'import_file_id' => $file->id,
                    'partition_year' => $file->period_year,
                    'partition_month' => $file->period_month,
                    'row_number' => $lineNo,
                    'chunk_index' => $chunkIndex,
                    'status' => 'invalid',
                    'fingerprint' => null,
                    'line_key' => null,
                    'order_no' => null,
                    'raw_json' => json_encode($raw, JSON_UNESCAPED_UNICODE),
                    'normalized_json' => null,
                    'error_text' => 'Kesalahan tak terduga: '.$e->getMessage(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $errors[] = $this->errorRow($file->id, $lineNo, null, 'KESALAHAN_BARIS', 'Kesalahan tak terduga saat membaca baris: '.$e->getMessage(), null, $now, $file->period_year !== null ? (int) $file->period_year : null, $file->period_month !== null ? (int) $file->period_month : null);
                $chunkTotals[$chunkIndex]['invalid'] = ($chunkTotals[$chunkIndex]['invalid'] ?? 0) + 1;
            }

            $buffer[] = $staging;
            $bufferCount++;
            if ($bufferCount >= $chunkSize) {
                $flush();
            }
        }
        if ($header === null) {
            throw new \RuntimeException('Baris header kolom tidak ditemukan pada file yang tersimpan.');
        }
        $flush();

        // Hapus job chunk yang tidak punya baris valid (chunk isinya baris rusak semua).
        $validChunks = ImportStagingRow::query()
            ->where('import_file_id', $file->id)
            ->where('status', 'pending')
            ->groupBy('chunk_index')
            ->selectRaw('chunk_index, count(*) as c')
            ->pluck('c', 'chunk_index')
            ->all();

        ImportJob::query()
            ->where('import_file_id', $file->id)
            ->where('job_type', 'chunk')
            ->whereNotIn('chunk_index', array_map('intval', array_keys($validChunks)))
            ->update(['status' => 'completed', 'finished_at' => $now]);

        foreach ($validChunks as $ci => $count) {
            ImportJob::updateOrCreate(
                ['import_file_id' => $file->id, 'job_type' => 'chunk', 'chunk_index' => (int) $ci],
                ['total_rows' => (int) $count, 'status' => 'pending', 'partition_year' => $file->period_year, 'partition_month' => $file->period_month],
            );
        }

        $file->update([
            'total_rows' => $dataRow,
            'processed_rows' => 0,
            'success_rows' => 0,
            'failed_rows' => 0,
            'error_summary' => $dataRow === 0 ? 'Tidak ada baris data di dalam file.' : null,
        ]);
        ProgressStream::emit($file);
    }

    private function dispatchChunks(ImportFile $file): void
    {
        if ($file->total_rows === 0) {
            FinalizeImport::dispatch($file->id);

            return;
        }

        $chunks = ImportJob::query()
            ->where('import_file_id', $file->id)
            ->where('job_type', 'chunk')
            ->where('status', '!=', 'completed')
            ->orderBy('chunk_index')
            ->pluck('chunk_index')
            ->all();

        foreach ($chunks as $ci) {
            ProcessImportChunk::dispatch($file->id, (int) $ci);
        }
        // Bila tidak ada chunk tersisa (semua selesai), jadwalkan finalize.
        if ($chunks === []) {
            FinalizeImport::dispatch($file->id);
        } else {
            // Finalize juga dijadwalkan sebagai jaring pengaman; FinalizeImport
            // memeriksa sendiri apakah semua chunk sudah selesai.
            FinalizeImport::dispatch($file->id)->delay(now()->addSeconds(5));
        }
    }

    /**
     * Ukuran chunk aktif: override dari tabel settings (Pengaturan → Parameter
     * Import) bila ada, selain itu config marketplace.import.chunk_size.
     * Batas 50..5000 baris agar bulk insert tetap aman untuk MySQL & SQLite.
     */
    private function chunkSize(): int
    {
        return \App\Models\Setting::intValue(
            'import.chunk_size',
            (int) config('marketplace.import.chunk_size', 500),
            50,
            5000,
        );
    }

    private function errorRow(int $fileId, int $rowNumber, ?string $column, string $code, string $message, ?string $rawValue, string $now, ?int $year = null, ?int $month = null): array
    {
        return [
            'import_file_id' => $fileId,
            'partition_year' => $year,
            'partition_month' => $month,
            'row_number' => $rowNumber,
            'column_name' => $column !== null ? mb_substr($column, 0, 150) : null,
            'severity' => 'error',
            'error_code' => mb_substr($code, 0, 50),
            'message' => $message,
            'raw_value' => $rawValue !== null ? mb_substr($rawValue, 0, 2000) : null,
            'created_at' => $now,
        ];
    }

    /** @param array<int,mixed> $raw @param array<string,int> $headerMap */
    private function rawMap(array $raw, array $headerMap): array
    {
        $out = [];
        foreach ($headerMap as $canonical => $index) {
            $out[$canonical] = $raw[$index] ?? null;
        }

        return $out;
    }

    private function markFailed(ImportFile $file, Throwable $e, ImportStorageService $storage): void
    {
        $file->update([
            'status' => ImportFile::STATUS_FAILED,
            'finished_at' => now(),
            'error_summary' => mb_substr($e->getMessage(), 0, 60000),
        ]);

        try {
            $storage->transitionToFailed($file->fresh() ?? $file);
        } catch (Throwable $storageError) {
            report($storageError);
        }

        ProgressStream::emit($file->fresh() ?? $file);
        ActivityLogger::log('import_failed', 'Import file "'.$file->original_name.'" gagal: '.$e->getMessage(), ImportFile::class, $file->id);
    }
}
