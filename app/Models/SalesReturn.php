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

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesReturnItem::class);
    }
}
