<?php

namespace App\Http\Controllers\Import;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessImportFile;
use App\Models\ImportError;
use App\Models\ImportFile;
use App\Models\ImportJob;
use App\Models\ImportPeriod;
use App\Models\ImportStagingRow;
use App\Models\MarketplaceAccount;
use App\Models\Shop;
use App\Services\Import\ImportService;
use App\Services\Import\ImportValidationException;
use App\Services\Import\ProgressStream;
use App\Services\Reporting\ExcelExporter;
use App\Services\Reporting\FileRecapService;
use App\Support\ActivityLogger;
use App\Support\ShopBootstrap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    public function __construct(
        private readonly ImportService $imports,
        private readonly FileRecapService $recap,
    ) {}

    /** Halaman Upload File. */
    public function create(Request $request): View
    {
        $defaultStart = $request->query('period_start');
        $defaultEnd = $request->query('period_end');
        if (! is_string($defaultStart) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $defaultStart)) {
            $defaultStart = now()->startOfMonth()->format('Y-m-d');
        }
        if (! is_string($defaultEnd) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $defaultEnd)) {
            $defaultEnd = now()->endOfMonth()->format('Y-m-d');
        }
        // Bila tabel shops masih kosong (seeder belum pernah jalan), isi dari config
        // agar pilihan Toko di form tidak kosong.
        ShopBootstrap::ensure();
        $prefillShop = (string) $request->query('shop', '');
        $prefillType = (string) $request->query('file_type', '');
        $prefillType = array_key_exists($prefillType, (array) config('marketplace.file_types', [])) ? $prefillType : '';

        return view('imports.create', [
            'shops' => Shop::query()->where('is_active', true)->orderBy('name')->get(),
            'marketplaces' => MarketplaceAccount::options(),
            'fileTypes' => config('marketplace.file_types', []),
            'headerSpecs' => config('marketplace.headers', []),
            'defaultStart' => $defaultStart,
            'defaultEnd' => $defaultEnd,
            'prefillShop' => $prefillShop,
            'prefillType' => $prefillType,
            'maxBytes' => (int) config('marketplace.import.max_file_bytes', 100 * 1024 * 1024),
            'allowed' => (array) config('marketplace.import.allowed_extensions', ['xlsx', 'xls', 'csv']),
            'recent' => ImportFile::query()->with(['shop:id,name', 'period:id,label'])->orderByDesc('id')->limit(5)->get(),
            'queueIsSync' => config('queue.default') === 'sync',
        ]);
    }

    /** Proses upload (POST). */
    public function store(Request $request): RedirectResponse|JsonResponse|StreamedResponse
    {
        $validated = $request->validate([
            'shop' => ['required', 'string', 'max:50'],
            'marketplace' => ['nullable', 'string', 'in:'.implode(',', MarketplaceAccount::supportedCodes())],
            'file_type' => ['required', 'string', 'in:'.implode(',', array_keys((array) config('marketplace.file_types', [])))],
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['required', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'file' => ['required', 'file', 'max:'.(int) ceil(((int) config('marketplace.import.max_file_bytes', 100 * 1024 * 1024)) / 1024)],
        ], [
            'file.required' => 'Pilih file laporan yang akan diupload.',
            'file.max' => 'Ukuran file melebihi batas.',
            'period_end.after_or_equal' => 'Tanggal akhir periode tidak boleh lebih awal dari tanggal mulai.',
        ]);

        // Jalur stream (X-Upload-Progress + antrean sync): file divalidasi &
        // disimpan dulu, lalu diproses SETelah baris "start" terkirim — respons
        // membawa progres nyata (persentase baris + ETA) selama parsing berjalan.
        $wantsStream = $request->hasHeader('X-Upload-Progress') && config('queue.default') === 'sync';
        $input = [
            'shop' => $validated['shop'],
            'marketplace' => $validated['marketplace'] ?? config('marketplace.marketplace.key', 'shopee'),
            'file_type' => $validated['file_type'],
            'period_start' => $validated['period_start'],
            'period_end' => $validated['period_end'],
        ];

        try {
            $file = $wantsStream
                ? $this->imports->prepare($request->file('file'), $input, Auth::user())
                : $this->imports->store($request->file('file'), $input, Auth::user());
        } catch (ImportValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Validasi gagal.', 'errors' => $e->errors], 422);
            }

            return back()->withInput()->withErrors(['file' => $e->errors]);
        }

        $this->ensureImportWorker();

        if ($wantsStream) {
            return $this->streamImport($file);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $file->id,
                'status' => $file->status,
                'redirect' => route('imports.show', $file),
                'progress' => route('imports.progress', $file),
            ]);
        }

        return redirect()->route('imports.show', $file)->with('status', 'File berhasil diunggah dan masuk antrean proses import.');
    }

    /**
     * Respons stream NDJSON (antrean sync): "start" → baris "progress" nyata
     * dari job → "done". Klien membaca baris demi baris sehingga popup menampilkan
     * persentase + jumlah baris + ETA, bukan indeterminate tanpa batas waktu.
     */
    private function streamImport(ImportFile $file): StreamedResponse
    {
        $redirect = route('imports.show', $file);
        $progress = route('imports.progress', $file);

        return response()->stream(function () use ($file, $redirect, $progress): void {
            $this->streamLine(['type' => 'start', 'id' => $file->id, 'redirect' => $redirect, 'progress' => $progress]);
            ProgressStream::begin();
            try {
                ProcessImportFile::dispatch($file->id);
            } finally {
                ProgressStream::end();
            }
            $file->refresh();
            $this->streamLine([
                'type' => 'done',
                'id' => $file->id,
                'redirect' => $redirect,
                'status' => $file->status,
                'finished' => true,
                'percent' => $file->progressPercent(),
            ]);
        }, 200, [
            'Content-Type' => 'application/x-ndjson; charset=UTF-8',
            'Cache-Control' => 'no-cache, no-store, must-revalidate',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** Tulis satu baris NDJSON + dorong keluar (di luar environment testing). */
    private function streamLine(array $payload): void
    {
        echo json_encode($payload, JSON_UNESCAPED_UNICODE)."\n";
        if (! app()->environment('testing')) {
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            @flush();
        }
    }

    /** Halaman Hasil Parsing: daftar file + status proses. */
    public function index(Request $request): View
    {
        $query = ImportFile::query()->with(['shop:id,name', 'period:id,label,year,month', 'account:id,label']);
        $shop = (string) $request->query('shop', '');
        if ($shop !== '' && preg_match('/^[a-z0-9_-]+$/', $shop)) {
            $query->whereHas('shop', fn ($q) => $q->where('code', $shop));
        }
        $type = (string) $request->query('type', '');
        if ($type !== '' && array_key_exists($type, (array) config('marketplace.file_types', []))) {
            $query->where('file_type', $type);
        }
        $status = (string) $request->query('status', '');
        if (in_array($status, ['queued', 'processing', 'completed', 'partial', 'failed'], true)) {
            $query->where('status', $status);
        }
        $marketplace = \App\Services\Reporting\ReportFilter::cleanMarketplace($request->query('marketplace'));
        if ($marketplace !== null) {
            $query->whereHas('account', fn ($q) => $q->where('marketplace', $marketplace));
        }
        $files = $query->orderByDesc('id')->get();

        ShopBootstrap::ensure();

        return view('imports.index', [
            'files' => $files,
            'shops' => Shop::query()->orderBy('name')->get(),
            'marketplaces' => $this->recap->marketplaceOptions(),
            'fileTypes' => config('marketplace.file_types', []),
            'filter' => ['shop' => $shop, 'type' => $type, 'status' => $status, 'marketplace' => $marketplace ?? ''],
            'queueIsSync' => config('queue.default') === 'sync',
        ]);
    }

    /** Halaman detail hasil parsing satu file. */
    public function show(ImportFile $importFile): View
    {
        $importFile->load(['shop', 'account', 'period', 'uploader:id,name']);
        $jobs = $importFile->jobs()->orderBy('job_type')->orderBy('chunk_index')->get();
        // Jangan pakai nama variabel $errors (bertabrakan dengan MessageBag di layout).
        $errorRows = $importFile->errors()->orderBy('row_number')->limit(100)->get();
        $errorCount = $importFile->errors()->count();
        $errorByCode = $importFile->errors()->selectRaw('error_code, COUNT(*) as c')->groupBy('error_code')->orderByDesc('c')->limit(10)->get();
        $parseJob = $jobs->firstWhere('job_type', 'parse');
        $invalidStaging = ImportStagingRow::query()->where('import_file_id', $importFile->id)->where('status', 'invalid')->count();

        return view('imports.show', [
            'file' => $importFile,
            'jobs' => $jobs,
            'errorRows' => $errorRows,
            'errorCount' => $errorCount,
            'errorByCode' => $errorByCode,
            'parseJob' => $parseJob,
            'invalidStaging' => $invalidStaging,
            'progress' => $this->progressPayload($importFile),
        ]);
    }

    /** JSON progress nyata (dipakai polling di halaman detail & daftar). */
    public function progress(ImportFile $importFile): JsonResponse
    {
        // Self-healing: bila worker tidak hidup (mis. server dimulai tanpa
        // serve.bat / worker mati), polling ini menyalakan ulang otomatis.
        $this->ensureImportWorker();

        return response()->json($this->progressPayload($importFile));
    }

    /**
     * Nyalakan worker antrean (import:work) bila belum ada yang hidup.
     * Singleton via lock flock di command-nya, jadi aman dipanggil tiap poll.
     */
    private function ensureImportWorker(): void
    {
        if (config('queue.default') === 'sync' || app()->environment('testing')) {
            return;
        }

        $lockPath = storage_path('framework/import-worker.lock');
        @mkdir(dirname($lockPath), 0775, true);
        $fh = @fopen($lockPath, 'c');
        if ($fh === false) {
            return;
        }

        if (@flock($fh, LOCK_EX | LOCK_NB)) {
            // Tidak ada worker hidup → lepaskan lock lalu spawn.
            @flock($fh, LOCK_UN);
            @fclose($fh);

            $cmd = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('artisan')).' import:work';
            if (DIRECTORY_SEPARATOR === '\\') {
                @pclose(@popen('start /B "" '.$cmd, 'r'));
            } else {
                @exec($cmd.' > /dev/null 2>&1 &');
            }

            return;
        }

        // Lock terpegang → worker sedang hidup.
        @fclose($fh);
    }

    private function progressPayload(ImportFile $importFile): array
    {
        $chunkJobs = $importFile->jobs()->where('job_type', 'chunk')->get();
        $parseJob = $importFile->jobs()->where('job_type', 'parse')->first();
        $totalChunks = $chunkJobs->count();
        $doneChunks = $chunkJobs->where('status', 'completed')->count();
        $failedChunks = $chunkJobs->where('status', 'failed')->count();
        $activeChunk = $chunkJobs->firstWhere('status', 'running');

        $percent = $importFile->progressPercent();
        $finished = in_array($importFile->status, [ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PARTIAL, ImportFile::STATUS_FAILED], true);

        return [
            'eta_seconds' => $importFile->etaSeconds(),
            'id' => $importFile->id,
            'status' => $importFile->status,
            'status_label' => $importFile->statusLabel(),
            'finished' => $finished,
            'percent' => $percent,
            'total_rows' => (int) $importFile->total_rows,
            'processed_rows' => (int) $importFile->processed_rows,
            'success_rows' => (int) $importFile->success_rows,
            'failed_rows' => (int) $importFile->failed_rows,
            'new_rows' => (int) $importFile->new_rows,
            'updated_rows' => (int) $importFile->updated_rows,
            'unchanged_rows' => (int) $importFile->unchanged_rows,
            'chunks_total' => $totalChunks,
            'chunks_done' => $doneChunks,
            'chunks_failed' => $failedChunks,
            'parse_status' => $parseJob->status ?? null,
            'parse_error' => $parseJob?->error_message,
            'active_rows' => (int) ($activeChunk?->total_rows ?? 0),
            'error_summary' => $importFile->error_summary,
            'redirect' => $finished ? null : null,
        ];
    }

    /** Daftar error lengkap (halaman). */
    /** Unduh file asli hasil upload. */
    public function download(ImportFile $importFile): StreamedResponse
    {
        $disk = Storage::disk($importFile->storageDiskName());
        abort_unless($disk->exists($importFile->stored_path), 404);

        return $disk->download($importFile->stored_path, $importFile->original_name);
    }

    public function errors(Request $request, ImportFile $importFile): View
    {
        $errors = ImportError::query()
            ->where('import_file_id', $importFile->id)
            ->orderBy('row_number')
            ->get();
        $exportUrl = route('imports.errors.export', $importFile);

        return view('imports.errors', [
            'file' => $importFile->load(['shop', 'period']),
            'errorRows' => $errors,
            'exportUrl' => $exportUrl,
        ]);
    }

    /** Download laporan error (CSV, semua baris error file ini). */
    public function exportErrors(ImportFile $importFile, ExcelExporter $exporter): Response
    {
        $rows = DB::table('import_errors')
            ->where('import_file_id', $importFile->id)
            ->orderBy('row_number')
            ->get()
            ->map(fn ($e) => [
                'Baris' => $e->row_number,
                'Kolom' => $e->column_name,
                'Tingkat' => $e->severity,
                'Kode' => $e->error_code,
                'Pesan' => $e->message,
                'Nilai' => $e->raw_value,
            ])->all();

        ActivityLogger::log('export_report', 'Unduh laporan error import file #'.$importFile->id.' ('.$importFile->original_name.')', ImportFile::class, $importFile->id);

        $name = 'error_import_'.$importFile->id.'_'.date('Ymd_His').'.csv';

        return $exporter->csv(['Baris', 'Kolom', 'Tingkat', 'Kode', 'Pesan', 'Nilai'], $rows, $name);
    }

    /** Hapus record import (tidak menghapus transaksi yang sudah masuk). */
    public function destroy(Request $request, ImportFile $importFile): RedirectResponse
    {
        if (in_array($importFile->status, [ImportFile::STATUS_QUEUED, ImportFile::STATUS_PROCESSING], true)) {
            return back()->withErrors(['file' => 'File masih diproses, tidak bisa dihapus.']);
        }

        // Jangan hapus data transaksi; hanya record import + staging + error + berkas.
        DB::transaction(function () use ($importFile): void {
            $importFile->errors()->delete();
            $importFile->stagingRows()->delete();
            $importFile->jobs()->delete();
            $importFile->delete();
        });
        $disk = Storage::disk($importFile->storageDiskName());
        if ($importFile->stored_path && $disk->exists($importFile->stored_path)) {
            $disk->delete($importFile->stored_path);
        }
        ActivityLogger::log('data_change', 'Menghapus record import #'.$importFile->id.' ('.$importFile->original_name.'). Data transaksi tidak dihapus.', ImportFile::class, $importFile->id);

        return redirect()->route('imports.index')->with('status', 'Record import dihapus. Data transaksi yang sudah masuk tidak ikut terhapus.');
    }
}
