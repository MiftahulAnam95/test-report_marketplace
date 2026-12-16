<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductMarketplaceMapping extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'marketplace_account_id', 'product_key', 'product_name', 'sku', 'variation',
        'website_product_id', 'website_product_label', 'status', 'notes', 'mapped_by', 'mapped_at',
    ];

    protected $casts = ['mapped_at' => 'datetime'];

    public function account(): BelongsTo
    {
        return $this->belongsTo(MarketplaceAccount::class, 'marketplace_account_id');
    }

    public function mapper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mapped_by');
    }
}
