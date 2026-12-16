<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Status koneksi database untuk endpoint /api/health.
 *
 * Pesan dibuat ramah pengguna (tanpa kredensial) agar halaman bisa menampilkan
 * penyebab masalah: server mati, database belum dibuat, atau migrasi belum jalan.
 */
final class DatabaseStatus
{
    /**
     * @return array{ready: bool, driver: string, database: string, host: string, message: string}
     */
    public function check(): array
    {
        $connection = (string) config('database.default');
        $config = (array) config('database.connections.'.$connection, []);
        $database = (string) ($config['database'] ?? '');
        $host = (string) ($config['host'] ?? '');
        if ($host !== '' && ! empty($config['port'])) {
            $host .= ':'.$config['port'];
        }

        $status = [
            'ready' => false,
            'driver' => (string) ($config['driver'] ?? $connection),
            'database' => $database,
            'host' => $host,
            'message' => '',
        ];

        try {
            DB::connection()->getPdo();
        } catch (Throwable $exception) {
            $status['message'] = $this->connectionMessage($exception, $database);

            return $status;
        }

        try {
            $schema = DB::getSchemaBuilder();
            $hasLegacy = $schema->hasTable('uploads');
            foreach (ResultStore::REQUIRED_TABLES as $table) {
                if (! $schema->hasTable($table)) {
                    $status['message'] = $hasLegacy
                        ? 'Database '.$database.' masih memakai skema testing lama (tabel "'.$table.'" belum ada). Jalankan: php tools/setup.php (database dibangun ulang otomatis)'
                        : 'Terhubung ke database '.$database.', tetapi tabel "'.$table.'" belum ada. Jalankan: php artisan migrate';

                    return $status;
                }
            }
        } catch (QueryException $exception) {
            $status['message'] = $this->connectionMessage($exception, $database);

            return $status;
        }

        $status['ready'] = true;
        $status['message'] = $host === ''
            ? 'Terhubung ke database '.$database.'.'
            : 'Terhubung ke database '.$database.' di '.$host.'.';

        return $status;
    }

    private function connectionMessage(Throwable $exception, string $database): string
    {
        $text = $exception->getMessage();

        if (str_contains($text, 'Unknown database')) {
            return 'Database "'.$database.'" belum ada. Jalankan setup.bat (dibuat otomatis), atau buat manual di phpMyAdmin lalu jalankan: php artisan migrate';
        }

        if (str_contains($text, 'Access denied')) {
            return 'Akses database ditolak. Periksa DB_USERNAME/DB_PASSWORD di .env.';
        }

        if (str_contains($text, 'Connection refused') || str_contains($text, 'No such file or directory') || str_contains($text, "Can't connect")) {
            return 'MySQL tidak dapat dihubungi di '.$database.'. Pastikan MySQL/MariaDB di XAMPP sudah Start.';
        }

        return 'Koneksi database gagal: '.mb_substr($text, 0, 200);
    }
}
