<?php

namespace Tests;

use App\Models\MarketplaceAccount;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

abstract class TestCase extends BaseTestCase
{
    /** Output console tidak dimock agar migrate bisa menulis ke output asli. */
    public $mockConsoleOutput = false;

    protected function setUp(): void
    {
        parent::setUp();

        // Skema dari database/migrations dibuat ulang untuk database tes
        // (SQLite in-memory sesuai phpunit.xml, jadi tidak menyentuh MySQL).
        $this->app->make(Kernel::class)->call('migrate:fresh', ['--force' => true]);

        // File upload tes tidak boleh menyentuh storage/app milik aplikasi.
        Storage::fake('local');
    }

    /**
     * Jalankan antrean database sampai habis tanpa memanggil perintah console
     * (queue:work memeriksa lebar terminal lewat shell, tidak tersedia di semua
     * lingkungan uji). Menunggu job ber-delay (FinalizeImport) menjadi tersedia.
     */
    protected function runQueue(string $connection = 'database', string $queue = 'default'): void
    {
        $worker = $this->app->make('queue.worker');
        $options = new \Illuminate\Queue\WorkerOptions(
            name: 'test', backoff: 0, memory: 512, timeout: 1800, sleep: 0,
            maxTries: 3, force: true, stopWhenEmpty: true,
        );
        $guard = 0;
        while ($guard++ < 300) {
            $jobs = \Illuminate\Support\Facades\DB::table((string) config('queue.connections.database.table', 'jobs'));
            $pending = (clone $jobs)->whereNull('reserved_at')->count();
            $reserved = (clone $jobs)->whereNotNull('reserved_at')->count();
            if ($pending === 0 && $reserved === 0) {
                return;
            }
            if ($pending > 0) {
                $next = (int) ((clone $jobs)->whereNull('reserved_at')->min('available_at') ?? 0);
                if ($next > time()) {
                    sleep(min(6, max(1, $next - time())));
                }
            }
            $worker->runNextJob($connection, $queue, $options);
        }
    }

    /**
     * Salin file upload dengan byte identik tetapi nama berbeda.
     * Dipakai untuk menguji validasi duplikat SHA-256 (membuat ulang XLSX
     * yang sama akan menghasilkan byte berbeda karena timestamp di docProps).
     */
    protected function copyUpload(UploadedFile $source, string $newName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt_copy_').'.'.$source->getClientOriginalExtension();
        copy((string) $source->getRealPath(), $path);

        return new UploadedFile($path, $newName, $source->getMimeType(), null, true);
    }

    /** @return array{shop: Shop, account: MarketplaceAccount} */
    protected function seedBertamed(): array
    {
        $shop = Shop::create(['code' => 'bertamed', 'name' => 'Bertamed', 'is_active' => true]);
        $account = MarketplaceAccount::create([
            'shop_id' => $shop->id, 'marketplace' => 'shopee', 'account_key' => 'bertamed-shopee',
            'label' => 'Bertamed — Shopee', 'is_active' => true,
        ]);

        return ['shop' => $shop, 'account' => $account];
    }

    protected function makeUser(string $role, ?string $email = null, bool $active = true): User
    {
        $role ??= User::ROLE_STAFF;

        return User::create([
            'name' => ucfirst($role),
            'email' => $email ?? $role.'@example.test',
            'password' => Hash::make('rahasia123'),
            'role' => $role,
            'is_active' => $active,
        ]);
    }

    /**
     * Buat file Excel (.xlsx) nyata di temp agar bisa diunggah lewat UploadedFile.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    protected function makeXlsx(array $headers, array $rows, string $name = 'laporan.xlsx', ?string $titleRow = null): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $r = 1;
        if ($titleRow !== null) {
            $sheet->setCellValue([1, 1], $titleRow);
            $r = 2;
        }
        foreach ($headers as $c => $h) {
            $sheet->setCellValue([$c + 1, $r], $h);
        }
        $r++;
        foreach ($rows as $row) {
            foreach ($row as $c => $v) {
                $sheet->setCellValue([$c + 1, $r], $v);
            }
            $r++;
        }
        $path = tempnam(sys_get_temp_dir(), 'mkt_xlsx_').'.xlsx';
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    /**
     * Buat file CSV nyata.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, mixed>>  $rows
     */
    protected function makeCsv(array $headers, array $rows, string $name = 'laporan.csv'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt_csv_').'.csv';
        $fh = fopen($path, 'wb');
        fwrite($fh, "\xEF\xBB\xBF".implode(',', $headers)."\n");
        foreach ($rows as $row) {
            fwrite($fh, implode(',', array_map(static fn ($v) => str_contains((string) $v, ',') ? '"'.$v.'"' : (string) $v, $row))."\n");
        }
        fclose($fh);

        return new UploadedFile($path, $name, 'text/csv', null, true);
    }

    /** @return array<int, string> 15 kolom resmi Order.all */
    protected function orderAllHeaders(): array
    {
        return [
            'No. Pesanan', 'No. Resi', 'Opsi Pengiriman', 'Waktu Pesanan Dibuat', 'Metode Pembayaran',
            'Nama Produk', 'Nomor Referensi SKU', 'Nama Variasi', 'Harga Setelah Diskon', 'Jumlah',
            'Subtotal Pesanan', 'Username (Pembeli)', 'Kota/Kabupaten', 'Provinsi', 'Waktu Pesanan Selesai',
        ];
    }

    /** @return array<int, mixed> satu baris Order.all */
    protected function orderRow(string $orderNo, array $overrides = []): array
    {
        $base = [
            $orderNo, 'RESI-'.$orderNo, 'Reguler', '2026-10-01 08:15:00', 'COD',
            'Produk A', 'SKU-A', 'Merah L', '50.000', '1',
            '50.000', 'budi_s', 'Bekasi', 'Jawa Barat', '2026-10-05 10:00:00',
        ];
        foreach ($overrides as $i => $v) {
            $base[(int) $i] = $v;
        }

        return $base;
    }

    /** @return array<int, string> header file Cancel Order */
    protected function cancelHeaders(): array
    {
        return ['No. Pesanan', 'Status Pesanan', 'Alasan Pembatalan', 'Waktu Pesanan Dibuat', 'Nama Produk', 'Nama Variasi', 'Jumlah', 'Harga Setelah Diskon', 'Subtotal Pesanan'];
    }

    /** @return array<int, string> header file Failed Delivery */
    protected function failedDeliveryHeaders(): array
    {
        return ['No. Pesanan', 'Status Pesanan', 'No. Resi', 'Opsi Pengiriman', 'Waktu Pesanan Dibuat', 'Nama Produk', 'Nama Variasi', 'Jumlah', 'Jumlah Kompensasi'];
    }

    /** @return array<int, string> header file Return / Refund */
    protected function returnHeaders(): array
    {
        return [
            'No. Pengembalian', 'No. Pesanan', 'Tanggal Pesanan Dibuat', 'Nama Produk', 'Variasi',
            'Jumlah Produk Dikembalikan', 'Status Pembatalan/Pengembalian', 'Tipe Pengembalian',
            'Alasan Pengembalian', 'Total Pengembalian Dana', 'Waktu Pengembalian Dana Selesai', 'Status Pengembalian Barang',
        ];
    }
}
