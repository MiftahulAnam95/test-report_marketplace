<?php

declare(strict_types=1);

/**
 * Jalankan server pengembangan dengan persiapan otomatis.
 *
 *   php serve.php            → http://127.0.0.1:8000
 *   php serve.php 8080       → port lain
 *
 * Langkah yang dilakukan sebelum server naik:
 *   1. cek PHP 8.2+
 *   2. pastikan vendor/ ada (kalau belum: jalankan tools/setup.php)
 *   3. pastikan .env + APP_KEY + folder storage siap (tools/bootstrap-app.php)
 *   4. pastikan database MySQL + tabel siap (buat + migrate bila perlu)
 *
 * Ini mencegah error "No application encryption key has been specified"
 * yang muncul bila `php artisan serve` dijalankan tanpa key:generate.
 */

$root = __DIR__;
chdir($root);

function say(string $message = ''): void
{
    echo $message.PHP_EOL;
}

function run(string $command): int
{
    passthru($command.' 2>&1', $status);

    return (int) $status;
}

$php = escapeshellarg(PHP_BINARY);

if (PHP_VERSION_ID < 80200) {
    say('GAGAL: PHP '.PHP_VERSION.' terlalu lama. Laravel 12 butuh PHP 8.2+.');
    exit(1);
}

if (! is_file($root.'/vendor/autoload.php')) {
    say('vendor/ belum ada. Menjalankan tools/setup.php dulu ...');
    say();
    $setupStatus = run($php.' '.escapeshellarg($root.'/tools/setup.php'));
    // Kode 2 = dependensi siap tetapi database belum; server tetap dijalankan.
    if ($setupStatus !== 0 && $setupStatus !== 2) {
        say();
        say('Setup belum berhasil, jadi server tidak dijalankan.');
        exit(1);
    }
    say();
}

say('Menyiapkan .env, APP_KEY, dan folder storage ...');
if (run($php.' '.escapeshellarg($root.'/tools/bootstrap-app.php')) !== 0) {
    say();
    say('Persiapan gagal, jadi server tidak dijalankan.');
    exit(1);
}
say();

// Database: dibuat otomatis bila belum ada, lalu migrate. Kegagalan di sini
// tidak menghentikan server — halaman menampilkan status database merah.
require_once $root.'/tools/lib/db.php';
$dbConfig = db_config($root);
if (db_uses_mysql($dbConfig)) {
    if (db_ready($dbConfig)) {
        say('Database '.$dbConfig['database'].' siap.');
    } else {
        $ensure = db_ensure($dbConfig);
        say('Database: '.$ensure['message']);
        if ($ensure['ok']) {
            if (db_schema_state($dbConfig) === 'legacy') {
                say('Skema versi testing lama terdeteksi — database dibangun ulang ...');
                run($php.' artisan migrate:fresh --force');
            } else {
                run($php.' artisan migrate --force');
            }
        } else {
            say('Server tetap dijalankan; upload akan gagal sampai database siap.');
        }
    }

    // Toko & akun marketplace dari config (idempoten, updateOrCreate). Dijalankan
    // bila tabel shops masih kosong — baik setelah migrate baru maupun database
    // lama yang sudah dimigrasi tetapi belum pernah di-seed. Tanpa ini pilihan
    // Toko di form Upload / filter kosong.
    if (db_shops_empty($dbConfig)) {
        if (run($php.' artisan db:seed --class=ShopMarketplaceSeeder --force') === 0) {
            say('Toko & akun marketplace (dari config) diisi otomatis.');
        } else {
            say('Catatan: seeder toko gagal; jalankan manual: '.$php.' artisan db:seed --class=ShopMarketplaceSeeder --force');
        }
    }
    say();
}

$port = (string) ($argv[1] ?? '8000');
if (! ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
    say('Port tidak valid: '.$port.' (pakai angka 1-65535, mis. 8080)');
    exit(1);
}

// Beri tahu lebih awal bila port sudah dipakai, agar tidak bingung melihat
// "Address already in use" dari server.
$probe = @fsockopen('127.0.0.1', (int) $port, $errorCode, $errorMessage, 0.5);
if (is_resource($probe)) {
    fclose($probe);
    say('Port '.$port.' sudah dipakai proses lain.');
    say('Coba:  php serve.php '.((int) $port + 1));
    exit(1);
}

// Worker antrean import (QUEUE_CONNECTION=database): jalankan di jendela terpisah
// bila belum ada. Bila queue=sync, worker tidak diperlukan.
require_once $root.'/tools/lib/env.php';
$queue = (string) (env_read((string) file_get_contents($root.'/.env'), 'QUEUE_CONNECTION') ?? 'sync');
if ($queue !== 'sync' && $queue !== '') {
    $workerCmd = '"'.$php.'" '.escapeshellarg($root.'/artisan').' import:work';
    if (PHP_OS_FAMILY === 'Windows') {
        // start /B menjalankan worker di latar belakang jendela yang sama.
        @pclose(@popen('start /B "" '.$workerCmd, 'r'));
    } else {
        @exec($workerCmd.' > /dev/null 2>&1 &');
    }
    say('Worker antrean import dijalankan (php artisan import:work).');
    say();
}

say('Menjalankan server di http://127.0.0.1:'.$port.'  (Ctrl+C untuk berhenti)');
say();

exit(run($php.' artisan serve --host=127.0.0.1 --port='.escapeshellarg((string) $port)));
