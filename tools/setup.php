<?php

declare(strict_types=1);

/**
 * Setup Marketplace Sales Management System di Windows / Linux / macOS.
 *
 *   php tools/setup.php
 *
 * Langkah:
 *   1. diagnosa lingkungan (PHP, ekstensi, folder tulis)
 *   2. cari Composer (PATH, lalu composer.phar lokal); unduh bila belum ada
 *   3. composer install  → vendor/autoload.php (+ package:discover opsional)
 *   4. salin .env bila belum ada, buat APP_KEY, bersihkan cache config
 *   5. buat database MySQL (test_report_marketplace) + jalankan migrate
 *
 * Tidak membutuhkan `composer` di PATH dan tidak memakai fungsi batch, jadi
 * aman dipanggil dari Command Prompt, PowerShell, Git Bash, maupun setup.bat.
 */

$root = dirname(__DIR__);
chdir($root);

const COMPOSER_PHAR_URLS = [
    'https://github.com/composer/composer/releases/download/2.8.10/composer.phar',
    'https://github.com/composer/composer/releases/download/2.8.12/composer.phar',
];

function say(string $message = ''): void
{
    echo $message.PHP_EOL;
}

function isWindows(): bool
{
    return DIRECTORY_SEPARATOR === '\\';
}

/**
 * Jalankan perintah, teruskan keluarannya ke layar, dan beri tanda berkala
 * ketika perintah itu lama tidak mengeluarkan apa pun.
 *
 * Langkah seperti "Generating optimized autoload files" bisa memakan menit di
 * Windows (antivirus memindai ribuan file). Tanpa tanda berkala, jendela
 * terlihat seperti menggantung dan pengguna menutupnya di tengah jalan.
 */
function run(string $command, int $quietSeconds = 15): int
{
    say('  $ '.$command);

    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    try {
        $process = @proc_open($command, $descriptors, $pipes);
    } catch (\Throwable) {
        $process = false;
    }

    if (! is_resource($process)) {
        // Fallback: perilaku lama bila proc_open tidak tersedia.
        passthru($command.' 2>&1', $status);

        return (int) $status;
    }

    foreach ($pipes as $pipe) {
        stream_set_blocking($pipe, false);
    }

    $started = microtime(true);
    $lastOutput = $started;
    $lastTick = 0.0;
    $exitCode = 0;

    while (true) {
        foreach ($pipes as $pipe) {
            $chunk = (string) stream_get_contents($pipe);
            if ($chunk !== '') {
                echo $chunk;
                $lastOutput = microtime(true);
            }
        }

        $status = proc_get_status($process);
        if (! $status['running']) {
            // PHP < 8.3 kadang mengembalikan -1 pada pembacaan pertama setelah
            // proses selesai; proc_close() di bawah dipakai sebagai cadangan.
            $exitCode = (int) $status['exitcode'] === -1 ? 0 : (int) $status['exitcode'];
            break;
        }

        $idle = microtime(true) - $lastOutput;
        if ($idle >= $quietSeconds && (microtime(true) - $lastTick) >= $quietSeconds) {
            $lastTick = microtime(true);
            $elapsed = (int) round(microtime(true) - $started);
            echo '  ... masih berjalan ('.$elapsed.' detik). Jangan tutup jendela ini.'.PHP_EOL;
        }

        usleep(200000);
    }

    // Baca sisa keluaran setelah proses selesai.
    foreach ($pipes as $pipe) {
        echo (string) stream_get_contents($pipe);
        fclose($pipe);
    }

    $closed = proc_close($process);
    if ($exitCode === 0 && $closed > 0) {
        $exitCode = $closed;
    }

    return $exitCode;
}

/**
 * Apakah perintah tersedia (tanpa menjalankan composer yang bisa menggantung).
 */
function commandExists(string $command): bool
{
    $finder = isWindows() ? 'where' : 'command -v';
    exec($finder.' '.escapeshellarg($command).' 2>&1', $output, $status);

    return $status === 0;
}

/**
 * Unduh file; kembalikan true bila ukurannya masuk akal untuk composer.phar.
 */
function download(string $url, string $destination, int $minBytes = 500000): bool
{
    say('  Mengunduh '.$url);
    $context = stream_context_create([
        'http' => ['timeout' => 120, 'follow_location' => 1, 'max_redirects' => 5],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]);

    $bytes = @file_get_contents($url, false, $context);
    if ($bytes === false || strlen($bytes) < $minBytes) {
        say('    gagal atau ukuran tidak wajar ('.(is_string($bytes) ? strlen($bytes) : 0).' byte)');

        return false;
    }

    if (@file_put_contents($destination, $bytes) === false) {
        say('    gagal menulis '.$destination);

        return false;
    }

    say('    tersimpan '.number_format(strlen($bytes)).' byte');

    return true;
}

/**
 * Cari cara memanggil Composer. Kembalikan null bila belum tersedia.
 */
function findComposer(string $root): ?string
{
    $php = escapeshellarg(PHP_BINARY);

    foreach (['composer', 'composer.bat', 'composer.phar'] as $candidate) {
        if (commandExists($candidate)) {
            return $candidate === 'composer.phar' ? $php.' composer.phar' : $candidate;
        }
    }

    foreach ([$root.'/composer.phar', $root.'/tools/composer.phar'] as $phar) {
        if (is_file($phar) && filesize($phar) > 500000) {
            return $php.' '.escapeshellarg($phar);
        }
    }

    return null;
}

function ensureComposer(string $root): ?string
{
    $composer = findComposer($root);
    if ($composer !== null) {
        say('  Memakai: '.$composer);

        return $composer;
    }

    say('  Composer tidak ditemukan, menyiapkan tools/composer.phar ...');
    if (! is_dir($root.'/tools') && ! mkdir($root.'/tools', 0775, true) && ! is_dir($root.'/tools')) {
        say('  GAGAL membuat folder tools/.');

        return null;
    }

    $target = $root.'/tools/composer.phar';

    // Cara resmi: installer dijalankan PHP (menghasilkan phar terverifikasi).
    $installer = $root.'/tools/composer-setup.php';
    if (download('https://getcomposer.org/installer', $installer, 1024)) {
        run(escapeshellarg(PHP_BINARY).' '.escapeshellarg($installer)
            .' --quiet --install-dir='.escapeshellarg($root.'/tools').' --filename=composer.phar');
        @unlink($installer);
    } else {
        say('  getcomposer.org tidak terjangkau, memakai mirror GitHub.');
    }

    if (! is_file($target) || filesize($target) < 500000) {
        foreach (COMPOSER_PHAR_URLS as $url) {
            if (download($url, $target)) {
                break;
            }
        }
    }

    if (! is_file($target) || filesize($target) < 500000) {
        return null;
    }

    $composer = escapeshellarg(PHP_BINARY).' '.escapeshellarg($target);
    say('  Composer siap: tools/composer.phar');

    return $composer;
}

// ---------------------------------------------------------------------------
// Bila di-include untuk pengujian (SETUP_NO_RUN), hanya fungsi di atas yang
// dimuat; alur utama di bawah tidak dijalankan.
if (defined('SETUP_NO_RUN')) {
    return;
}

say('=== Setup Marketplace Sales Management System (Laravel 12) ===');
say('    Folder: '.$root);
say();

say('[1/5] Diagnosa lingkungan');
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg($root.'/tools/check-env.php'), $checkStatus);
if ((int) $checkStatus !== 0) {
    say();
    say('Diagnosa menemukan masalah wajib. Perbaiki dulu, lalu jalankan lagi.');

    exit(1);
}

say();
say('[2/5] Menyiapkan Composer');
$composer = ensureComposer($root);
if ($composer === null) {
    say('  GAGAL mendapatkan Composer.');
    say('  Unduh manual dari https://getcomposer.org/download/ atau');
    say('  https://github.com/composer/composer/releases');
    say('  simpan sebagai tools/composer.phar lalu jalankan perintah ini lagi.');

    exit(1);
}

$php = escapeshellarg(PHP_BINARY);

say();
say('[3/5] composer install');
say('  Composer akan menulis baris "Generating autoload files" (tanpa "optimized")');
say('  karena classmap optimal dimatikan di composer.json — langkah itu yang membuat');
say('  proses menggantung di Windows. Bila satu langkah diam lebih dari 15 detik,');
say('  muncul tanda "masih berjalan". Jangan tutup jendela ini.');
if (run($composer.' install --no-interaction --no-scripts --no-ansi') !== 0) {
    say('  GAGAL: composer install tidak selesai.');
    say('  Bila pesan menyebut ekstensi (ext-zip, ext-gd, dst), aktifkan di php.ini.');
    say('  Bila berhenti pada classmap/autoload, coba tanpa optimasi:');
    say('    '.$composer.' install --no-interaction --no-scripts --no-ansi --no-autoloader');
    say('    '.$composer.' dump-autoload --no-scripts --no-ansi');

    exit(1);
}

if (! is_file($root.'/vendor/autoload.php')) {
    say('  GAGAL: vendor/autoload.php tidak terbentuk.');

    exit(1);
}
say('  vendor/autoload.php tersedia.');

// package:discover hanya mengisi cache manifest paket. Laravel membangunnya
// ulang saat runtime bila file cache tidak ada, jadi kegagalan di sini tidak
// menghalangi aplikasi berjalan.
say('  Menjalankan artisan package:discover (opsional) ...');
$discoverStatus = run($php.' artisan package:discover --ansi');
if ($discoverStatus !== 0) {
    say('  Catatan: package:discover tidak selesai (kode '.$discoverStatus.').');
    say('  Tidak fatal — Laravel akan membuat manifest paket saat pertama dijalankan.');
    @unlink($root.'/bootstrap/cache/packages.php');
    @unlink($root.'/bootstrap/cache/services.php');
}

say();
say('[4/5] .env dan APP_KEY');
if (! is_file($root.'/.env')) {
    if (@copy($root.'/.env.example', $root.'/.env')) {
        say('  .env dibuat dari .env.example');
    } else {
        say('  GAGAL menyalin .env.example ke .env');

        exit(1);
    }
} else {
    say('  .env sudah ada, dibiarkan.');
}

// .env lama dari versi sebelum ada database memakai DB_CONNECTION=sqlite,
// sehingga langkah database dilewati tanpa penjelasan. Perbaiki di sini.
require_once $root.'/tools/lib/env.php';
$envChanges = env_ensure_keys($root);
if ($envChanges === []) {
    say('  Konfigurasi database di .env sudah benar (mysql / test_report_marketplace).');
} else {
    say('  .env disesuaikan untuk MySQL:');
    foreach ($envChanges as $change) {
        say('    - '.$change);
    }
    say('  DB_PASSWORD tidak diubah; isi manual bila user MySQL punya password.');
}

if (run($php.' artisan key:generate --ansi') !== 0) {
    say('  GAGAL membuat APP_KEY. Coba manual: '.$php.' artisan key:generate --show');

    exit(1);
}
run($php.' artisan config:clear --ansi');

// ---------------------------------------------------------------------------
// Database: pastikan database ada, lalu jalankan migrasi.
require_once $root.'/tools/lib/db.php';
$dbConfig = db_config($root);

say();
say('[5/5] Database '.$dbConfig['database'].' ('.$dbConfig['connection'].' di '.$dbConfig['host'].':'.$dbConfig['port'].')');

if (! db_uses_mysql($dbConfig)) {
    say('  DB_CONNECTION='.$dbConfig['connection'].' — langkah pembuatan database dilewati.');
} else {
    $ensure = db_ensure($dbConfig);
    say('  '.$ensure['message']);
    if (! $ensure['ok']) {
        say();
        say('Setup selesai tanpa database. Aplikasi tetap bisa dibuka, tetapi riwayat');
        say('import tidak tersimpan. Setelah MySQL hidup, jalankan ulang:');
        say('  '.$php.' tools/setup.php');
        $dbFailed = true;
    }
}

if (! isset($dbFailed)) {
    // Skema versi lama (tabel "uploads"/"upload_*") tidak kompatibel dengan
    // skema baru (13 tabel domain + pendukung). Database versi lama hanya
    // berisi data uji, jadi dibangun ulang; database baru cukup `migrate`.
    $state = db_schema_state($dbConfig);
    if ($state === 'legacy') {
        say('  Skema versi lama terdeteksi (tabel uploads/upload_*).');
        say('  Database dibangun ulang ke skema Marketplace Sales Management ...');
        $migrateStatus = run($php.' artisan migrate:fresh --force --ansi');
    } else {
        $migrateStatus = run($php.' artisan migrate --force --ansi');
    }
    $schemaNote = 'Tabel import_files, import_jobs, import_staging_rows, import_errors, sales_orders, sales_order_items, sales_order_events, sales_returns, sales_return_items, product_marketplace_mappings, shops, marketplace_accounts, import_periods + pendukung siap.';

    if ($migrateStatus !== 0) {
        say('  GAGAL: migrate tidak selesai. Coba manual: '.$php.' artisan migrate');
    } else {
        say('  '.$schemaNote);
    }

    // Toko + akun marketplace dari config (idempoten, updateOrCreate — tidak
    // menyentuh tabel lain) agar pilihan Toko di form Upload langsung terisi
    // tanpa langkah manual, termasuk saat setup dijalankan ulang.
    if ($migrateStatus === 0) {
        if (run($php.' artisan db:seed --class=ShopMarketplaceSeeder --force --ansi') === 0) {
            say('  Toko & akun marketplace (Bertamed, Siamed) dibuat dari config.');
        } else {
            say('  Catatan: seeder toko gagal; jalankan manual: '.$php.' artisan db:seed --class=ShopMarketplaceSeeder --force');
        }
    }
}

say();
say('Data awal toko & akun marketplace sudah diisi otomatis di atas.');
say('Akun pengguna contoh (untuk pemetaan role saat SSO aktif) bersifat opsional:');
say('  '.$php.' artisan db:seed --class=UserSeeder --force');
say('Selesai. Jalankan:  '.$php.' serve.php   (atau '.$php.' artisan serve)');
say('lalu buka http://127.0.0.1:8000');
say();
say('Import berjalan lewat antrean. QUEUE_CONNECTION=database butuh worker:');
say('  '.$php.' artisan import:work        (3 worker paralel, Ctrl+C untuk berhenti)');
say('serve.php menjalankan worker ini otomatis di jendela terpisah.');
say();
say('Untuk mengizinkan upload 100 MB, sesuaikan php.ini lalu restart web server:');
say('  upload_max_filesize = 100M');
say('  post_max_size = 110M');
say('  max_execution_time = 600');
say('  memory_limit = 512M');

$iniPath = php_ini_loaded_file();
if (is_string($iniPath) && $iniPath !== '') {
    say('  File php.ini yang dipakai: '.$iniPath);
}
say();
say('Cek cepat kapan saja:  '.$php.' tools/check-env.php');

// Kode keluar 2 = aplikasi siap tetapi database belum (mis. MySQL belum
// di-Start). serve.php membedakannya: kode 1 menghentikan server, kode 2 tidak,
// karena halaman tetap bisa dibuka dan menampilkan status database.
if (isset($dbFailed)) {
    exit(2);
}
