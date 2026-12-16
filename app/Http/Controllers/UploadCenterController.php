<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\DatabaseStatus;
use App\Services\ExcelStatus;
use App\Services\ReportQuery;
use App\Services\ResultStore;
use App\Services\UploadLog;
use App\Services\UploadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Dashboard Upload Center dan endpoint JSON-nya.
 *
 * Endpoint mengikuti struktur lama agar app.js tetap kompatibel:
 *   GET  /?action=health     status PhpSpreadsheet + database
 *   GET  /?action=logs      200 baris log terakhir
 *   GET  /?action=download  unduh log lengkap
 *   GET  /?action=results    detail hasil parsing (pagination)
 *   GET  /?action=uploads    riwayat upload tersimpan (opsional ?period=YYYY-MM&marketplace=)
 *   GET  /?action=summary    rekap SUM satu kolom per periode (?column=&year=&marketplace=)
 *   GET  /?action=customer   rekap per CS (?category=&value=&year=&marketplace=)
 *   GET  /?action=columns    daftar kolom tersedia (?marketplace=&year=)
 *   GET  /?action=events     kejadian terakhir dari audit trail upload_events
 *   POST /?action=reject    catat file yang ditolak browser
 *   POST /api/upload        simpan file + parsing (NDJSON streaming)
 *
 * Halaman (sidebar):
 *   GET /                     Dashboard
 *   GET /rekap-file/{m}       Rekap Data Per File (m = bertamed|saimed)
 *   GET /rekap-customer/{m}   Rekap Data CS per Customer (m = bertamed|saimed)
 *   GET /log-aktivitas        Log Aktivitas
 */
final class UploadCenterController extends Controller
{
    public function __construct(
        private readonly UploadLog $log,
        private readonly ResultStore $results,
        private readonly ExcelStatus $excel,
        private readonly DatabaseStatus $database,
        private readonly UploadService $uploads,
    ) {}

    public function index(): Response
    {
        return response()
            ->view('upload-center', [
                'extensions' => (array) uc_config('extensions', []),
                'maxBytes' => (int) uc_config('max_file_bytes'),
                'maxRequestKb' => (int) uc_config('max_request_kilobytes'),
                'marketplaces' => (array) uc_config('marketplaces', []),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Halaman Rekap Data Per File untuk satu marketplace. */
    public function recapFile(string $marketplace): Response
    {
        $meta = $this->marketplaceMeta($marketplace);
        abort_if($meta === null, 404);

        return response()
            ->view('pages.recap-file', [
                'marketplaceKey' => $marketplace,
                'marketplace' => $meta,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Halaman Rekap Data CS (per customer) untuk satu marketplace. */
    public function recapCustomer(string $marketplace): Response
    {
        $meta = $this->marketplaceMeta($marketplace);
        abort_if($meta === null, 404);

        return response()
            ->view('pages.recap-customer', [
                'marketplaceKey' => $marketplace,
                'marketplace' => $meta,
                'csColumn' => (string) uc_config('cs_column', 'cs'),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /** Halaman Log Aktivitas (log TXT + audit trail database). */
    public function activity(): Response
    {
        return response()
            ->view('pages.activity', [
                'logTailLines' => (int) uc_config('log_tail_lines', 200),
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array{label:string}|null
     */
    private function marketplaceMeta(string $marketplace): ?array
    {
        $key = ResultStore::normalizeMarketplace($marketplace);
        if ($key === null) {
            return null;
        }

        $all = array_change_key_case((array) uc_config('marketplaces', []), CASE_LOWER);

        return ['key' => $key, 'label' => (string) ($all[$key]['label'] ?? ucfirst($key))];
    }

    /** Router kecil untuk ?action=... pada halaman utama. */
    public function action(Request $request, string $action): Response|JsonResponse|StreamedResponse
    {
        return match ($action) {
            'health' => $this->health($request),
            'logs' => $this->logs($request),
            'download' => $this->download($request),
            'results' => $this->results($request),
            'uploads' => $this->uploadsList($request),
            'summary' => $this->summary($request),
            'customer' => $this->customer($request),
            'columns' => $this->columns($request),
            'events' => $this->events($request),
            'reject' => $this->reject($request),
            default => $this->json(['ok' => false, 'message' => 'Endpoint tidak ditemukan.'], 404),
        };
    }

    public function health(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        return $this->json([
            'ok' => true,
            'excel' => $this->excel->check(),
            'database' => $this->database->check(),
        ]);
    }

    public function logs(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        try {
            return $this->json([
                'ok' => true,
                'log' => $this->log->tail((int) uc_config('log_tail_lines', 200)),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Gagal membaca log.'], 500);
        }
    }

    public function download(Request $request): Response|StreamedResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        try {
            $handle = $this->log->openForDownload();
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Log tidak dapat dibaca.'], 500);
        }

        if ($handle === null) {
            return response('Belum ada aktivitas upload.', 200, [
                'Content-Type' => 'text/plain; charset=utf-8',
                'Content-Disposition' => 'attachment; filename="upload_log.txt"',
                'Cache-Control' => 'no-store',
            ]);
        }

        return response()->streamDownload(static function () use ($handle): void {
            fpassthru($handle);
            flock($handle, LOCK_UN);
            fclose($handle);
        }, 'upload_log.txt', [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function results(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        $id = $request->query('id');
        $attempt = $request->query('attempt');
        $kind = $request->query('kind');

        if (! is_string($id) || ! UploadService::validId($id)
            || ! is_string($attempt) || preg_match('/^[a-f0-9]{16}$/D', $attempt) !== 1
            || ! in_array($kind, ['success', 'failed'], true)) {
            return $this->json(['ok' => false, 'message' => 'Parameter hasil tidak valid.'], 400);
        }

        try {
            $page = max(1, (int) $request->query('page', 1));
            $data = $this->results->readRows($id, $attempt, $kind, $page, (int) uc_config('result_page_size', 250));
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Hasil belum tersedia.'], 404);
        }

        return $this->json(['ok' => true, ...$data]);
    }

    public function uploadsList(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        $period = $request->query('period');
        if ($period !== null && (! is_string($period) || preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) !== 1)) {
            return $this->json(['ok' => false, 'message' => 'Format periode harus YYYY-MM.'], 400);
        }

        $marketplace = $request->query('marketplace');
        if ($marketplace !== null && ResultStore::normalizeMarketplace($marketplace) === null) {
            return $this->json(['ok' => false, 'message' => 'Marketplace tidak dikenal.'], 400);
        }

        try {
            $uploads = $this->results->recentUploads($period, (int) $request->query('limit', 20), $marketplace);
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Riwayat upload belum dapat dibaca.'], 503);
        }

        return $this->json(['ok' => true, 'uploads' => $uploads]);
    }

    public function summary(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        $column = $request->query('column');
        $year = $request->query('year', (string) now()->year);

        if (! is_string($column) || trim($column) === '' || strlen($column) > 255
            || ! is_string($year) || preg_match('/^(19|20|21)\d{2}$/', $year) !== 1) {
            return $this->json(['ok' => false, 'message' => 'Parameter rekap tidak valid (column, year).'], 400);
        }

        $marketplace = $request->query('marketplace');
        if ($marketplace !== null && ResultStore::normalizeMarketplace($marketplace) === null) {
            return $this->json(['ok' => false, 'message' => 'Marketplace tidak dikenal.'], 400);
        }

        try {
            $rows = ReportQuery::sumByPeriod($column, (int) $year, $marketplace);
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Rekap belum dapat dihitung.'], 503);
        }

        return $this->json([
            'ok' => true,
            'column' => trim($column),
            'year' => (int) $year,
            'marketplace' => ResultStore::normalizeMarketplace($marketplace),
            'periods' => $rows,
        ]);
    }

    /**
     * Rekap per customer: kelompokkan nilai kolom CS (kategori) lalu hitung
     * jumlah baris dan — bila kolom nilai diisi — jumlah nominalnya.
     */
    public function customer(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        $category = $request->query('category', (string) uc_config('cs_column', 'cs'));
        $value = $request->query('value');
        $year = $request->query('year');
        $marketplace = $request->query('marketplace');

        if (! is_string($category) || trim($category) === '' || strlen($category) > 255
            || ($value !== null && (! is_string($value) || strlen($value) > 255))
            || ($year !== null && (! is_string($year) || preg_match('/^(19|20|21)\d{2}$/', $year) !== 1))
            || ($marketplace !== null && ResultStore::normalizeMarketplace($marketplace) === null)) {
            return $this->json(['ok' => false, 'message' => 'Parameter rekap tidak valid (category, value, year, marketplace).'], 400);
        }

        try {
            $rows = ReportQuery::byCategory(
                $category,
                $value === null || trim($value) === '' ? null : $value,
                $year === null ? null : (int) $year,
                $marketplace,
            );
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Rekap per customer belum dapat dihitung.'], 503);
        }

        return $this->json([
            'ok' => true,
            'category' => trim($category),
            'value_column' => $value === null || trim($value) === '' ? null : trim($value),
            'year' => $year === null ? null : (int) $year,
            'marketplace' => ResultStore::normalizeMarketplace($marketplace),
            'rows' => $rows,
        ]);
    }

    /** Saran nama kolom untuk form rekap. */
    public function columns(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        $year = $request->query('year');
        $marketplace = $request->query('marketplace');

        if (($year !== null && (! is_string($year) || preg_match('/^(19|20|21)\d{2}$/', $year) !== 1))
            || ($marketplace !== null && ResultStore::normalizeMarketplace($marketplace) === null)) {
            return $this->json(['ok' => false, 'message' => 'Parameter tidak valid.'], 400);
        }

        try {
            $columns = ReportQuery::columns($marketplace, $year === null ? null : (int) $year);
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Daftar kolom belum dapat dibaca.'], 503);
        }

        return $this->json(['ok' => true, 'columns' => $columns]);
    }

    public function events(Request $request): JsonResponse
    {
        if (! $request->isMethod('GET')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        try {
            $events = $this->results->recentEvents((int) $request->query('limit', 50));
        } catch (Throwable $exception) {
            report($exception);

            return $this->json(['ok' => false, 'message' => 'Jejak audit belum dapat dibaca.'], 503);
        }

        return $this->json(['ok' => true, 'events' => $events]);
    }

    public function reject(Request $request): JsonResponse
    {
        if (! $request->isMethod('POST')) {
            return $this->json(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
        }

        $data = json_decode((string) $request->getContent(), true);
        if (! is_array($data)
            || ! is_string($data['id'] ?? null) || ! UploadService::validId($data['id'])
            || ! is_string($data['name'] ?? null)
            || ! is_int($data['size'] ?? null) || $data['size'] < 0
            || ! is_string($data['reason'] ?? null)) {
            return $this->json(['ok' => false, 'message' => 'Data penolakan tidak valid.'], 400);
        }

        if (! $this->log->append('WARN', 'CLIENT_REJECTED', $data['id'], $data['name'], $data['size'], $data['reason'])) {
            return $this->json(['ok' => false, 'message' => 'Gagal menulis log.'], 500);
        }

        return $this->json(['ok' => true]);
    }

    private function json(array $payload, int $status = 200): JsonResponse
    {
        return response()->json($payload, $status, [
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
