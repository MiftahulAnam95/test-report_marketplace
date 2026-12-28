<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportFile extends Model
{
    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIAL = 'partial';
    public const STATUS_FAILED = 'failed';

    public const STORAGE_STAGING = 'staging';
    public const STORAGE_ACTIVE = 'active';
    public const STORAGE_HISTORY = 'history';
    public const STORAGE_FAILED = 'failed';
    public const STORAGE_ARCHIVED = 'archived';

    protected $fillable = [
        'import_period_id', 'shop_id', 'marketplace_account_id', 'file_type',
        'original_name', 'standard_name', 'stored_path', 'storage_disk', 'storage_state',
        'is_current', 'period_year', 'period_month', 'extension', 'size_bytes',
        'checksum_sha256', 'status', 'total_rows', 'processed_rows', 'success_rows',
        'failed_rows', 'new_rows', 'updated_rows', 'unchanged_rows', 'is_reupload',
        'previous_file_id', 'superseded_by_id', 'superseded_at', 'archived_at',
        'uploaded_by', 'uploaded_by_name', 'error_summary',
        'started_at', 'finished_at',
    ];

    protected $casts = [
        'is_reupload' => 'boolean',
        'is_current' => 'boolean',
        'period_year' => 'integer',
        'period_month' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'superseded_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function period(): BelongsTo
    {
        return $this->belongsTo(ImportPeriod::class, 'import_period_id');
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MarketplaceAccount::class, 'marketplace_account_id');
    }

    public function jobs(): HasMany
    {
        return $this->hasMany(ImportJob::class);
    }

    public function stagingRows(): HasMany
    {
        return $this->hasMany(ImportStagingRow::class);
    }

    public function errors(): HasMany
    {
        return $this->hasMany(ImportError::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** File yang menggantikan versi ini sebagai file aktif pada kunci alami yang sama. */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }

    public function previousFile(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_file_id');
    }

    public function scopeCurrentVersion($query)
    {
        return $query->where('is_current', true);
    }

    public function storageDiskName(): string
    {
        $disk = trim((string) ($this->storage_disk ?? ''));

        return $disk !== '' ? $disk : (string) config('marketplace.import.disk', 'local');
    }

    public function storageLabel(): string
    {
        return match ((string) ($this->storage_state ?? self::STORAGE_STAGING)) {
            self::STORAGE_ACTIVE => 'Aktif',
            self::STORAGE_HISTORY => 'History',
            self::STORAGE_FAILED => 'Gagal',
            self::STORAGE_ARCHIVED => 'Arsip',
            default => 'Staging',
        };
    }

    public function isActiveVersion(): bool
    {
        return (bool) $this->is_current
            && (string) $this->storage_state === self::STORAGE_ACTIVE;
    }

    public function fileTypeLabel(): string
    {
        return (string) config('marketplace.file_types.'.$this->file_type.'.short', $this->file_type);
    }

    /**
     * Persentase nyata berdasarkan baris yang sudah diproses. Null = belum ada
     * total baris (fase baca file / menunggu antrean) — UI menampilkan teks status.
     */
    public function progressPercent(): ?int
    {
        if (in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_PARTIAL, self::STATUS_FAILED], true)) {
            return 100;
        }
        if ($this->total_rows <= 0) {
            return null;
        }

        return (int) min(99, floor(($this->processed_rows / $this->total_rows) * 100));
    }

    /**
     * Estimasi sisa waktu (detik) berdasarkan laju nyata processed_rows sejak
     * started_at. Null bila belum berjalan / belum ada baris diproses.
     */
    public function etaSeconds(): ?int
    {
        if (in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_PARTIAL, self::STATUS_FAILED], true)) {
            return 0;
        }
        $total = (int) $this->total_rows;
        $processed = (int) $this->processed_rows;
        if ($total <= 0 || $processed <= 0 || $this->started_at === null) {
            return null;
        }
        $elapsed = max(1, now()->timestamp - $this->started_at->timestamp);
        $rate = $processed / $elapsed;
        if ($rate <= 0) {
            return null;
        }
        $remaining = max(0, $total - $processed);

        return (int) ceil($remaining / $rate);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_QUEUED => 'Menunggu',
            self::STATUS_PROCESSING => 'Diproses',
            self::STATUS_COMPLETED => 'Selesai',
            self::STATUS_PARTIAL => 'Selesai (ada baris gagal)',
            self::STATUS_FAILED => 'Gagal',
            default => ucfirst((string) $this->status),
        };
    }
}
