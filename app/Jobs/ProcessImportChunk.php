<?php

namespace App\Jobs;

use App\Models\ImportFile;
use App\Models\ImportJob;
use App\Models\ImportStagingRow;
use App\Services\Import\ProgressStream;
use App\Services\Import\RowInvalidException;
use App\Services\Transaction\RowApplier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Tahap 2: terapkan baris staging milik satu chunk ke tabel transaksi utama
 * (upsert idempoten). Setiap chunk berdiri sendiri sehingga bisa diproses
 * paralel oleh beberapa worker; progress dihitung dari processed_rows nyata.
 */
class ProcessImportChunk implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 900;

    public function __construct(public int $importFileId, public int $chunkIndex) {}

    public function handle(RowApplier $applier): void
    {
        $file = ImportFile::find($this->importFileId);
        if ($file === null || in_array($file->status, [ImportFile::STATUS_COMPLETED, ImportFile::STATUS_FAILED], true)) {
            return;
        }
        $job = ImportJob::firstOrCreate(
            ['import_file_id' => $file->id, 'job_type' => 'chunk', 'chunk_index' => $this->chunkIndex],
            ['status' => 'pending', 'partition_year' => $file->period_year, 'partition_month' => $file->period_month],
        );
        if ($job->status === 'completed') {
            return;
        }
        $job->update(['status' => 'running', 'attempts' => $job->attempts + 1, 'started_at' => now()]);

        $processed = 0;
        $success = 0;
        $failed = 0;
        $newRows = 0;
        $updatedRows = 0;
        $unchangedRows = 0;
        /** @var array<int, int> id staging yang berhasil — diperbarui massal */
        $appliedIds = [];

        $flushApplied = function () use (&$appliedIds): void {
            if ($appliedIds === []) {
                return;
            }
            foreach (array_chunk($appliedIds, 200) as $batch) {
                ImportStagingRow::query()->whereIn('id', $batch)->update(['status' => 'applied', 'updated_at' => now()]);
            }
            $appliedIds = [];
        };

        $rows = collect();
        try {
            $rows = ImportStagingRow::query()
                ->where('import_file_id', $file->id)
                ->where('chunk_index', $this->chunkIndex)
                ->where('status', 'pending')
                ->orderBy('row_number')
                ->get();

            // Optimasi PHASE 9: pindai pesanan & produk yang sudah ada sekali per chunk
            // (satu query whereIn) lalu tulis produk baru secara massal di akhir.
            $normalizedRows = $rows->map(function (ImportStagingRow $staging): array {
                $normalized = is_array($staging->normalized_json) ? $staging->normalized_json : json_decode((string) $staging->normalized_json, true);

                return is_array($normalized) ? $normalized : [];
            });
            $applier->beginChunk($file, $normalizedRows);

            // Fase 3: satu transaksi untuk seluruh chunk; transaksi per baris
            // di bawah menjadi savepoint. Satu commit per 500 baris alih-alih
            // 500 commit (sangat terasa di MySQL/InnoDB). Baris yang gagal
            // tetap di-rollback ke savepoint-nya sendiri lalu proses lanjut;
            // bila chunk gagal total, seluruh chunk ter-rollback dan baris
            // staging tetap pending untuk diulang worker berikutnya.
            DB::beginTransaction();
            try {
            foreach ($rows as $idx => $staging) {
                $processed++;
                try {
                    $normalized = $normalizedRows[$idx] ?? [];
                    if ($normalized === []) {
                        throw new RowInvalidException('DATA_STAGING_RUSAK', 'Data staging tidak bisa dibaca.');
                    }
                    $outcome = DB::transaction(function () use ($file, $applier, $normalized, $staging): string {
                        $res = $applier->apply($file, $file->file_type, $normalized, (string) $staging->line_key, (int) $staging->row_number);

                        return $res['outcome'];
                    });
                    $success++;
                    $appliedIds[] = (int) $staging->id;
                    if (count($appliedIds) >= 200) {
                        $flushApplied();
                    }
                    match ($outcome) {
                        'new' => $newRows++,
                        'updated' => $updatedRows++,
                        default => $unchangedRows++,
                    };
                } catch (RowInvalidException $e) {
                    $failed++;
                    $applier->invalidateOrderCache(); // rollback → jangan pakai model basi di baris berikutnya
                    $staging->update(['status' => 'invalid', 'error_text' => $e->getMessage()]);
                    DB::table('import_errors')->insert([
                        'import_file_id' => $file->id,
                        'partition_year' => $file->period_year,
                        'partition_month' => $file->period_month,
                        'row_number' => $staging->row_number,
                        'column_name' => $e->columnName !== null ? mb_substr($e->columnName, 0, 150) : null,
                        'severity' => 'error',
                        'error_code' => mb_substr($e->errorCode, 0, 50),
                        'message' => $e->getMessage(),
                        'raw_value' => $e->rawValue !== null ? mb_substr($e->rawValue, 0, 2000) : null,
                        'created_at' => now()->format('Y-m-d H:i:s'),
                    ]);
                } catch (Throwable $e) {
                    $failed++;
                    $applier->invalidateOrderCache(); // rollback → jangan pakai model basi di baris berikutnya
                    $staging->update(['status' => 'invalid', 'error_text' => mb_substr($e->getMessage(), 0, 60000)]);
                    DB::table('import_errors')->insert([
                        'import_file_id' => $file->id,
                        'partition_year' => $file->period_year,
                        'partition_month' => $file->period_month,
                        'row_number' => $staging->row_number,
                        'column_name' => null,
                        'severity' => 'error',
                        'error_code' => 'KESALAHAN_BARIS',
                        'message' => 'Kesalahan saat memproses baris: '.$e->getMessage(),
                        'raw_value' => null,
                        'created_at' => now()->format('Y-m-d H:i:s'),
                    ]);
                }
            }
            $flushApplied();
            // Keuangan transaksi disinkronkan massal sebelum commit, agar
            // kegagalannya ikut membatalkan chunk secara utuh.
            $applier->flushFinances();
            DB::commit();
            // Event transaksi ditulis setelah commit chunk (bulk insert);
            // bila chunk di-rollback, event ikut dibuang di endChunk().
            $applier->flushEvents();
            } catch (Throwable $inner) {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }

                throw $inner;
            }
        } catch (Throwable $e) {
            $job->update(['status' => 'failed', 'finished_at' => now(), 'error_message' => mb_substr($e->getMessage(), 0, 60000)]);
            throw $e;
        } finally {
            $applier->endChunk();
        }

        $job->update([
            'status' => 'completed',
            'finished_at' => now(),
            'processed_rows' => $processed,
            'success_rows' => $success,
            'failed_rows' => $failed,
            'new_rows' => $newRows,
            'updated_rows' => $updatedRows,
            'unchanged_rows' => $unchangedRows,
        ]);

        // Progress nyata: jumlah baris yang sudah diproses di semua chunk.
        $this->refreshFileProgress($file);

        FinalizeImport::dispatch($file->id)->delay(now()->addSeconds(1));
    }

    public static function refreshFileProgress(ImportFile $file): void
    {
        $agg = ImportJob::query()
            ->where('import_file_id', $file->id)
            ->where('job_type', 'chunk')
            ->selectRaw('coalesce(sum(processed_rows),0) p, coalesce(sum(success_rows),0) s, coalesce(sum(failed_rows),0) f')
            ->first();

        $file->update([
            'processed_rows' => (int) ($agg->p ?? 0),
            'success_rows' => (int) ($agg->s ?? 0),
            'failed_rows' => max((int) $file->failed_rows, (int) ($agg->f ?? 0)),
        ]);
        ProgressStream::emit($file);
    }
}
