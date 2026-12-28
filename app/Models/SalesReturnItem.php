<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnItem extends Model
{
    protected $fillable = ['sales_return_id', 'source_line_key', 'product_name', 'variation', 'quantity', 'refund_amount', 'partition_year', 'partition_month'];

    protected $casts = [
        'quantity' => 'decimal:2',
        'refund_amount' => 'decimal:2',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
    ];

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class);
    }
}
