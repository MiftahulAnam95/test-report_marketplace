<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SalesOrder extends Model
{
    protected $fillable = [
        'shop_id', 'marketplace_account_id', 'marketplace_order_no', 'tracking_no',
        'shipping_option', 'order_created_at', 'payment_method', 'buyer_username',
        'city', 'province', 'order_completed_at', 'status', 'subtotal', 'product_count',
        'cancelled_at', 'cancel_reason', 'cancel_status', 'failed_delivery_at', 'partition_year', 'partition_month',
        'failed_delivery_status', 'compensation_amount', 'first_import_file_id',
        'last_import_file_id', 'last_imported_at',
    ];

    protected $casts = [
        'order_created_at' => 'datetime',
        'order_completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'failed_delivery_at' => 'datetime',
        'last_imported_at' => 'datetime',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
        'subtotal' => 'decimal:2',
        'product_count' => 'decimal:2',
        'compensation_amount' => 'decimal:2',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(MarketplaceAccount::class, 'marketplace_account_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(SalesOrderEvent::class);
    }

    public function returns(): HasMany
    {
        return $this->hasMany(SalesReturn::class);
    }

    public function financial(): HasOne
    {
        return $this->hasOne(TransactionFinancial::class);
    }

    public function statusLabel(): string
    {
        return (string) config('marketplace.status_labels.'.$this->status, $this->status);
    }
}
