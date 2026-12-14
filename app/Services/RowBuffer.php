<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Buffer detail row per attempt.
 *
 * Row dikumpulkan sampai BATCH_SIZE lalu ditulis dengan satu INSERT multi-row.
 * Ini menjaga parsing file 250 ribu row tetap cepat tanpa memuat seluruh
 * detail ke memory.
 */
final class RowBuffer
{
    /** @var list<array<string,mixed>> */
    private array $rows = [];

    public function __construct(
        private readonly int $uploadPk,
        private readonly string $uploadId,
        private readonly string $attempt,
        private readonly string $kind,
    ) {}

    public function push(array $row): void
    {
        $this->rows[] = [
            'upload_pk' => $this->uploadPk,
            'upload_id' => $this->uploadId,
            'attempt' => $this->attempt,
            'kind' => $this->kind,
            'row_number' => (int) ($row['row'] ?? 0),
            'sheet' => mb_substr((string) ($row['sheet'] ?? ''), 0, 255),
            'reason' => mb_substr((string) ($row['reason'] ?? ''), 0, 512),
            'headers' => $this->encode($row['headers'] ?? []),
            'values' => $this->encode($row['values'] ?? []),
        ];

        if (count($this->rows) >= ResultStore::BATCH_SIZE) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->rows === []) {
            return;
        }

        $rows = $this->rows;
        $this->rows = [];

        try {
            DB::table('upload_rows')->insert($rows);
        } catch (QueryException $exception) {
            throw new RuntimeException('Gagal menyimpan detail row ke database: '.$exception->getMessage(), 0, $exception);
        }
    }

    public function count(): int
    {
        return count($this->rows);
    }

    private function encode(mixed $value): string
    {
        return (string) json_encode(
            $value,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    }
}
