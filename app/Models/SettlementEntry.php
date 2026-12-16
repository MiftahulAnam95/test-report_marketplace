<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SettlementEntry extends Model
{
    protected $fillable = [
        'shop_id', 'marketplace_account_id', 'import_file_id', 'settlement_no', 'order_no',
        'settlement_date', 'entry_type', 'amount', 'payload',
    ];

    protected $casts = ['settlement_date' => 'date', 'amount' => 'decimal:2', 'payload' => 'array'];
}
