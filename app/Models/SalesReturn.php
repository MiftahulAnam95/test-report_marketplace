<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesReturn extends Model
{
    protected $fillable = [
        'shop_id', 'marketplace_account_id', 'sales_order_id', 'marketplace_return_no',
        'marketplace_order_no', 'order_created_at', 'status', 'return_type', 'reason',
        'refund_total', 'refund_completed_at', 'item_return_status',
        'first_import_file_id', 'last_import_file_id', 'partition_year', 'partition_month',
    ];

    protected $casts = [
        'order_created_at' => 'datetime',
        'refund_completed_at' => 'datetime',
        'refund_total' => 'decimal:2',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
    ];

    /**
     * Fragmen (lowercase) nilai kolom "Status Pembatalan/Pengembalian" yang
     * berarti dana pengembalian sudah dikembalikan ke pembeli. Hanya baris
     * return dengan status ini yang dihitung sebagai refund_amount oleh
     * FinanceService dan agregat laporan (revisi Test Report poin 1).
     *
     * @var array<int, string>
     */
    public const COMPLETED_REFUND_STATUS_MATCHES = [
        'dana dikembalikan',
        'pengembalian dana berhasil',
        'pengembalian berhasil',
    ];

    /** Normalisasi teks status untuk pencocokan (lowercase, spasi tunggal). */
    public static function normalizeRefundStatus(?string $status): string
    {
        $normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim((string) $status)));

        return $normalized ?? '';
    }

    /** True bila status berarti dana pengembalian sudah selesai dikembalikan. */
    public static function isCompletedRefundStatus(?string $status): bool
    {
        $normalized = self::normalizeRefundStatus($status);
        if ($normalized === '') {
            return false;
        }
        foreach (self::COMPLETED_REFUND_STATUS_MATCHES as $match) {
            if (str_contains($normalized, $match)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kondisi SQL "status dana sudah dikembalikan" untuk satu kolom status
     * (boleh beralias, mis. "status" atau "r.status"), beserta binding-nya.
     * Dipakai agregat SUM reporting agar konsisten dengan isCompletedRefundStatus().
     *
     * @return array{0: string, 1: array<int, string>}
     */
    public static function completedRefundCondition(string $column = 'status'): array
    {
        $parts = [];
        $bindings = [];
        foreach (self::COMPLETED_REFUND_STATUS_MATCHES as $match) {
            $parts[] = "LOWER(TRIM({$column})) LIKE ?";
            $bindings[] = '%'.$match.'%';
        }

        return ['('.implode(' OR ', $parts).')', $bindings];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class);
    }
}
