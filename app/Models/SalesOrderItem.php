<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderItem extends Model
{
    protected $fillable = [
        'sales_order_id', 'source_line_key', 'product_name', 'sku', 'variation',
        'price_after_discount', 'quantity', 'subtotal', 'last_import_file_id', 'partition_year', 'partition_month',
    ];

    protected $casts = [
        'price_after_discount' => 'decimal:2',
        'quantity' => 'decimal:2',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
        'subtotal' => 'decimal:2',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }
}
