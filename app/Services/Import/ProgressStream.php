<?php

namespace App\Services\Import;

use App\Models\ImportFile;
use Throwable;

/**
 * Baris progres NDJSON untuk respons stream upload (queue=sync).
 *
 * Saat aktif (dipanggil controller di dalam stream sebelum dispatch), setiap
 * update progres di job ditulis sebagai satu baris JSON ke respons — klien
 * melihat persentase nyata, jumlah baris, dan ETA selama parsing berjalan.
 * Di luar stream (worker database / upload tanpa header stream) no-op.
 */
final class ProgressStream
{
    private static bool $active = false;

    public static function begin(): void
    {
        self::$active = true;
    }

    public static function end(): void
    {
        self::$active = false;
    }

    public static function emit(ImportFile $file): void
    {
        if (! self::$active) {
            return;
        }

        try {
            $file->refresh();
        } catch (Throwable) {
            return;
        }

        self::write([
            'type' => 'progress',
            'status' => $file->status,
            'status_label' => $file->statusLabel(),
            'percent' => $file->progressPercent(),
            'total_rows' => (int) $file->total_rows,
            'processed_rows' => (int) $file->processed_rows,
            'success_rows' => (int) $file->success_rows,
            'failed_rows' => (int) $file->failed_rows,
            'eta_seconds' => $file->etaSeconds(),
            'finished' => in_array($file->status, [ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PARTIAL, ImportFile::STATUS_FAILED], true),
        ]);
    }

    private static function write(array $payload): void
    {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE)."\n";
        // Di environment testing, biarkan tertangkap ob_start() milik tes.
        if (! app()->environment('testing')) {
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
        }
    }
}
