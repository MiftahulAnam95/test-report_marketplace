<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesOrderEvent extends Model
{
    protected $fillable = [
        'sales_order_id', 'import_file_id', 'event_type', 'source', 'old_status',
        'new_status', 'notes', 'occurred_at', 'partition_year', 'partition_month',
    ];

    protected $casts = [
        'occurred_at' => 'datetime',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function importFile(): BelongsTo
    {
        return $this->belongsTo(ImportFile::class, 'import_file_id');
    }
}
