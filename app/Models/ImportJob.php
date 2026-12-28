<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ImportJob extends Model
{
    protected $fillable = [
        'import_file_id', 'job_type', 'chunk_index', 'row_start', 'row_end', 'status',
        'attempts', 'total_rows', 'processed_rows', 'success_rows', 'failed_rows', 'new_rows', 'updated_rows', 'unchanged_rows',
        'error_message', 'started_at', 'finished_at', 'partition_year', 'partition_month',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'partition_year' => 'integer',
        'partition_month' => 'integer',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(ImportFile::class, 'import_file_id');
    }
}
