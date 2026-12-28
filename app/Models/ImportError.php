<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportError extends Model
{
    public $timestamps = false;

    protected $fillable = ['import_file_id', 'row_number', 'column_name', 'severity', 'error_code', 'message', 'raw_value', 'created_at', 'partition_year', 'partition_month'];

    protected $casts = [
        'created_at' => 'datetime',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(ImportFile::class, 'import_file_id');
    }
}
