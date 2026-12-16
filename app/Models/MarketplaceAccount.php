<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketplaceAccount extends Model
{
    protected $fillable = ['shop_id', 'marketplace', 'account_key', 'label', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ProductMarketplaceMapping::class);
    }
}
