<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Penyimpanan metadata upload, ringkasan attempt, dan detail row di MySQL.
 *
 *  report_periods    : periode laporan bulanan (year, month) — unik per bulan
 *  uploads           : satu baris per file (metadata + periode + pengunggah)
 *  upload_attempts   : satu baris per percobaan parsing
 *  upload_columns    : katalog kolom per (upload, attempt, sheet)
 *  upload_rows       : detail tiap row (kind success/failed) — ditulis per batch
 *  upload_row_values : proyeksi nilai sel yang bisa di-query (SUM/GROUP BY)
 *  upload_events     : audit trail kejadian upload/parsing
 *
 * Detail row di-buffer di memory lalu dikirim dengan satu INSERT multi-row per
 * batch. Buffering penting karena file 250 ribu row tidak boleh menghasilkan
 * 250 ribu round-trip INSERT.
 */
final class ResultStore
{
    /** Jumlah row per INSERT batch. */
    public const BATCH_SIZE = 500;

    /** @var list<string> Tabel yang wajib ada agar aplikasi dianggap siap. */
    public const REQUIRED_TABLES = [
        'report_periods',
        'uploads',
        'upload_attempts',
        'upload_columns',
        'upload_rows',
        'upload_row_values',
        'upload_events',
    ];

    /** Nama bulan untuk label periode ("November 2026"). */
    private const MONTHS = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    /**
     * Pastikan baris `uploads` untuk ID ini ada.
     *
     * @param  array{period?:string|null, uploader?:string|null, storage_path?:string|null, marketplace?:string|null}  $meta
     * @return int primary key baris uploads
     */
    public function registerUpload(
        string $uploadId,
        string $name,
        string $extension,
        int $size,
        ?string $checksum = null,
        array $meta = [],
    ): int {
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

            $row = DB::table('uploads')->where('upload_id', $uploadId)->first(['id']);
            if ($row === null) {
                throw new RuntimeException('Metadata upload tidak dapat disimpan ke database.');
            }

            $update = [];
            $marketplace = self::normalizeMarketplace($meta['marketplace'] ?? null);
            if ($marketplace !== null) {
                $update['marketplace'] = $marketplace;
            }

            $periodId = $this->ensurePeriod($meta['period'] ?? null);
            if ($periodId !== null) {
                $update['period_id'] = $periodId;
                $duplicate = $this->otherUploadInPeriod($uploadId, $periodId, $name, $marketplace);
                if ($duplicate !== null && ! $this->hasEvent($uploadId, 'PERIOD_DUPLICATE')) {
                    $this->recordEvent(
                        $uploadId,
                        null,
                        'WARN',
                        'PERIOD_DUPLICATE',
                        'Periode yang sama sudah dipakai file lain: '.$duplicate['name'],
                        ['period_id' => $periodId, 'other_upload_id' => $duplicate['upload_id']],
                    );
                }
            }

            $uploader = trim((string) ($meta['uploader'] ?? ''));
            if ($uploader !== '') {
                $update['uploaded_by'] = mb_substr($uploader, 0, 100);
            }

            $storagePath = trim((string) ($meta['storage_path'] ?? ''));
            if ($storagePath !== '') {
                $update['storage_path'] = mb_substr($storagePath, 0, 255);
            }


            if ($update !== []) {
                $update['updated_at'] = $now;
                DB::table('uploads')->where('upload_id', $uploadId)->update($update);
            }
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        return (int) $row->id;
    }

    /**
     * Kunci marketplace yang dikenal (config upload_center.marketplaces);
     * null bila kosong/tidak dikenal.
     */
    public static function normalizeMarketplace(mixed $value): ?string
    {
        $key = strtolower(trim((string) $value));
        if ($key === '') {
            return null;
        }

        $known = array_change_key_case((array) uc_config('marketplaces', []), CASE_LOWER);

        return array_key_exists($key, $known) ? $key : null;
    }

    /**
     * Upload lain yang sudah memakai periode (dan marketplace) yang sama.
     *
     * Peringatan untuk periode yang sama hanya berlaku per marketplace:
     * Bertamed & Saimed boleh punya laporan untuk bulan yang sama.
     * File boleh diganti/diupload ulang, tetapi kejadiannya dicatat agar
     * laporan bulan yang sama tidak dobel tanpa disadari.
     *
     * @return array{upload_id:string,name:string}|null
     */
    private function otherUploadInPeriod(string $uploadId, int $periodId, string $name, ?string $marketplace = null): ?array
    {
        $query = DB::table('uploads')
            ->where('period_id', $periodId)
            ->where('upload_id', '!=', $uploadId)
            ->orderByDesc('id');

        // Marketplace berbeda bukan duplikat; marketplace kosong dianggap sama.
        if ($marketplace !== null) {
            $query->where(function ($inner) use ($marketplace): void {
                $inner->where('marketplace', $marketplace)->orWhereNull('marketplace');
            });
        }

        $other = $query->first(['upload_id', 'original_name']);

        if ($other === null) {
            return null;
        }

        // Retry file yang sama dengan ID berbeda & nama sama tidak dianggap dobel.
        if ((string) $other->original_name === $name) {
            return null;
        }

        return ['upload_id' => (string) $other->upload_id, 'name' => (string) $other->original_name];
    }

    /**
     * ID periode bulanan untuk nilai "YYYY-MM"; null bila kosong/tidak valid.
     *
     * Periode dibuat otomatis saat pertama kali dipakai.
     */
    public function ensurePeriod(?string $period): ?int
    {
        $period = trim((string) $period);
        if (preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $match) !== 1) {
            return null;
        }

        $year = (int) $match[1];
        $month = (int) $match[2];
        if ($year < 2000 || $year > 2100) {
            return null;
        }

        $now = now();

        try {
            DB::table('report_periods')->insertOrIgnore([
                'year' => $year,
                'month' => $month,
                'label' => self::periodLabel($year, $month),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $id = DB::table('report_periods')->where('year', $year)->where('month', $month)->value('id');
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        return $id === null ? null : (int) $id;
    }

    public static function periodLabel(int $year, int $month): string
    {
        return (self::MONTHS[$month] ?? (string) $month).' '.$year;
    }

    public function createAttempt(string $uploadId): string
    {
        $attempt = bin2hex(random_bytes(8));
        $now = now();

        try {
            DB::table('upload_attempts')->insert([
                'upload_id' => $uploadId,
                'attempt' => $attempt,
                'status' => 'RUNNING',
                'started_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('uploads')->where('upload_id', $uploadId)->update([
                'latest_attempt' => $attempt,
                'updated_at' => $now,
            ]);
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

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
        try {
            $upload = DB::table('uploads')->where('upload_id', $uploadId)->first(['id']);
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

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

        try {
            DB::transaction(function () use ($uploadId, $attempt, $summary, $now): void {
                $existing = DB::table('upload_attempts')
                    ->where('upload_id', $uploadId)
                    ->where('attempt', $attempt)
                    ->first(['started_at']);

                $startedAt = $existing !== null && $existing->started_at !== null
                    ? strtotime((string) $existing->started_at)
                    : false;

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
                        'finished_at' => $now,
                        'duration_ms' => $startedAt === false ? 0 : max(0, (int) round((microtime(true) - $startedAt) * 1000)),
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
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }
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
            ->get(['row_number', 'sheet', 'kind', 'reason_code', 'reason', 'headers', 'values']);

        return [
            'rows' => $rows->map(static fn ($row): array => [
                'row' => (int) $row->row_number,
                'sheet' => (string) $row->sheet,
                'status' => strtoupper((string) $row->kind),
                'reason' => (string) $row->reason,
                'reason_code' => (string) $row->reason_code,
                'headers' => json_decode((string) $row->headers, true) ?: [],
                'values' => json_decode((string) $row->values, true) ?: [],
            ])->all(),
            'page' => $page,
            'pages' => $pages,
            'count' => $count,
        ];
    }

    /**
     * Riwayat upload tersimpan (terbaru dulu) — sumber panel "Riwayat upload"
     * dan halaman "Rekap Data Per File".
     *
     * @return list<array{id:string,name:string,status:string,total:int,success:int,failed:int,uploader:?string,marketplace:?string,attempt:?string,period:?array{year:int,month:int,label:string},created_at:string}>
     */
    public function recentUploads(?string $period = null, int $limit = 20, ?string $marketplace = null): array
    {
        $limit = min(max($limit, 1), 100);
        $filter = $this->parsePeriod($period);
        $market = self::normalizeMarketplace($marketplace);

        try {
            $query = DB::table('uploads as u')
                ->leftJoin('report_periods as p', 'p.id', '=', 'u.period_id')
                ->select([
                    'u.upload_id',
                    'u.original_name',
                    'u.status',
                    'u.total_rows',
                    'u.success_rows',
                    'u.failed_rows',
                    'u.uploaded_by',
                    'u.marketplace',
                    'u.latest_attempt',
                    'u.created_at',
                    'p.year',
                    'p.month',
                    'p.label',
                    DB::raw('(select a.attempt from upload_attempts a where a.upload_id = u.upload_id and a.complete = 1 order by a.id desc limit 1) as result_attempt'),
                ])
                ->orderByDesc('u.created_at')
                ->orderByDesc('u.id')
                ->limit($limit);

            if ($filter !== null) {
                $query->where('p.year', $filter[0])->where('p.month', $filter[1]);
            }

            if ($market !== null) {
                $query->where('u.marketplace', $market);
            }

            $rows = $query->get();
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        return $rows->map(static fn ($row): array => self::mapUpload($row))->all();
    }

    /**
     * Semua upload pada satu periode bulanan (dipakai halaman Rekap per File
     * dan ekspor Excel) — tanpa batas limit riwayat.
     *
     * @return list<array{id:string,name:string,status:string,total:int,success:int,failed:int,uploader:?string,marketplace:?string,attempt:?string,period:?array{year:int,month:int,label:string},created_at:string}>
     */
    public function periodUploads(?string $marketplace, int $year, int $month): array
    {
        $market = self::normalizeMarketplace($marketplace);

        try {
            $query = DB::table('uploads as u')
                ->join('report_periods as p', 'p.id', '=', 'u.period_id')
                ->select([
                    'u.upload_id',
                    'u.original_name',
                    'u.status',
                    'u.total_rows',
                    'u.success_rows',
                    'u.failed_rows',
                    'u.uploaded_by',
                    'u.marketplace',
                    'u.latest_attempt',
                    'u.created_at',
                    'p.year',
                    'p.month',
                    'p.label',
                    DB::raw('(select a.attempt from upload_attempts a where a.upload_id = u.upload_id and a.complete = 1 order by a.id desc limit 1) as result_attempt'),
                ])
                ->where('p.year', $year)
                ->where('p.month', $month)
                ->orderByDesc('u.created_at')
                ->orderByDesc('u.id');

            if ($market !== null) {
                $query->where('u.marketplace', $market);
            }

            $rows = $query->get();
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        return $rows->map(static fn ($row): array => self::mapUpload($row))->all();
    }

    /**
     * Ringkasan rekap per periode untuk halaman "Rekap per File":
     * total file/baris per bulan pada satu tahun, tahun-tahun yang punya data,
     * dan upload tanpa periode (tidak muncul di rekap bulanan).
     *
     * @return array{year:int,periods:list<array{year:int,month:int,label:string,files:int,total:int,success:int,failed:int}>,years:list<int>,unassigned:array{files:int,total:int,success:int,failed:int}}
     */
    public function periodSummary(?string $marketplace, int $year): array
    {
        $market = self::normalizeMarketplace($marketplace);

        try {
            $periodsQuery = DB::table('uploads as u')
                ->join('report_periods as p', 'p.id', '=', 'u.period_id')
                ->where('p.year', $year)
                ->groupBy('p.year', 'p.month', 'p.label')
                ->orderBy('p.month')
                ->selectRaw('p.year as year, p.month as month, p.label as label, COUNT(u.id) as files, COALESCE(SUM(u.total_rows), 0) as total, COALESCE(SUM(u.success_rows), 0) as success, COALESCE(SUM(u.failed_rows), 0) as failed');

            $yearsQuery = DB::table('uploads as u')
                ->join('report_periods as p', 'p.id', '=', 'u.period_id')
                ->distinct()
                ->orderBy('p.year');

            $unassignedQuery = DB::table('uploads')
                ->whereNull('period_id')
                ->selectRaw('COUNT(*) as files, COALESCE(SUM(total_rows), 0) as total, COALESCE(SUM(success_rows), 0) as success, COALESCE(SUM(failed_rows), 0) as failed');

            if ($market !== null) {
                $periodsQuery->where('u.marketplace', $market);
                $yearsQuery->where('u.marketplace', $market);
                $unassignedQuery->where('marketplace', $market);
            }

            $rows = $periodsQuery->get();
            $years = $yearsQuery->pluck('p.year')->map(static fn ($y): int => (int) $y)->all();
            $unassigned = $unassignedQuery->first();
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        return [
            'year' => $year,
            'periods' => $rows->map(static fn ($row): array => [
                'year' => (int) $row->year,
                'month' => (int) $row->month,
                'label' => (string) $row->label,
                'files' => (int) $row->files,
                'total' => (int) $row->total,
                'success' => (int) $row->success,
                'failed' => (int) $row->failed,
            ])->all(),
            'years' => $years,
            'unassigned' => [
                'files' => (int) ($unassigned->files ?? 0),
                'total' => (int) ($unassigned->total ?? 0),
                'success' => (int) ($unassigned->success ?? 0),
                'failed' => (int) ($unassigned->failed ?? 0),
            ],
        ];
    }

    /**
     * Bentuk array satu baris upload (dipakai riwayat & rekap per file).
     *
     * @return array{id:string,name:string,status:string,total:int,success:int,failed:int,uploader:?string,marketplace:?string,attempt:?string,period:?array{year:int,month:int,label:string},created_at:string}
     */
    private static function mapUpload(object $row): array
    {
        return [
            'id' => (string) $row->upload_id,
            'name' => (string) $row->original_name,
            'status' => (string) $row->status,
            'total' => (int) $row->total_rows,
            'success' => (int) $row->success_rows,
            'failed' => (int) $row->failed_rows,
            'uploader' => $row->uploaded_by === null ? null : (string) $row->uploaded_by,
            'marketplace' => $row->marketplace === null ? null : (string) $row->marketplace,
            'attempt' => $row->result_attempt !== null
                ? (string) $row->result_attempt
                : ($row->latest_attempt === null ? null : (string) $row->latest_attempt),
            'period' => $row->year === null ? null : [
                'year' => (int) $row->year,
                'month' => (int) $row->month,
                'label' => (string) $row->label,
            ],
            'created_at' => $row->created_at === null ? '' : (string) $row->created_at,
        ];
    }

    /**
     * Catat satu kejadian ke audit trail `upload_events` (best-effort).
     *
     * Gagal mencatat event tidak boleh menggagalkan upload/parsing; log TXT
     * tetap menjadi catatan utama.
     *
     * @param  array<string,mixed>  $context
     */
    private function hasEvent(string $uploadId, string $event): bool
    {
        try {
            return DB::table('upload_events')
                ->where('upload_id', $uploadId)
                ->where('event', $event)
                ->exists();
        } catch (QueryException) {
            return true;
        }
    }

    public function recordEvent(string $uploadId, ?string $attempt, string $level, string $event, string $message, array $context = []): void
    {
        try {
            DB::table('upload_events')->insert([
                'upload_id' => $uploadId,
                'attempt' => $attempt,
                'level' => mb_substr(strtoupper($level), 0, 8),
                'event' => mb_substr($event, 0, 64),
                'message' => mb_substr($message, 0, 1024),
                'context' => $context === [] ? null : json_encode($context, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE),
                'created_at' => now(),
            ]);
        } catch (QueryException) {
            // Sengaja diabaikan; lihat docblock.
        }
    }

    /**
     * Kejadian terakhir dari audit trail `upload_events` (terbaru dulu).
     *
     * @return list<array{id:int,upload_id:?string,attempt:?string,level:string,event:string,message:string,created_at:string}>
     */
    public function recentEvents(int $limit = 50): array
    {
        $limit = min(max($limit, 1), 200);

        try {
            $rows = DB::table('upload_events')
                ->orderByDesc('id')
                ->limit($limit)
                ->get(['id', 'upload_id', 'attempt', 'level', 'event', 'message', 'created_at']);
        } catch (QueryException $exception) {
            throw $this->unavailable($exception);
        }

        return $rows->map(static fn ($row): array => [
            'id' => (int) $row->id,
            'upload_id' => $row->upload_id === null ? null : (string) $row->upload_id,
            'attempt' => $row->attempt === null ? null : (string) $row->attempt,
            'level' => (string) $row->level,
            'event' => (string) $row->event,
            'message' => (string) $row->message,
            'created_at' => $row->created_at === null ? '' : (string) $row->created_at,
        ])->all();
    }

    public function exists(string $uploadId, string $attempt): bool
    {
        return DB::table('upload_attempts')
            ->where('upload_id', $uploadId)
            ->where('attempt', $attempt)
            ->exists();
    }

    /**
     * Hapus metadata upload beserta attempt, row, kolom, nilai, dan event-nya.
     *
     * Dipakai saat upload dibatalkan (log gagal ditulis) — best-effort: error
     * database di sini tidak boleh menutupi error asli yang sedang dilaporkan.
     */
    public function forgetUpload(string $uploadId): void
    {
        try {
            DB::table('uploads')->where('upload_id', $uploadId)->delete();
        } catch (QueryException) {
            // Diabaikan dengan sengaja; lihat docblock.
        }
    }

    /**
     * @return array{0:int,1:int}|null [tahun, bulan]
     */
    private function parsePeriod(?string $period): ?array
    {
        if ($period === null || preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', trim($period), $match) !== 1) {
            return null;
        }

        return [(int) $match[1], (int) $match[2]];
    }

    private function unavailable(QueryException $exception): RuntimeException
    {
        return new RuntimeException(
            'Database belum siap: '.mb_substr($exception->getMessage(), 0, 200),
            0,
            $exception,
        );
    }
}
