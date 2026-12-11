<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Log operasional Upload Center dalam format TXT baris-per-baris.
 *
 * Log ditulis dengan LOCK_EX agar aman ketika beberapa upload berjalan
 * bersamaan. Log bukan audit trail immutable; isi data sel tidak dicatat.
 */
final class UploadLog
{
    public function path(): string
    {
        return upload_center_path('log');
    }

    /**
     * Menambahkan satu baris log.
     *
     * @return bool true bila baris tertulis utuh.
     */
    public function append(string $level, string $event, string $id, string $name, int $size, string $message): bool
    {
        $line = sprintf(
            "[%s] [%s] %s | ID=%s | FILE=%s | SIZE=%d bytes | %s\n",
            now()->format('Y-m-d H:i:s P'),
            $level,
            $event,
            $this->clean($id),
            $this->encode($name),
            $size,
            $this->encode($message),
        );

        $this->ensureDirectory(dirname($this->path()));

        return @file_put_contents($this->path(), $line, FILE_APPEND | LOCK_EX) === strlen($line);
    }

    /** Menulis event terstruktur (dipakai parser untuk log per row). */
    public function row(string $level, string $event, string $id, string $name, int $size, string $detail): bool
    {
        return $this->append($level, $event, $id, $name, $size, $detail);
    }

    /**
     * Membaca n baris terakhir dari file log tanpa memuat seluruh file.
     */
    public function tail(int $limit): string
    {
        $path = $this->path();
        if (! is_file($path)) {
            return '';
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Log tidak dapat dibaca.');
        }

        try {
            // Lock bersifat best-effort: beberapa filesystem mengembalikan false
            // tetapi pembacaan tetap konsisten (penulisan memakai LOCK_EX).
            @flock($handle, LOCK_SH);

            fseek($handle, 0, SEEK_END);
            $position = (int) ftell($handle);
            $buffer = '';
            while ($position > 0 && substr_count($buffer, "\n") <= $limit) {
                $chunk = min(8192, $position);
                $position -= $chunk;
                fseek($handle, $position);
                $buffer = (string) fread($handle, $chunk).$buffer;
            }

            $lines = explode("\n", rtrim($buffer, "\n"));

            return implode("\n", array_slice($lines, -$limit));
        } finally {
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function exists(): bool
    {
        return is_file($this->path());
    }

    /** Membuka stream log untuk diunduh; null bila belum ada. */
    public function openForDownload(): mixed
    {
        if (! $this->exists()) {
            return null;
        }

        $handle = @fopen($this->path(), 'rb');
        if ($handle === false) {
            throw new RuntimeException('Log tidak dapat dibaca.');
        }

        @flock($handle, LOCK_SH);

        return $handle;
    }

    private function clean(string $value): string
    {
        return substr((string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $value), 0, 240);
    }

    /**
     * Nama file dan pesan di-encode JSON agar kutipan/baris baru tidak
     * merusak format satu baris per event.
     */
    private function encode(string $value): string
    {
        return (string) json_encode(
            $this->clean($value),
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Storage log tidak tersedia.');
        }
    }
}
