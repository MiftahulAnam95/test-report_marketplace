<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransactionFinancial extends Model
{
    protected $fillable = [
        'sales_order_id', 'sales_amount', 'discount_amount', 'cancelled_amount',
        'refund_amount', 'marketplace_fee', 'admin_fee', 'compensation_amount',
        'net_amount', 'tax_base', 'tax_payable', 'tax_configuration_id', 'source', 'partition_year', 'partition_month',
    ];

    protected $casts = [
        'sales_amount' => 'decimal:2', 'discount_amount' => 'decimal:2',
        'cancelled_amount' => 'decimal:2', 'refund_amount' => 'decimal:2',
        'marketplace_fee' => 'decimal:2', 'admin_fee' => 'decimal:2',
        'compensation_amount' => 'decimal:2', 'net_amount' => 'decimal:2',
        'tax_base' => 'decimal:2', 'tax_payable' => 'decimal:2',
        'partition_year' => 'integer', 'partition_month' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }
}
