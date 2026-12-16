<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/**
 * Orkestrasi parsing satu file: membuat attempt, menulis detail row ke
 * database, lalu merangkum status attempt tersebut.
 *
 * Status hasil:
 *  - SUCCESS  : semua row lolos validasi;
 *  - PARTIAL  : sebagian row gagal;
 *  - FAILED   : semua row gagal atau parsing tidak tuntas;
 *  - EMPTY    : header valid tetapi tidak ada data;
 *  - SKIPPED  : format hanya disimpan (bukan XLSX/CSV).
 */
final class ParseService
{
    public function __construct(
        private readonly UploadLog $log,
        private readonly RowParser $parser,
        private readonly ResultStore $results,
    ) {}

    /**
     * @param  callable(array):void|null  $onProgress  dipanggil setiap ada progres
     * @param  array{period?:string|null,uploader?:string|null,storage_path?:string|null,marketplace?:string|null}  $meta
     * @return array{status:string,total:int,expected:int|null,success:int,failed:int,complete:bool,reason:string,attempt:string|null}
     */
    public function parse(
        string $destination,
        string $extension,
        string $id,
        string $name,
        int $size,
        ?callable $onProgress = null,
        array $meta = [],
    ): array {
        // Retry dengan ID yang sama tidak mengulang parsing yang sudah tuntas.
        $cached = $this->results->completedSummary($id);
        if ($cached !== null) {
            // Metadata (periode/pengunggah) tetap diperbarui untuk retry.
            $this->results->registerUpload($id, $name, $extension, $size, null, $meta);

            return $cached;
        }

        $this->results->registerUpload($id, $name, $extension, $size, null, $meta);

        if (! in_array($extension, (array) uc_config('parse_extensions', ['xlsx', 'csv']), true)) {
            if (! $this->log->append('INFO', 'PARSE_SKIPPED', $id, $name, $size, 'Format hanya disimpan.')) {
                throw new RuntimeException('Gagal menulis log.');
            }

            $this->results->recordEvent($id, null, 'INFO', 'PARSE_SKIPPED', 'Format hanya disimpan.', ['extension' => $extension]);

            return [
                'status' => 'SKIPPED',
                'total' => 0,
                'expected' => 0,
                'success' => 0,
                'failed' => 0,
                'complete' => true,
                'reason' => 'Parser hanya untuk XLSX dan CSV.',
                'attempt' => null,
            ];
        }

        $attempt = $this->results->createAttempt($id);
        $streams = [];
        $success = 0;
        $failed = 0;
        $expected = null;
        $done = false;
        $reason = '';

        $progress = function (string $stage = 'parsing') use (&$success, &$failed, &$expected, $attempt, $onProgress): void {
            if ($onProgress !== null) {
                $onProgress([
                    'type' => 'progress',
                    'stage' => $stage,
                    'expected' => $expected,
                    'total' => $success + $failed,
                    'success' => $success,
                    'failed' => $failed,
                    'attempt' => $attempt,
                ]);
            }
        };

        $write = function (string $level, string $event, string $message) use ($id, $name, $size, $attempt): void {
            if (! $this->log->row($level, $event, $id, $name, $size, 'ATTEMPT='.$attempt.' | '.$message)) {
                throw new RuntimeException('Gagal menulis log parsing.');
            }
        };

        try {
            $streams = $this->results->openStreams($id, $attempt);

            $write('INFO', 'PARSE_STARTED', 'Format='.$extension);
            $this->results->recordEvent($id, $attempt, 'INFO', 'PARSE_STARTED', 'Format='.$extension, ['name' => $name, 'size' => $size]);
            $progress('reading');

            $emit = function (string $event, string $sheet, int $row, string $rowReason, array $header, array $values) use (&$success, &$failed, $progress, $streams, $write): void {
                $write(
                    $event === 'ROW_FAILED' ? 'ERROR' : 'INFO',
                    $event,
                    'SHEET='.$this->encodeForLog($sheet).' | ROW='.$row.' | '.$rowReason,
                );

                if ($event === 'HEADER_OK') {
                    return;
                }

                $kind = $event === 'ROW_FAILED' ? 'failed' : 'success';
                $this->results->appendRow($streams[$kind], [
                    'row' => $row,
                    'sheet' => $sheet,
                    'status' => strtoupper($kind),
                    'reason' => $rowReason,
                    'headers' => $header,
                    'values' => $values,
                ]);

                if ($kind === 'success') {
                    $success++;
                } else {
                    $failed++;
                }

                if (($success + $failed) % 50 === 0) {
                    $progress();
                }
            };

            try {
                if ($extension === 'csv') {
                    $count = 0;
                    foreach ($this->parser->csvRows($destination) as $unused) {
                        if (++$count > uc_config('row_limit')) {
                            throw new RuntimeException('Batas row terlampaui.');
                        }
                    }
                    unset($unused);
                    $expected = max(0, $count - 1);
                    $progress();
                    $this->parser->parseRows('CSV', $this->parser->csvRows($destination), false, $emit);
                } else {
                    $this->parser->parseExcel(
                        $destination,
                        $emit,
                        function (int $total) use (&$expected, $progress): void {
                            $expected = $total;
                            $progress();
                        },
                    );
                }
                $done = true;
            } catch (Throwable $exception) {
                $reason = substr($exception->getMessage(), 0, 180);
            }

            $status = match (true) {
                ! $done => 'FAILED',
                $failed > 0 && $success > 0 => 'PARTIAL',
                $failed > 0 => 'FAILED',
                $success > 0 => 'SUCCESS',
                default => 'EMPTY',
            };

            if (! $done) {
                $write('ERROR', 'PARSE_FATAL', $reason);
            }
            if ($done && $failed > 0 && $success === 0) {
                $reason = 'Semua row gagal validasi.';
            }
            if ($status === 'EMPTY') {
                $reason = 'Header valid, tidak ada row data.';
            }

            $summary = [
                'status' => $status,
                'total' => $success + $failed,
                'expected' => $expected,
                'success' => $success,
                'failed' => $failed,
                'complete' => $done,
                'reason' => $reason,
                'attempt' => $attempt,
            ];

            $write(
                match ($status) {
                    'SUCCESS' => 'INFO',
                    'FAILED' => 'ERROR',
                    default => 'WARN',
                },
                'PARSE_SUMMARY',
                sprintf(
                    'STATUS=%s | TOTAL=%d | SUCCESS=%d | FAILED=%d | COMPLETE=%s',
                    $status,
                    $success + $failed,
                    $success,
                    $failed,
                    $done ? 'YES' : 'NO',
                ),
            );

            $this->results->writeSummary($id, $attempt, $summary);
            $this->results->recordEvent(
                $id,
                $attempt,
                $status === 'SUCCESS' ? 'INFO' : ($status === 'FAILED' ? 'ERROR' : 'WARN'),
                'PARSE_SUMMARY',
                sprintf('STATUS=%s | TOTAL=%d | SUCCESS=%d | FAILED=%d', $status, $success + $failed, $success, $failed),
                ['status' => $status, 'total' => $success + $failed, 'success' => $success, 'failed' => $failed, 'expected' => $expected],
            );

            if ($done) {
                $progress('done');
            }

            return $summary;
        } finally {
            // Sisa buffer dikirim sekali di akhir, apa pun hasilnya, agar row
            // yang sudah terbaca tetap tercatat meskipun parsing terhenti.
            $this->results->closeStreams($streams);
        }
    }

    private function encodeForLog(string $value): string
    {
        return (string) json_encode(
            substr((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $value), 0, 240),
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }
}
