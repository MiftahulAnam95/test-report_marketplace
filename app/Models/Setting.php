<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    protected $fillable = ['key', 'value', 'group'];

    /**
     * Ambil nilai setting sebagai angka bulat dalam batas aman, atau fallback
     * ke default config bila belum diatur / tidak valid.
     */
    public static function intValue(string $key, int $default, int $min, int $max): int
    {
        try {
            $raw = static::query()->where('key', $key)->value('value');
        } catch (\Throwable) {
            return $default;
        }
        if ($raw === null || ! is_numeric($raw)) {
            return $default;
        }

        return max($min, min($max, (int) $raw));
    }
}
