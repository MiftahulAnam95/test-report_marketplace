<?php

declare(strict_types=1);

/**
 * Pemeriksaan lingkungan sebelum `composer install` (dipakai setup.bat).
 *
 * Tidak butuh Composer: hanya PHP. Keluar dengan kode 1 bila ada masalah
 * yang membuat Laravel 12 / PhpSpreadsheet tidak bisa berjalan.
 */

$root = dirname(__DIR__);

function line(string $label, string $value, bool $ok = true): void
{
    printf("  %-28s %s%s\n", $label, $ok ? '' : '[!!] ', $value);
}

/** Ubah nilai php.ini seperti "128M"/"1G"/"512K" menjadi byte. */
function ini_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '' || $value === '-1') {
        return PHP_INT_MAX;
    }

    $number = (int) $value;
    $unit = strtolower(substr($value, -1));

    return match ($unit) {
        'g' => $number * 1024 * 1024 * 1024,
        'm' => $number * 1024 * 1024,
        'k' => $number * 1024,
        default => $number,
    };
}

echo "=== Diagnosa lingkungan Upload Center ===\n";
line('PHP', PHP_VERSION.' ('.PHP_BINARY.')', PHP_VERSION_ID >= 80200);

$required = [
    'openssl', 'mbstring', 'tokenizer', 'ctype', 'fileinfo', 'json', 'dom', 'xml', 'xmlwriter',
    'zip', 'gd', 'simplexml', 'xmlreader', 'iconv', 'zlib', 'session', 'filter',
];
$missing = array_values(array_filter($required, static fn (string $e): bool => ! extension_loaded($e)));

line('Ekstensi wajib', $missing === [] ? 'semua tersedia' : 'HILANG: '.implode(', ', $missing), $missing === []);
line('php.ini', (string) php_ini_loaded_file());
line('upload_max_filesize', (string) ini_get('upload_max_filesize'));
line('post_max_size', (string) ini_get('post_max_size'));
line('memory_limit', (string) ini_get('memory_limit'));
line('Zona waktu', date_default_timezone_get());

$vendorAutoload = $root.'/vendor/autoload.php';
line('vendor/autoload.php', is_file($vendorAutoload) ? 'ADA' : 'BELUM ADA (perlu composer install)', is_file($vendorAutoload));

$env = $root.'/.env';
line('.env', is_file($env) ? 'ADA' : 'belum ada (setup akan menyalin dari .env.example)', is_file($env));

$composerPhar = $root.'/composer.phar';
$toolsPhar = $root.'/tools/composer.phar';
$pharPath = is_file($composerPhar) ? $composerPhar : (is_file($toolsPhar) ? $toolsPhar : null);
line('composer.phar lokal', $pharPath !== null ? $pharPath : 'belum ada');

foreach (['storage/app/uploads', 'storage/app/results', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'storage/logs', 'bootstrap/cache'] as $dir) {
    $path = $root.'/'.$dir;
    $writable = is_dir($path) && is_writable($path);
    line($dir, $writable ? 'writable' : 'TIDAK WRITABLE', $writable);
}

$problems = [];
if (PHP_VERSION_ID < 80200) {
    $problems[] = 'PHP minimal 8.2 (sekarang '.PHP_VERSION.'). Perbarui XAMPP atau aktifkan PHP 8.2+.';
}
if ($missing !== []) {
    $problems[] = 'Aktifkan ekstensi di php.ini: '.implode(', ', $missing).' (hapus tanda ; di awal baris).';
}
$advice = [];
if (ini_bytes((string) ini_get('upload_max_filesize')) < 100 * 1024 * 1024) {
    $advice[] = 'upload_max_filesize sekarang '.ini_get('upload_max_filesize').', disarankan 100M.';
}
if (ini_bytes((string) ini_get('post_max_size')) < 100 * 1024 * 1024) {
    $advice[] = 'post_max_size sekarang '.ini_get('post_max_size').', disarankan 110M.';
}

if ($problems !== []) {
    echo "\n=== Perlu diperbaiki (wajib) ===\n";
    foreach ($problems as $i => $problem) {
        echo '  '.($i + 1).'. '.$problem."\n";
    }
}

if ($advice !== []) {
    echo "\n=== Saran (tidak menghalangi) ===\n";
    foreach ($advice as $i => $note) {
        echo '  '.($i + 1).'. '.$note."\n";
    }
}

$fatal = PHP_VERSION_ID < 80200 || $missing !== [];
echo "\n=== Hasil: ".($fatal ? 'GAGAL (perbaiki poin di atas)' : 'SIAP')." ===\n";

exit($fatal ? 1 : 0);
