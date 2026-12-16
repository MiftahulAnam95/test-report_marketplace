<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\UploadedFile;
use RuntimeException;
use Throwable;

/**
 * Logika penyimpanan file upload + parsing.
 *
 * File disimpan dengan ID acak 32 karakter hex dan ekstensi asli. ID yang
 * sama dipakai untuk retry, sehingga upload yang terputus tidak menghasilkan
 * salinan ganda: file yang sudah ada dibandingkan ukuran dan hash SHA-256.
 */
final class UploadService
{
    public function __construct(
        private readonly UploadLog $log,
        private readonly ParseService $parser,
        private readonly ResultStore $results,
    ) {}

    public static function validId(string $id): bool
    {
        return preg_match('/^[a-f0-9]{32}$/D', $id) === 1;
    }

    public function uploadsDirectory(): string
    {
        $directory = upload_center_path('uploads');
        if (! is_dir($directory) && ! @mkdir($directory, 0750, true) && ! is_dir($directory)) {
            throw new RuntimeException('Storage upload tidak tersedia.');
        }

        return $directory;
    }

    /**
     * Memvalidasi ekstensi dan ukuran file.
     *
     * @return array{0:string,1:string} [ekstensi, nama asli]
     */
    public function validate(UploadedFile $file): array
    {
        $name = basename(str_replace('\\', '/', (string) $file->getClientOriginalName()));
        $size = (int) $file->getSize();
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if ($size > (int) uc_config('max_file_bytes', 100 * 1024 * 1024)) {
            throw new RuntimeException('Ukuran melebihi 100 MB.');
        }

        if (! in_array($extension, (array) uc_config('extensions', []), true)) {
            throw new RuntimeException('Ekstensi tidak didukung.');
        }

        return [$extension, $name];
    }

    /**
     * Menyimpan file dan menjalankan parsing.
     *
     * Callback $onEvent menerima event NDJSON: "stored", "progress", "done".
     *
     * @param  callable(array):void  $onEvent
     * @param  array{period?:string|null,uploader?:string|null,marketplace?:string|null}  $meta
     */
    public function store(UploadedFile $file, string $id, callable $onEvent, array $meta = []): array
    {
        $uploads = $this->uploadsDirectory();
        [$extension, $name] = $this->validate($file);
        $size = (int) $file->getSize();

        // Stable ID per item antrean; retry dengan ID sama diserialkan.
        $lockPath = $uploads.'/.'.$id.'.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Gagal mengunci penyimpanan.');
        }
        // Lock bersifat best-effort: sebagian filesystem tidak mendukung flock.
        @flock($lock, LOCK_EX);

        try {
            $destination = $uploads.'/'.$id.'.'.$extension;

            if (is_file($destination)) {
                if (filesize($destination) !== $size
                    || hash_file('sha256', $destination) !== hash_file('sha256', $file->getRealPath())) {
                    throw new RuntimeException('Upload ID sudah digunakan oleh file berbeda.');
                }

                $meta['storage_path'] = 'storage/app/uploads/'.basename($destination);
                $this->results->registerUpload($id, $name, $extension, $size, hash_file('sha256', $destination), $meta);

                if (! $this->log->append('INFO', 'UPLOAD_CONFIRMED', $id, $name, $size, 'File sudah tersimpan: '.basename($destination))) {
                    throw new RuntimeException('Gagal menulis log konfirmasi.');
                }

                return $this->finish($destination, $extension, $id, $name, $size, $onEvent, $meta);
            }

            if (! $this->log->append('INFO', 'UPLOAD_RECEIVED', $id, $name, $size, 'File diterima oleh server.')) {
                throw new RuntimeException('Gagal menulis log penerimaan.');
            }

            $this->move($file, $uploads, $id.'.'.$extension);
            @chmod($destination, 0640);

            $meta['storage_path'] = 'storage/app/uploads/'.basename($destination);
            $this->results->registerUpload($id, $name, $extension, $size, hash_file('sha256', $destination), $meta);

            if (! $this->log->append('INFO', 'UPLOAD_SUCCESS', $id, $name, $size, 'Tersimpan sebagai '.basename($destination))) {
                $removed = @unlink($destination);
                if ($removed) {
                    $this->results->forgetUpload($id);
                }

                throw new RuntimeException($removed
                    ? 'Gagal menulis log; penyimpanan dibatalkan.'
                    : 'Gagal menulis log; status penyimpanan belum pasti. Ulangi untuk konfirmasi.');
            }

            return $this->finish($destination, $extension, $id, $name, $size, $onEvent, $meta);
        } finally {
            @flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Memindahkan file upload ke storage aplikasi.
     *
     * move_uploaded_file() tidak tersedia pada semua SAPI (misalnya saat uji
     * atau worker non-HTTP). Bila file bukan upload HTTP, file disalin dengan
     * aman ke tujuan; nama tujuan sudah divalidasi (ID hex + ekstensi).
     */
    private function move(UploadedFile $file, string $directory, string $name): void
    {
        $target = $directory.'/'.$name;

        if ($file->isValid() && is_uploaded_file((string) $file->getPathname())) {
            $file->move($directory, $name);

            return;
        }

        if (! @copy((string) $file->getPathname(), $target)) {
            throw new RuntimeException('Gagal menyimpan file.');
        }
        @unlink((string) $file->getPathname());
    }

    /**
     * @param  callable(array):void  $onEvent
     */
    private function finish(string $destination, string $extension, string $id, string $name, int $size, callable $onEvent, array $meta = []): array
    {
        $onEvent(['type' => 'stored', 'id' => $id, 'message' => 'File tersimpan di server.']);

        try {
            $summary = $this->parser->parse(
                $destination,
                $extension,
                $id,
                $name,
                $size,
                $onEvent,
                $meta,
            );

            $onEvent([
                'type' => 'done',
                'ok' => true,
                'id' => $id,
                'parse' => $summary,
                'message' => 'File tersimpan di server.',
            ]);

            return $summary;
        } catch (Throwable $exception) {
            report($exception);
            $onEvent([
                'type' => 'done',
                'ok' => false,
                'id' => $id,
                'message' => 'File tersimpan, tetapi parsing/log gagal. Ulangi untuk konfirmasi.',
            ]);

            // Detail penyebab tidak dikirim ke browser; sudah dilaporkan ke log Laravel.
            throw new RuntimeException('File tersimpan, tetapi parsing/log gagal. Ulangi untuk konfirmasi.');
        }
    }
}
