<?php

namespace App\Services\Import;

use App\Jobs\ProcessImportFile;
use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\MarketplaceAccount;
use App\Models\Shop;
use App\Support\ActivityLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Menerima file upload: validasi → simpan → buat record import → kirim ke antrean.
 * Parsing tidak dilakukan di request HTTP ini (kecuali QUEUE_CONNECTION=sync,
 * yang menjalankan job secara berurutan sebagai antrean).
 */
class ImportService
{
    public function __construct(
        private readonly ImportFileValidator $validator,
        private readonly ParserRegistry $parsers,
        private readonly ImportStorageService $storage,
    ) {}

    /**
     * @param  array{shop: string, marketplace: string, file_type: string, period_start: string, period_end: string, account_key?: ?string}  $input
     *
     * @throws ImportValidationException
     */
    /**
     * Simpan + langsung kirim ke antrean (dipakai pemanggil lama & tes).
     * Jalur upload ber-stream progress memakai prepare() lalu dispatch sendiri
     * setelah baris "start" terkirim ke klien.
     */
    public function store(UploadedFile $upload, array $input, ?\App\Models\User $user = null): ImportFile
    {
        $file = $this->prepare($upload, $input, $user);
        ProcessImportFile::dispatch($file->id);

        // Refresh setelah dispatch: pada antrean sync job sudah jalan inline,
        // jadi status/angka yang dikembalikan ikut terbaru (bukan 'queued').
        return $file->refresh();
    }

    /**
     * Validasi + simpan file + record import TANPA dispatch job — dipakai
     * controller untuk stream progres (queue=sync).
     */
    public function prepare(UploadedFile $upload, array $input, ?\App\Models\User $user = null): ImportFile
    {
        $errors = $this->validator->validateUpload($upload);
        $fileType = (string) ($input['file_type'] ?? '');
        if (! in_array($fileType, $this->parsers->types(), true)) {
            $errors[] = 'Jenis file tidak dikenal.';
        }
        $shop = $this->resolveShop((string) ($input['shop'] ?? ''));
        if ($shop === null) {
            $errors[] = 'Toko tidak ditemukan.';
        }
        $marketplace = strtolower(trim((string) ($input['marketplace'] ?? config('marketplace.marketplace.key', 'shopee'))));
        if (! in_array($marketplace, \App\Models\MarketplaceAccount::supportedCodes(), true)) {
            $errors[] = 'Marketplace tidak didukung: '.$marketplace.'.';
        }

        $periodStart = $this->parseDate((string) ($input['period_start'] ?? ''), $errors, 'Tanggal mulai periode');
        $periodEnd = $this->parseDate((string) ($input['period_end'] ?? ''), $errors, 'Tanggal akhir periode');
        if ($periodStart !== null && $periodEnd !== null) {
            if ($periodEnd < $periodStart) {
                $errors[] = 'Tanggal akhir periode tidak boleh lebih awal dari tanggal mulai.';
            }
            $startMonth = substr($periodStart, 0, 7);
            $endMonth = substr($periodEnd, 0, 7);
            if ($startMonth !== $endMonth) {
                // Diperbolehkan, tetapi label mengikuti rentang tanggal.
            }
            $days = (int) ceil((strtotime($periodEnd) - strtotime($periodStart)) / 86400);
            if ($days > 62) {
                $errors[] = 'Rentang periode terlalu panjang (maksimal 62 hari).';
            }
        }

        if ($errors !== []) {
            throw new ImportValidationException($errors);
        }

        $account = MarketplaceAccount::query()
            ->where('shop_id', $shop->id)
            ->where('marketplace', $marketplace)
            ->when(! empty($input['account_key']), fn ($q) => $q->where('account_key', $input['account_key']))
            ->orderBy('id')
            ->first();
        if ($account === null) {
            throw new ImportValidationException(['Akun marketplace untuk toko '.$shop->name.' belum tersedia. Jalankan seeder atau tambahkan di Pengaturan.']);
        }

        $ext = strtolower((string) $upload->getClientOriginalExtension());
        $checksum = hash_file('sha256', (string) $upload->getRealPath()) ?: null;

        // Simpan file sementara dulu untuk validasi header.
        $disk = $this->storage->disk();
        $tempPath = $upload->storeAs('imports/tmp', uniqid('chk_', true).'.'.$ext, $this->storage->diskName());
        $absTemp = $disk->path($tempPath);

        try {
            $header = $this->validator->validateHeader($absTemp, $fileType);
        } catch (\Throwable $e) {
            $disk->delete($tempPath);
            throw new ImportValidationException(['File tidak bisa dibaca sebagai laporan '.$fileType.': '.$e->getMessage()]);
        }
        if (! $header['ok']) {
            $disk->delete($tempPath);
            throw new ImportValidationException([$header['message'] ?? 'Header file tidak sesuai.']);
        }

        // Nama file standar: {prefix}_{YYYYMMDD}_{YYYYMMDD}.{ext}
        $prefix = (string) config('marketplace.file_types.'.$fileType.'.prefix', $fileType);
        $standardName = $prefix.'_'.str_replace('-', '', $periodStart).'_'.str_replace('-', '', $periodEnd).'.'.$ext;

        [$year, $month] = [(int) substr($periodStart, 0, 4), (int) substr($periodStart, 5, 2)];

        // Path staging mengikuti periode laporan, bukan tanggal upload.
        // Pemindahan ke active/history dilakukan setelah hasil akhir diketahui.
        $filename = Str::uuid()->toString().'_'.$standardName;
        $finalPath = $this->storage->stagingPath($shop, $account, $periodStart, $filename);
        $disk->makeDirectory(dirname($finalPath));
        $disk->move($tempPath, $finalPath);
        $fileSize = (int) ($disk->size($finalPath) ?: $upload->getSize());

        return DB::transaction(function () use ($shop, $account, $fileType, $upload, $standardName, $finalPath, $fileSize, $disk, $ext, $checksum, $periodStart, $periodEnd, $year, $month, $user): ImportFile {
            $period = ImportPeriod::query()
                ->where('shop_id', $shop->id)
                ->whereDate('period_start', $periodStart)
                ->whereDate('period_end', $periodEnd)
                ->first();
            if ($period === null) {
                $period = ImportPeriod::create([
                    'shop_id' => $shop->id,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'label' => period_label_id($year, $month),
                    'year' => $year,
                    'month' => $month,
                ]);
            }

            // Deteksi upload ulang: file sejenis untuk toko+akun+periode+jenis yang sama.
            $previous = ImportFile::query()
                ->where('shop_id', $shop->id)
                ->where('marketplace_account_id', $account->id)
                ->where('import_period_id', $period->id)
                ->where('file_type', $fileType)
                ->orderByDesc('id')
                ->first();

            $sameHash = $checksum !== null && ImportFile::query()
                ->where('shop_id', $shop->id)
                ->where('marketplace_account_id', $account->id)
                ->where('checksum_sha256', $checksum)
                ->where('status', '!=', ImportFile::STATUS_FAILED)
                ->exists();
            if ($sameHash) {
                $disk->delete($finalPath);
                throw new ImportValidationException(['File ini sudah pernah diunggah (isi file identik dengan upload sebelumnya).']);
            }

            $file = ImportFile::create([
                'import_period_id' => $period->id,
                'shop_id' => $shop->id,
                'marketplace_account_id' => $account->id,
                'file_type' => $fileType,
                'original_name' => mb_substr($upload->getClientOriginalName(), 0, 255),
                'standard_name' => mb_substr($standardName, 0, 191),
                'stored_path' => $finalPath,
                'storage_disk' => $this->storage->diskName(),
                'storage_state' => ImportFile::STORAGE_STAGING,
                'is_current' => false,
                'period_year' => $year,
                'period_month' => $month,
                'extension' => $ext,
                'size_bytes' => $fileSize,
                'checksum_sha256' => $checksum,
                'status' => ImportFile::STATUS_QUEUED,
                'is_reupload' => $previous !== null,
                'previous_file_id' => $previous?->id,
                'uploaded_by' => $user?->id,
                'uploaded_by_name' => $user?->name,
            ]);

            ActivityLogger::log(
                $file->is_reupload ? 'reupload' : 'upload_file',
                ($file->is_reupload ? 'Upload ulang ' : 'Upload ').$file->fileTypeLabel().' "'.$file->original_name.'" untuk '.$shop->name.' periode '.$periodStart.' s.d. '.$periodEnd,
                ImportFile::class,
                $file->id,
                ['shop' => $shop->code, 'file_type' => $fileType, 'standard_name' => $standardName, 'reupload' => $file->is_reupload, 'storage_state' => $file->storage_state, 'stored_path' => $file->stored_path],
            );

            return $file->refresh();
        });
    }

    private function resolveShop(string $code): ?Shop
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            return null;
        }

        return Shop::query()->where('code', $code)->first();
    }

    /** @param array<int,string> $errors */
    private function parseDate(string $value, array &$errors, string $label): ?string
    {
        $value = trim($value);
        if ($value === '') {
            $errors[] = $label.' wajib diisi.';

            return null;
        }
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($dt === false || $dt->format('Y-m-d') !== $value) {
            $errors[] = $label.' harus berformat YYYY-MM-DD.';

            return null;
        }
        $year = (int) $dt->format('Y');
        if ($year < 2000 || $year > 2100) {
            $errors[] = $label.' di luar rentang tahun yang didukung (2000–2100).';

            return null;
        }

        return $value;
    }

    public function fileTypeOptions(): array
    {
        $out = [];
        foreach ((array) config('marketplace.file_types', []) as $key => $meta) {
            $out[$key] = (string) ($meta['label'] ?? $key);
        }

        return $out;
    }

    public function standardName(string $fileType, string $periodStart, string $periodEnd, string $ext): string
    {
        $prefix = (string) config('marketplace.file_types.'.$fileType.'.prefix', $fileType);

        return $prefix.'_'.str_replace('-', '', $periodStart).'_'.str_replace('-', '', $periodEnd).'.'.$ext;
    }
}
