<?php

namespace App\Support;

use App\Models\ActivityLog;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Pencatat audit trail (tabel activity_logs). Kegagalan mencatat log tidak
 * boleh menggagalkan operasi utama, tetapi tetap ditulis ke file log Laravel.
 */
class ActivityLogger
{
    public static function log(string $action, ?string $description = null, ?string $subjectType = null, ?int $subjectId = null, array $meta = []): void
    {
        try {
            $user = Auth::user();
            $request = app()->runningInConsole() ? null : request();

            ActivityLog::create([
                'user_id' => $user?->id,
                'user_name' => $user?->name ?? ($meta['user_name'] ?? 'sistem'),
                'role' => $user?->role,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'description' => $description,
                'meta' => $meta === [] ? null : $meta,
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? substr((string) $request->userAgent(), 0, 250) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('activity_log_failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    public static function logFor(?int $userId, ?string $userName, string $action, ?string $description = null, ?string $subjectType = null, ?int $subjectId = null, array $meta = []): void
    {
        try {
            ActivityLog::create([
                'user_id' => $userId,
                'user_name' => $userName ?? 'sistem',
                'role' => null,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'description' => $description,
                'meta' => $meta === [] ? null : $meta,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('activity_log_failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
