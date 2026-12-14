<?php

declare(strict_types=1);

/**
 * Penyesuaian .env yang aman dijalankan berulang (idempoten).
 *
 * Dipakai tools/setup.php dan tools/bootstrap-app.php. Tujuannya: .env lama
 * (dari versi aplikasi sebelum ada database, atau hasil salinan .env.example
 * lama) tidak lagi memaksa DB_CONNECTION=sqlite sehingga langkah database
 * terlewat tanpa penjelasan.
 *
 * Yang TIDAK dilakukan: menimpa APP_KEY, menimpa DB_PASSWORD yang sudah diisi,
 * atau mengubah DB_HOST/PORT/USERNAME yang sudah punya nilai. Jadi konfigurasi
 * manual pengguna tetap dihormati.
 */

/**
 * @return list<string> daftar perubahan yang dilakukan (kosong = tidak ada)
 */
function env_ensure_keys(string $root): array
{
    $path = $root.'/.env';
    if (! is_file($path)) {
        return [];
    }

    $original = (string) file_get_contents($path);
    $contents = $original;
    $changes = [];

    // Nilai yang wajib benar agar aplikasi memakai MySQL test_report_marketplace.
    $wanted = [
        'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => 'test_report_marketplace',
    ];

    // Nilai yang hanya diisi bila barisnya tidak ada sama sekali.
    $defaults = [
        'DB_HOST' => '127.0.0.1',
        'DB_PORT' => '3306',
        'DB_USERNAME' => 'root',
        'DB_PASSWORD' => '',
    ];

    foreach ($wanted as $key => $value) {
        $current = env_read($contents, $key);
        if ($current === null) {
            $contents .= (str_ends_with($contents, "\n") ? '' : PHP_EOL).$key.'='.$value.PHP_EOL;
            $changes[] = $key.'='.$value;
        } elseif (! env_matches($current, $value)) {
            $contents = env_write($contents, $key, $value);
            $changes[] = $key.': '.$current.' -> '.$value;
        }
    }

    foreach ($defaults as $key => $value) {
        if (env_read($contents, $key) === null) {
            $contents .= (str_ends_with($contents, "\n") ? '' : PHP_EOL).$key.'='.$value.PHP_EOL;
            $changes[] = $key.'='.$value;
        }
    }

    if ($contents !== $original) {
        @file_put_contents($path, $contents);
    }

    return $changes;
}

/**
 * Baca nilai mentah satu kunci dari isi .env (tanpa tanda kutip).
 */
function env_read(string $contents, string $key): ?string
{
    if (preg_match('/^'.preg_quote($key, '/').'=[ \t]*(.*)$/m', $contents, $match) !== 1) {
        return null;
    }

    return env_unquote(trim($match[1]));
}

/**
 * Tulis/ganti satu kunci tanpa menyentuh baris lain.
 */
function env_write(string $contents, string $key, string $value): string
{
    $line = $key.'='.$value;
    $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

    return preg_match($pattern, $contents) === 1
        ? (string) preg_replace($pattern, $line, $contents, 1)
        : $contents.(str_ends_with($contents, "\n") ? '' : PHP_EOL).$line.PHP_EOL;
}

function env_unquote(string $value): string
{
    if (strlen($value) >= 2) {
        $first = $value[0];
        if (($first === '"' || $first === "'") && $value[strlen($value) - 1] === $first) {
            return substr($value, 1, -1);
        }
    }

    return $value;
}

function env_matches(string $current, string $wanted): bool
{
    return $wanted === '' ? true : strcasecmp($current, $wanted) === 0;
}
