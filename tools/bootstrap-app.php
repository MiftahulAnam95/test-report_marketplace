<?php

declare(strict_types=1);

/**
 * Siapkan aplikasi agar bisa langsung dipakai (tanpa Composer):
 *   - buat .env dari .env.example bila belum ada
 *   - isi APP_KEY bila masih kosong
 *   - buat folder storage/bootstrap yang diperlukan
 *   - bersihkan cache config/route/view bila ada vendor/ (opsional)
 *
 * Dipakai otomatis oleh `php artisan serve` lewat serve.php / serve.bat,
 * dan bisa dijalankan manual:  php tools/bootstrap-app.php
 *
 * Keluar 0 bila aplikasi siap, 1 bila ada prasyarat yang belum terpenuhi.
 */

$root = dirname(__DIR__);

function say(string $message = ''): void
{
    echo $message.PHP_EOL;
}

function fail(string $message): void
{
    say('GAGAL: '.$message);
}

if (! is_file($root.'/.env.example')) {
    fail('.env.example tidak ditemukan. Pastikan Anda berada di folder proyek hasil clone.');
    exit(1);
}

// 1. .env -------------------------------------------------------------------
$created = false;
if (! is_file($root.'/.env')) {
    if (! @copy($root.'/.env.example', $root.'/.env')) {
        fail('tidak bisa menyalin .env.example menjadi .env (periksa izin folder).');
        exit(1);
    }
    $created = true;
    say('  .env dibuat dari .env.example');
}

// 2. APP_KEY ----------------------------------------------------------------
$contents = (string) file_get_contents($root.'/.env');
// [ \t] (bukan \s) supaya baris baru tidak ikut tertelan: "APP_KEY=" kosong
// harus dianggap belum ada, bukan mengambil nilai baris berikutnya.
$hasKey = preg_match('/^APP_KEY=[ \t]*(\S.*)$/m', $contents, $match) === 1
    && trim($match[1]) !== ''
    && trim($match[1]) !== '""';

if (! $hasKey) {
    // APP_KEY harus base64 dari 32 byte acak agar cocok dengan cipher AES-256-CBC.
    $key = 'base64:'.base64_encode(random_bytes(32));
    if (preg_match('/^APP_KEY=.*$/m', $contents) === 1) {
        $contents = (string) preg_replace('/^APP_KEY=.*$/m', 'APP_KEY='.$key, $contents, 1);
    } else {
        $contents = rtrim($contents, "\n").PHP_EOL.'APP_KEY='.$key.PHP_EOL;
    }

    if (@file_put_contents($root.'/.env', $contents) === false) {
        fail('tidak bisa menulis APP_KEY ke .env (periksa izin file).');
        exit(1);
    }
    say('  APP_KEY dibuat');
} else {
    say('  APP_KEY sudah ada');
}

// 3. Konfigurasi database ---------------------------------------------------
// .env lama (sebelum fitur database) bisa masih sqlite; samakan agar handle
// /api/health dan serve.php tidak melaporkan database yang salah.
require_once $root.'/tools/lib/env.php';
$envChanges = env_ensure_keys($root);
if ($envChanges !== []) {
    say('  .env disesuaikan: '.implode(', ', $envChanges));
}

// 4. Folder yang wajib ada --------------------------------------------------
$directories = [
    'storage/app/uploads',
    'storage/app/results',
    'storage/framework/cache/data',
    'storage/framework/sessions',
    'storage/framework/views',
    'storage/logs',
    'bootstrap/cache',
];

foreach ($directories as $directory) {
    $path = $root.'/'.$directory;
    if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
        fail('tidak bisa membuat folder '.$directory);
        exit(1);
    }
    if (! is_writable($path)) {
        fail('folder '.$directory.' tidak bisa ditulis proses PHP.');
        exit(1);
    }
}
say('  folder storage/ dan bootstrap/cache/ siap');

// 5. Cache lama (hanya bila vendor/ sudah ada) ------------------------------
if (is_file($root.'/vendor/autoload.php')) {
    foreach (['bootstrap/cache/config.php', 'bootstrap/cache/routes-v7.php', 'bootstrap/cache/packages.php', 'bootstrap/cache/services.php'] as $stale) {
        if (is_file($root.'/'.$stale)) {
            @unlink($root.'/'.$stale);
            say('  cache lama dihapus: '.$stale);
        }
    }
}

if ($created) {
    say('  (file .env tidak dilacak git; aman berbeda per mesin)');
}

exit(0);
