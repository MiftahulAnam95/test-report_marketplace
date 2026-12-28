<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ArchiveYearRun extends Model
{
    protected $table = 'archive_year_runs';

    protected $fillable = [
        'year', 'status', 'counts', 'checksums', 'message',
        'started_at', 'finished_at',
    ];

    protected $casts = [
        'year' => 'integer',
        'counts' => 'array',
        'checksums' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
