<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\UploadService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Endpoint upload dengan streaming NDJSON.
 *
 * Browser menerima satu event JSON per baris: "stored" setelah file tersimpan,
 * "progress" saat membaca/memvalidasi row, dan "done" ketika parsing selesai.
 * Streaming memungkinkan progress bar real-time tanpa background queue.
 */
final class UploadController extends Controller
{
    public function __invoke(Request $request, UploadService $uploads): StreamedResponse
    {
        $id = $request->input('id');
        if (! is_string($id) || ! UploadService::validId($id)) {
            return $this->streamError(400, 'Upload ID tidak valid.');
        }

        if (! $request->hasFile('file')) {
            return $this->streamError(400, 'File tidak diterima. Periksa batas upload server.');
        }

        $uploader = $uploads;
        $meta = [
            'period' => $request->input('period'),
            'uploader' => $request->input('uploader'),
            'marketplace' => $request->input('marketplace'),
        ];

        return response()->stream(function () use ($request, $uploader, $id, $meta): void {
            @set_time_limit(0);
            ignore_user_abort(true);

            $emit = static function (array $event): void {
                echo json_encode(
                    $event,
                    JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
                )."\n";
                flush();
            };

            try {
                $uploader->store($request->file('file'), $id, $emit, $meta);
            } catch (Throwable $exception) {
                $emit([
                    'type' => 'done',
                    'ok' => false,
                    'id' => $id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function streamError(int $status, string $message): StreamedResponse
    {
        return response()->stream(function () use ($message): void {
            echo json_encode(
                ['type' => 'done', 'ok' => false, 'message' => $message],
                JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE,
            )."\n";
            flush();
        }, $status, [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
