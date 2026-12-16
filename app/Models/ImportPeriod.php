<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ImportPeriod extends Model
{
    protected $fillable = ['shop_id', 'period_start', 'period_end', 'label', 'year', 'month'];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'year' => 'integer',
        'month' => 'integer',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function files(): HasMany
    {
        return $this->hasMany(ImportFile::class);
    }
}
