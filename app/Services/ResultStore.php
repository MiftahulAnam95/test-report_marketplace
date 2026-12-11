<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Penyimpanan detail hasil parsing.
 *
 * Struktur: storage/app/results/<upload-id>/<attempt-id>/{success,failed}.jsonl
 *           storage/app/results/<upload-id>/<attempt-id>/summary.json
 *
 * JSONL dipakai agar detail ribuan row tidak harus dimuat sekaligus ke memory.
 */
final class ResultStore
{
    public function root(): string
    {
        $root = upload_center_path('results');
        $this->ensureDirectory($root);

        return $root;
    }

    public function attemptDirectory(string $uploadId, string $attempt): string
    {
        return $this->root().'/'.$uploadId.'/'.$attempt;
    }

    public function createAttempt(string $uploadId): string
    {
        $attempt = bin2hex(random_bytes(8));
        if (! mkdir($this->attemptDirectory($uploadId, $attempt), 0750, true)) {
            throw new RuntimeException('Gagal membuat folder hasil.');
        }

        return $attempt;
    }

    /**
     * @return array{success: resource, failed: resource}
     */
    public function openStreams(string $uploadId, string $attempt): array
    {
        $directory = $this->attemptDirectory($uploadId, $attempt);
        $streams = [];

        try {
            foreach (['success', 'failed'] as $kind) {
                $handle = fopen($directory.'/'.$kind.'.jsonl', 'xb');
                if ($handle === false) {
                    throw new RuntimeException('Gagal membuka hasil parsing.');
                }
                $streams[$kind] = $handle;
            }
        } catch (\Throwable $exception) {
            foreach ($streams as $handle) {
                if (is_resource($handle)) {
                    fclose($handle);
                }
            }
            throw $exception;
        }

        return $streams;
    }

    public function appendRow(mixed $stream, array $row): void
    {
        $line = $this->encode($row);
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new RuntimeException('Gagal menyimpan detail row.');
        }
    }

    public function writeSummary(string $uploadId, string $attempt, array $summary): void
    {
        $directory = $this->attemptDirectory($uploadId, $attempt);
        $line = $this->encode($summary);

        if (file_put_contents($directory.'/summary.json', $line, LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('Gagal menyimpan ringkasan hasil.');
        }
    }

    public function readSummary(string $uploadId, string $attempt): ?array
    {
        $path = $this->attemptDirectory($uploadId, $attempt).'/summary.json';
        if (! is_file($path)) {
            return null;
        }

        $summary = json_decode((string) file_get_contents($path), true);

        return is_array($summary) ? $summary : null;
    }

    /**
     * Membaca sebagian detail row (pagination) dari file JSONL.
     *
     * @return array{rows: list<array>, page: int, pages: int, count: int}
     */
    public function readRows(string $uploadId, string $attempt, string $kind, int $page, int $limit): array
    {
        $summary = $this->readSummary($uploadId, $attempt);
        if ($summary === null) {
            throw new RuntimeException('Hasil belum tersedia.');
        }

        $count = (int) ($summary[$kind] ?? 0);
        $pages = max(1, (int) ceil($count / $limit));
        $page = max(1, min($pages, $page));
        $offset = ($page - 1) * $limit;

        $path = $this->attemptDirectory($uploadId, $attempt).'/'.$kind.'.jsonl';
        $handle = is_file($path) ? fopen($path, 'rb') : false;
        if ($handle === false) {
            throw new RuntimeException('Detail hasil tidak dapat dibaca.');
        }

        $rows = [];
        $index = 0;
        try {
            while (($line = fgets($handle)) !== false) {
                if ($index++ < $offset) {
                    continue;
                }
                $row = json_decode($line, true);
                if (! is_array($row)) {
                    throw new RuntimeException('Detail hasil rusak.');
                }
                $rows[] = $row;
                if (count($rows) >= $limit) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'count' => $count];
    }

    public function exists(string $uploadId, string $attempt): bool
    {
        return is_file($this->attemptDirectory($uploadId, $attempt).'/summary.json');
    }

    /**
     * Cache hasil parsing disimpan di samping file upload agar retry dengan ID
     * yang sama tidak mengulang parsing yang sudah selesai.
     */
    public function cachedSummary(string $destination): ?array
    {
        $path = $destination.'.parse.json';
        if (! is_file($path)) {
            return null;
        }

        $cached = json_decode((string) file_get_contents($path), true);

        return is_array($cached) && isset($cached['attempt'], $cached['total']) ? $cached : null;
    }

    public function cacheSummary(string $destination, array $summary): void
    {
        $path = $destination.'.parse.json';
        $temporary = $path.'.tmp';
        $line = $this->encode($summary);

        if (file_put_contents($temporary, $line, LOCK_EX) !== strlen($line) || ! rename($temporary, $path)) {
            throw new RuntimeException('Gagal menyimpan cache.');
        }
    }

    private function encode(array $payload): string
    {
        return json_encode(
            $payload,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        )."\n";
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Storage hasil tidak tersedia.');
        }
    }
}
