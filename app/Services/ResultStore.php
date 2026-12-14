<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Penyimpanan metadata upload, ringkasan attempt, dan detail row di MySQL.
 *
 *  uploads         : satu baris per file (metadata + ringkasan attempt terakhir)
 *  upload_attempts : satu baris per percobaan parsing
 *  upload_rows     : detail tiap row (kind success/failed) — ditulis per batch
 *
 * Detail row di-buffer di memory lalu dikirim dengan satu INSERT multi-row per
 * batch. Buffering penting karena file 250 ribu row tidak boleh menghasilkan
 * 250 ribu round-trip INSERT.
 */
final class ResultStore
{
    /** Jumlah row per INSERT batch. */
    public const BATCH_SIZE = 500;

    /**
     * Pastikan baris `uploads` untuk ID ini ada.
     *
     * @return int primary key baris uploads
     */
    public function registerUpload(string $uploadId, string $name, string $extension, int $size, ?string $checksum = null): int
    {
        $now = now();

        try {
            DB::table('uploads')->insertOrIgnore([
                'upload_id' => $uploadId,
                'original_name' => $name,
                'extension' => $extension,
                'size_bytes' => $size,
                'checksum_sha256' => $checksum,
                'status' => 'STORED',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        $row = DB::table('uploads')->where('upload_id', $uploadId)->first(['id', 'original_name']);
        if ($row === null) {
            throw new RuntimeException('Metadata upload tidak dapat disimpan ke database.');
        }

        return (int) $row->id;
    }

    public function createAttempt(string $uploadId): string
    {
        $attempt = bin2hex(random_bytes(8));
        $now = now();

        DB::table('upload_attempts')->insert([
            'upload_id' => $uploadId,
            'attempt' => $attempt,
            'status' => 'RUNNING',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('uploads')->where('upload_id', $uploadId)->update([
            'latest_attempt' => $attempt,
            'updated_at' => $now,
        ]);

        return $attempt;
    }

    /**
     * Buffer penulisan detail row; dua buffer (success & failed) dibuka sekali
     * per attempt agar urutan row tetap sesuai file aslinya.
     *
     * @return array{success: RowBuffer, failed: RowBuffer}
     */
    public function openStreams(string $uploadId, string $attempt): array
    {
        $upload = DB::table('uploads')->where('upload_id', $uploadId)->first(['id']);
        if ($upload === null) {
            throw new RuntimeException('Metadata upload tidak ditemukan.');
        }

        $uploadPk = (int) $upload->id;

        return [
            'success' => new RowBuffer($uploadPk, $uploadId, $attempt, 'success'),
            'failed' => new RowBuffer($uploadPk, $uploadId, $attempt, 'failed'),
        ];
    }

    public function appendRow(mixed $buffer, array $row): void
    {
        if (! $buffer instanceof RowBuffer) {
            throw new RuntimeException('Buffer hasil tidak valid.');
        }

        $buffer->push($row);
    }

    /**
     * Kirim sisa buffer ke database dan kunci jumlah row yang tertulis.
     *
     * @param  iterable<mixed>  $streams
     */
    public function closeStreams(iterable $streams): void
    {
        foreach ($streams as $stream) {
            if ($stream instanceof RowBuffer) {
                $stream->flush();
            }
        }
    }

    public function writeSummary(string $uploadId, string $attempt, array $summary): void
    {
        $now = now();

        DB::transaction(function () use ($uploadId, $attempt, $summary, $now): void {
            DB::table('upload_attempts')
                ->where('upload_id', $uploadId)
                ->where('attempt', $attempt)
                ->update([
                    'status' => (string) ($summary['status'] ?? 'FAILED'),
                    'total' => (int) ($summary['total'] ?? 0),
                    'expected' => $summary['expected'] === null ? null : (int) $summary['expected'],
                    'success' => (int) ($summary['success'] ?? 0),
                    'failed' => (int) ($summary['failed'] ?? 0),
                    'complete' => (bool) ($summary['complete'] ?? false),
                    'reason' => (string) ($summary['reason'] ?? ''),
                    'updated_at' => $now,
                ]);

            DB::table('uploads')->where('upload_id', $uploadId)->update([
                'latest_attempt' => $attempt,
                'status' => (string) ($summary['status'] ?? 'FAILED'),
                'total_rows' => (int) ($summary['total'] ?? 0),
                'success_rows' => (int) ($summary['success'] ?? 0),
                'failed_rows' => (int) ($summary['failed'] ?? 0),
                'reason' => (string) ($summary['reason'] ?? ''),
                'updated_at' => $now,
            ]);
        });
    }

    public function readSummary(string $uploadId, string $attempt): ?array
    {
        $row = DB::table('upload_attempts')
            ->where('upload_id', $uploadId)
            ->where('attempt', $attempt)
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'status' => (string) $row->status,
            'total' => (int) $row->total,
            'expected' => $row->expected === null ? null : (int) $row->expected,
            'success' => (int) $row->success,
            'failed' => (int) $row->failed,
            'complete' => (bool) $row->complete,
            'reason' => (string) ($row->reason ?? ''),
            'attempt' => (string) $row->attempt,
        ];
    }

    /**
     * Ringkasan parsing yang sudah tuntas untuk sebuah upload.
     *
     * Dipakai agar retry dengan ID yang sama tidak mengulang parsing: hasil
     * attempt terakhir yang complete dianggap final.
     */
    public function completedSummary(string $uploadId): ?array
    {
        $row = DB::table('upload_attempts')
            ->where('upload_id', $uploadId)
            ->where('complete', true)
            ->orderByDesc('id')
            ->first();

        return $row === null ? null : $this->readSummary($uploadId, (string) $row->attempt);
    }

    /**
     * Detail row dengan pagination di sisi database.
     *
     * @return array{rows: list<array>, page: int, pages: int, count: int}
     */
    public function readRows(string $uploadId, string $attempt, string $kind, int $page, int $limit): array
    {
        $summary = $this->readSummary($uploadId, $attempt);
        if ($summary === null) {
            throw new RuntimeException('Hasil belum tersedia.');
        }

        $count = $summary[$kind === 'failed' ? 'failed' : 'success'];
        $pages = max(1, (int) ceil($count / max(1, $limit)));
        $page = max(1, min($pages, $page));

        $rows = DB::table('upload_rows')
            ->where('upload_id', $uploadId)
            ->where('attempt', $attempt)
            ->where('kind', $kind)
            ->orderBy('row_number')
            ->forPage($page, $limit)
            ->get(['row_number', 'sheet', 'kind', 'reason', 'headers', 'values']);

        return [
            'rows' => $rows->map(static fn ($row): array => [
                'row' => (int) $row->row_number,
                'sheet' => (string) $row->sheet,
                'status' => strtoupper((string) $row->kind),
                'reason' => (string) $row->reason,
                'headers' => json_decode((string) $row->headers, true) ?: [],
                'values' => json_decode((string) $row->values, true) ?: [],
            ])->all(),
            'page' => $page,
            'pages' => $pages,
            'count' => $count,
        ];
    }

    public function exists(string $uploadId, string $attempt): bool
    {
        return DB::table('upload_attempts')
            ->where('upload_id', $uploadId)
            ->where('attempt', $attempt)
            ->exists();
    }
}
