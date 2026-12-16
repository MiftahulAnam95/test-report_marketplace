<?php

declare(strict_types=1);

/**
 * Helper database untuk skrip setup/serve.
 *
 * Dipakai oleh tools/setup.php (membuat database + migrate) dan serve.php
 * (memastikan database siap sebelum server dijalankan). Semua koneksi memakai
 * timeout pendek agar skrip tidak menggantung ketika MySQL belum di-Start.
 */

/**
 * Baca satu nilai dari .env (tanpa memuat seluruh framework).
 */
function db_env_string(string $root, string $key, ?string $default = null): ?string
{
    $contents = is_file($root.'/.env') ? (string) file_get_contents($root.'/.env') : '';
    if ($contents !== '' && preg_match('/^'.preg_quote($key, '/').'=[ \t]*(.*)$/m', $contents, $match) === 1) {
        $value = trim($match[1]);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[0] === $value[strlen($value) - 1]) {
            $value = substr($value, 1, -1);
        }

        return $value;
    }

    return $default;
}

/**
 * @return array{connection:string,host:string,port:string,database:string,username:string,password:string}
 */
function db_config(string $root): array
{
    return [
        'connection' => (string) db_env_string($root, 'DB_CONNECTION', 'mysql'),
        'host' => (string) db_env_string($root, 'DB_HOST', '127.0.0.1'),
        'port' => (string) db_env_string($root, 'DB_PORT', '3306'),
        'database' => (string) db_env_string($root, 'DB_DATABASE', 'test_report_marketplace'),
        'username' => (string) db_env_string($root, 'DB_USERNAME', 'root'),
        'password' => (string) db_env_string($root, 'DB_PASSWORD', ''),
    ];
}

function db_uses_mysql(array $config): bool
{
    return in_array($config['connection'], ['mysql', 'mariadb'], true);
}

function db_dsn(array $config, ?string $database = null): string
{
    $dsn = 'mysql:host='.$config['host'].';port='.$config['port'];
    if ($database !== null) {
        $dsn .= ';dbname='.$database;
    }

    return $dsn;
}

/**
 * @return PDO
 *
 * @throws PDOException
 */
function db_connect(array $config, ?string $database = null): PDO
{
    // PDO::ATTR_TIMEOUT tidak didukung driver MySQL, jadi timeout koneksi
    // diatur lewat opsi koneksi agar skrip tidak menggantung saat MySQL mati.
    return new PDO(db_dsn($config, $database), $config['username'], $config['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 3,
        PDO::ATTR_PERSISTENT => false,
    ]);
}

/**
 * Buat database bila belum ada. Nama database divalidasi karena dipakai di DDL.
 *
 * @return array{ok:bool,message:string,created:bool}
 */
function db_ensure(array $config): array
{
    if (! db_uses_mysql($config)) {
        return ['ok' => true, 'message' => 'DB_CONNECTION='.$config['connection'].' (bukan MySQL), langkah ini dilewati.', 'created' => false];
    }

    if (preg_match('/^[A-Za-z0-9_]{1,64}$/', $config['database']) !== 1) {
        return ['ok' => false, 'message' => 'Nama database tidak valid: '.$config['database'].' (pakai huruf, angka, garis bawah).', 'created' => false];
    }

    try {
        $pdo = db_connect($config);
    } catch (Throwable $exception) {
        return ['ok' => false, 'message' => db_error_hint($exception, $config), 'created' => false];
    }

    try {
        $existing = $pdo->query('SHOW DATABASES LIKE '.$pdo->quote($config['database']))->fetchAll();
        if ($existing === []) {
            $pdo->exec('CREATE DATABASE `'.$config['database'].'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

            return ['ok' => true, 'message' => 'Database "'.$config['database'].'" dibuat.', 'created' => true];
        }
    } catch (Throwable $exception) {
        return ['ok' => false, 'message' => db_error_hint($exception, $config), 'created' => false];
    }

    return ['ok' => true, 'message' => 'Database "'.$config['database'].'" sudah ada.', 'created' => false];
}

/**
 * Keadaan skema database:
 *   - 'empty'   : database ada tetapi tabel aplikasi belum dimigrasi
 *   - 'legacy'  : sisa versi lama (tabel "uploads" ada, tabel baru belum)
 *   - 'current' : skema Marketplace Sales Management (13 tabel domain + pendukung)
 *   - 'unknown' : database belum ada / tidak bisa dihubungi
 */
function db_schema_state(array $config): string
{
    try {
        $pdo = db_connect($config, $config['database']);
    } catch (Throwable) {
        return 'unknown';
    }

    try {
        $check = static function (string $table) use ($pdo): bool {
            $found = $pdo->query('SHOW TABLES LIKE '.$pdo->quote($table))->fetchAll();

            return $found !== [];
        };

        if (! $check('import_files')) {
            return $check('uploads') ? 'legacy' : 'empty';
        }

        foreach (['sales_orders', 'sales_order_items', 'sales_returns', 'product_marketplace_mappings', 'jobs'] as $table) {
            if (! $check($table)) {
                return 'empty';
            }
        }

        return 'current';
    } catch (Throwable) {
        return 'unknown';
    }
}

/**
 * Sudah terhubung ke database dan skema Marketplace Sales Management tersedia.
 */
function db_ready(array $config): bool
{
    try {
        $pdo = db_connect($config, $config['database']);
        $pdo->query('SELECT 1 FROM sales_orders LIMIT 1');

        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Tabel `shops` terhubung tetapi belum berisi data (seeder belum pernah jalan).
 * Dipakai serve.php agar toko & akun marketplace dari config diisi otomatis.
 * Tidak pernah melempar exception.
 */
function db_shops_empty(array $config): bool
{
    try {
        $pdo = db_connect($config, $config['database']);

        return (int) $pdo->query('SELECT COUNT(*) FROM shops')->fetchColumn() === 0;
    } catch (Throwable) {
        return false;
    }
}

/**
 * Ringkasan satu baris untuk diagnosa (check-env/setup).
 *
 * Tidak pernah melempar exception: server MySQL yang belum di-Start adalah
 * kondisi normal pada mesin pengguna, bukan kegagalan skrip.
 *
 * @return array{label: string, ok: bool}
 */
function db_check(array $config): array
{
    if (! db_uses_mysql($config)) {
        return ['label' => 'DB_CONNECTION='.$config['connection'].' (langkah MySQL dilewati)', 'ok' => true];
    }

    try {
        db_connect($config, $config['database']);

        return ['label' => 'terhubung, database "'.$config['database'].'" ada', 'ok' => true];
    } catch (Throwable $exception) {
        try {
            db_connect($config);

            return ['label' => 'database "'.$config['database'].'" belum ada (dibuat otomatis oleh setup)', 'ok' => true];
        } catch (Throwable) {
            return ['label' => db_error_hint($exception, $config), 'ok' => false];
        }
    }
}

/**
 * Pesan bantuan tanpa membocorkan kredensial.
 */
function db_error_hint(Throwable $exception, array $config): string
{
    $text = $exception->getMessage();
    $target = $config['host'].':'.$config['port'];

    if (str_contains($text, 'Unknown database')) {
        return 'Database "'.$config['database'].'" belum ada dan tidak bisa dibuat (akun tidak punya izin CREATE DATABASE). Buat manual di phpMyAdmin lalu jalankan: php artisan migrate';
    }
    if (str_contains($text, 'Access denied')) {
        return 'Akses ditolak untuk user "'.$config['username'].'". Periksa DB_USERNAME/DB_PASSWORD di .env.';
    }
    if (str_contains($text, 'Connection refused') || str_contains($text, "Can't connect") || str_contains($text, 'No such file')) {
        return 'MySQL tidak dapat dihubungi di '.$target.'. Start MySQL/MariaDB (XAMPP Control Panel → Start) lalu ulangi.';
    }

    return 'Koneksi database gagal: '.mb_substr($text, 0, 200);
}
