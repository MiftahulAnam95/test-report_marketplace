<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportStagingRow extends Model
{
    protected $fillable = ['import_file_id', 'row_number', 'chunk_index', 'status', 'fingerprint', 'line_key', 'order_no', 'raw_json', 'normalized_json', 'error_text', 'partition_year', 'partition_month'];

    protected $casts = [
        'raw_json' => 'array',
        'normalized_json' => 'array',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(ImportFile::class, 'import_file_id');
    }
}
