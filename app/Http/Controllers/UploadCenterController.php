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

    public function index(Request $request): Response
    {
        $period = $request->query('period');
        $period = is_string($period) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1 ? $period : '';
        $marketplace = ResultStore::normalizeMarketplace($request->query('marketplace')) ?? '';

        return response()
            ->view('upload-center', [
                'extensions' => (array) uc_config('extensions', []),
                'maxBytes' => (int) uc_config('max_file_bytes'),
                'maxRequestKb' => (int) uc_config('max_request_kilobytes'),
                'marketplaces' => (array) uc_config('marketplaces', []),
                'prefillPeriod' => $period,
                'prefillMarketplace' => $marketplace,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Halaman "Rekap per File (Periodik Bulanan)".
     *
     * marketplace null = semua marketplace (tab "Semua"), atau satu kunci
     * bertamed/saimed (dari route /rekap-file/{marketplace} atau ?marketplace=).
     * Semua data dirender di server; memilih periode/tahun cukup lewat query
     * string sehingga halaman tetap jalan tanpa JavaScript.
     */
    public function recapFile(Request $request, ?string $marketplace = null): Response
    {
        $marketplace = $this->resolveMarketplaceFilter($request, $marketplace);
        $meta = $marketplace === null ? null : $this->marketplaceMeta($marketplace);
        abort_if($marketplace !== null && $meta === null, 404);

        $now = now();
        $period = $this->validPeriod($request->query('period'));
        $year = $period !== null
            ? (int) substr($period, 0, 4)
            : $this->validYear($request->query('year')) ?? $now->year;

        // Data mungkin belum bisa dibaca (DB belum siap) — halaman tetap tampil.
        $summary = ['year' => $year, 'periods' => [], 'years' => [], 'unassigned' => ['files' => 0, 'total' => 0, 'success' => 0, 'failed' => 0]];
        $files = [];
        $databaseError = null;
        try {
            $summary = $this->results->periodSummary($marketplace, $year);
            if ($period === null) {
                $period = $this->defaultPeriod($summary, $year, $now);
            }
            $files = $this->results->periodUploads($marketplace, $year, (int) substr($period, 5, 2));
        } catch (Throwable $exception) {
            report($exception);
            $databaseError = 'Data rekap belum dapat dibaca dari database. Periksa koneksi MySQL lalu muat ulang halaman.';
            $period ??= sprintf('%04d-%02d', $year, $now->month);
        }

        $month = (int) substr($period, 5, 2);
        $byMonth = [];
        foreach ($summary['periods'] as $row) {
            $byMonth[$row['month']] = $row;
        }

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $row = $byMonth[$m] ?? null;
            $months[] = [
                'month' => $m,
                'short' => self::SHORT_MONTHS[$m],
                'year' => $year,
                'period' => sprintf('%04d-%02d', $year, $m),
                'label' => self::SHORT_MONTHS[$m].' '.$year,
                'files' => $row['files'] ?? 0,
                'total' => $row['total'] ?? 0,
                'success' => $row['success'] ?? 0,
                'failed' => $row['failed'] ?? 0,
            ];
        }

        $selected = $byMonth[$month] ?? ['files' => 0, 'total' => 0, 'success' => 0, 'failed' => 0];
        $totalRows = (int) $selected['total'];
        $successRows = (int) $selected['success'];
        $failedRows = (int) $selected['failed'];
        $fileCount = count($files);

        $years = $summary['years'];
        if (! in_array($year, $years, true)) {
            $years[] = $year;
            sort($years);
        }

        return response()
            ->view('pages.recap-file', [
                'marketplaceKey' => $marketplace,
                'marketplace' => $meta,
                'marketplaces' => (array) uc_config('marketplaces', []),
                'year' => $year,
                'years' => $years,
                'prevYear' => $year > 2000 ? $year - 1 : null,
                'nextYear' => $year < 2100 ? $year + 1 : null,
                'period' => $period,
                'periodLabel' => ResultStore::periodLabel($year, $month),
                'periodRange' => sprintf('01 %s %d – %02d %s %d', self::SHORT_MONTHS[$month], $year, \Carbon\Carbon::create($year, $month, 1)->daysInMonth, self::SHORT_MONTHS[$month], $year),
                'months' => $months,
                'files' => $files,
                'stats' => [
                    'files' => $fileCount,
                    'total' => $totalRows,
                    'success' => $successRows,
                    'failed' => $failedRows,
                    'successPct' => $totalRows > 0 ? round($successRows / $totalRows * 100, 1) : null,
                    'failedPct' => $totalRows > 0 ? round($failedRows / $totalRows * 100, 1) : null,
                ],
                'unassigned' => $summary['unassigned'],
                'databaseError' => $databaseError,
            ])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * Unduh rekap satu periode sebagai berkas Excel (.xls, tabel HTML yang
     * dibuka Excel/LibreOffice) — tombol "Unduh Rekap (Excel)".
     */
    public function exportRecapFile(Request $request): Response
    {
        $marketplace = $this->resolveMarketplaceFilter($request, null);
        $meta = $marketplace === null ? null : $this->marketplaceMeta($marketplace);
        abort_if($marketplace !== null && $meta === null, 404);

        $period = $this->validPeriod($request->query('period'));
        if ($period === null) {
            return response('Parameter period harus YYYY-MM.', 400, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $year = (int) substr($period, 0, 4);
        $month = (int) substr($period, 5, 2);
        $label = ResultStore::periodLabel($year, $month);
        $scope = $meta === null ? 'Semua Marketplace' : $meta['label'];

        try {
            $files = $this->results->periodUploads($marketplace, $year, $month);
        } catch (Throwable $exception) {
            report($exception);

            return response('Data rekap belum dapat dibaca dari database.', 503, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $totals = ['files' => count($files), 'total' => 0, 'success' => 0, 'failed' => 0];
        foreach ($files as $file) {
            $totals['total'] += (int) $file['total'];
            $totals['success'] += (int) $file['success'];
            $totals['failed'] += (int) $file['failed'];
        }
        $pct = static fn (int $part, int $whole): string => $whole > 0 ? number_format($part / $whole * 100, 1, ',', '.').'%' : '0%';

        $e = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<html><head><meta charset="utf-8"><title>Rekap File '.$e($label).' — '.$e($scope).'</title></head><body>';
        $html .= '<table border="1" cellspacing="0" cellpadding="4">';
        $html .= '<tr><th colspan="6" style="font-size:16pt">Rekap per File (Periodik Bulanan)</th></tr>';
        $html .= '<tr><td colspan="6">Marketplace: '.$e($scope).' · Periode: '.$e($label).'</td></tr>';
        $html .= '<tr><th>Total Transaksi</th><th>Success</th><th>%</th><th>Gagal</th><th>%</th><th>Total File</th></tr>';
        $html .= '<tr><td>'.$e($totals['total']).'</td><td>'.$e($totals['success']).'</td><td>'.$e($pct($totals['success'], $totals['total'])).'</td><td>'.$e($totals['failed']).'</td><td>'.$e($pct($totals['failed'], $totals['total'])).'</td><td>'.$e($totals['files']).'</td></tr>';
        $html .= '</table><br><table border="1" cellspacing="0" cellpadding="4">';
        $html .= '<tr><th>No</th><th>Waktu Upload</th><th>Nama File</th><th>Pengunggah</th><th>Marketplace</th><th>Status</th><th>Sukses</th><th>Gagal</th><th>Total Row</th></tr>';
        if ($files === []) {
            $html .= '<tr><td colspan="9">Belum ada file yang diupload untuk periode '.$e($label).'.</td></tr>';
        }
        foreach ($files as $index => $file) {
            $html .= '<tr>'
                .'<td>'.($index + 1).'</td>'
                .'<td>'.$e($file['created_at']).'</td>'
                .'<td>'.$e($file['name']).'</td>'
                .'<td>'.$e($file['uploader'] ?? '').'</td>'
                .'<td>'.$e(isset($file['marketplace']) && $file['marketplace'] !== null ? ($this->marketplaceMeta((string) $file['marketplace'])['label'] ?? $file['marketplace']) : '').'</td>'
                .'<td>'.$e($file['status']).'</td>'
                .'<td>'.$e($file['success']).'</td>'
                .'<td>'.$e($file['failed']).'</td>'
                .'<td>'.$e($file['total']).'</td>'
                .'</tr>';
        }
        $html .= '<tr><td colspan="6"><b>Total</b></td><td><b>'.$e($totals['success']).'</b></td><td><b>'.$e($totals['failed']).'</b></td><td><b>'.$e($totals['total']).'</b></td></tr>';
        $html .= '</table></body></html>';

        $name = 'Rekap-File-'.($marketplace ?? 'Semua').'-'.$period.'.xls';

        return response($html, 200, [
            'Content-Type' => 'application/vnd.ms-excel; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Halaman Rekap Data CS (per customer) untuk satu marketplace / semua. */
    public function recapCustomer(Request $request, ?string $marketplace = null): Response
    {
        $marketplace = $this->resolveMarketplaceFilter($request, $marketplace);
        $meta = $marketplace === null ? null : $this->marketplaceMeta($marketplace);
        abort_if($marketplace !== null && $meta === null, 404);

        return response()
            ->view('pages.recap-customer', [
                'marketplaceKey' => $marketplace,
                'marketplace' => $meta,
                'marketplaces' => (array) uc_config('marketplaces', []),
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

    /** Nama bulan pendek untuk kartu periode & rentang tanggal. */
    private const SHORT_MONTHS = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
        7 => 'Jul', 8 => 'Agu', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];

    /**
     * Marketplace dari route (/rekap-file/{marketplace}) atau query
     * (?marketplace=bertamed|saimed). Kosong = semua marketplace (null).
     */
    private function resolveMarketplaceFilter(Request $request, ?string $routeMarketplace): ?string
    {
        $candidate = $routeMarketplace;
        if ($candidate === null) {
            $query = $request->query('marketplace');
            $candidate = is_string($query) ? $query : null;
        }
        $candidate = $candidate === null ? null : trim($candidate);
        if ($candidate === null || $candidate === '') {
            return null;
        }

        return ResultStore::normalizeMarketplace($candidate) ?? $candidate;
    }

    private function validPeriod(mixed $period): ?string
    {
        if (! is_string($period) || preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', trim($period), $match) !== 1) {
            return null;
        }
        $year = (int) $match[1];

        return $year >= 2000 && $year <= 2100 ? trim($period) : null;
    }

    private function validYear(mixed $year): ?int
    {
        if (! is_string($year) && ! is_int($year)) {
            return null;
        }
        $year = (int) $year;

        return $year >= 2000 && $year <= 2100 ? $year : null;
    }

    /**
     * Periode yang dipilih bila URL tidak menyebut periode: bulan terakhir
     * yang punya file pada tahun itu; bila tidak ada, bulan berjalan.
     *
     * @param  array{periods:list<array{month:int}>}  $summary
     */
    private function defaultPeriod(array $summary, int $year, \DateTimeInterface $now): string
    {
        if ($summary['periods'] !== []) {
            $last = end($summary['periods']);

            return sprintf('%04d-%02d', $year, (int) $last['month']);
        }

        $month = $year === (int) $now->format('Y') ? (int) $now->format('n') : 12;

        return sprintf('%04d-%02d', $year, $month);
    }

    /**
     * @return array{key:string,label:string}|null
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
