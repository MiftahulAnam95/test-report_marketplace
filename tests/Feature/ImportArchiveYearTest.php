<?php

namespace Tests\Feature;

use App\Models\ArchiveYearRun;
use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesReturn;
use App\Models\TransactionFinancial;
use App\Models\User;
use App\Services\Archive\ArchiveYearService;
use App\Services\Import\ImportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportArchiveYearTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'arsip@example.test');
    }

    private function store(UploadedFile $upload, string $fileType): ImportFile
    {
        return app(ImportService::class)->store($upload, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => $fileType,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);
    }

    /**
     * Dua pesanan: A1 dibuat 1 Oct 2026, A2 dibuat 15 Nov 2026 (tetap dalam
     * file periode Oct). Satu return untuk A1.
     */
    private function uploadOct2026(): ImportFile
    {
        $orderFile = $this->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('A1'),
            $this->orderRow('A2', [3 => '2026-11-15 09:00:00', 14 => '2026-11-20 10:00:00', 11 => 'siti_r']),
        ], 'Order.all.xlsx'), 'order_all');

        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Barang rusak', '25.000', '2026-11-02 10:00:00', 'Diterima'],
        ], 'return.xlsx'), 'return');

        return $orderFile;
    }

    public function test_partition_terisi_dari_import_nyata(): void
    {
        $orderFile = $this->uploadOct2026();

        $a1 = SalesOrder::where('marketplace_order_no', 'A1')->firstOrFail();
        $a2 = SalesOrder::where('marketplace_order_no', 'A2')->firstOrFail();

        // Partition pesanan mengikuti Waktu Pesanan Dibuat, bukan periode file.
        $this->assertSame(2026, $a1->partition_year);
        $this->assertSame(10, $a1->partition_month);
        $this->assertSame(2026, $a2->partition_year);
        $this->assertSame(11, $a2->partition_month);

        // Item & keuangan mengikuti pesanan induknya.
        $this->assertSame(2026, (int) DB::table('sales_order_items')->where('sales_order_id', $a1->id)->value('partition_year'));
        $this->assertSame(10, (int) DB::table('sales_order_items')->where('sales_order_id', $a1->id)->value('partition_month'));
        $fin1 = TransactionFinancial::where('sales_order_id', $a1->id)->firstOrFail();
        $fin2 = TransactionFinancial::where('sales_order_id', $a2->id)->firstOrFail();
        $this->assertSame([2026, 10], [$fin1->partition_year, $fin1->partition_month]);
        $this->assertSame([2026, 11], [$fin2->partition_year, $fin2->partition_month]);

        // Return mengikuti Tanggal Pesanan Dibuat pada baris return.
        $return = SalesReturn::where('marketplace_return_no', 'RET-1')->firstOrFail();
        $this->assertSame([2026, 10], [$return->partition_year, $return->partition_month]);
        $this->assertSame(2026, (int) DB::table('sales_return_items')->where('sales_return_id', $return->id)->value('partition_year'));

        // Event selalu punya partition bulan kejadian.
        $this->assertSame(0, DB::table('sales_order_events')->whereNull('partition_year')->count());

        // Staging & job import mengikuti periode file.
        $this->assertSame(0, DB::table('import_staging_rows')->where('import_file_id', $orderFile->id)->whereNull('partition_year')->count());
        $this->assertSame(2026, (int) DB::table('import_staging_rows')->where('import_file_id', $orderFile->id)->value('partition_year'));
        $this->assertSame(2026, (int) DB::table('import_jobs')->where('import_file_id', $orderFile->id)->value('partition_year'));
    }

    public function test_archive_year_menyalin_snapshot_dan_idempotent(): void
    {
        $this->uploadOct2026();

        // Satu baris cancel untuk pesanan tak dikenal → import_errors periode Oct.
        $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['ZZ9', 'Batal', 'Stok habis', '2026-10-09 08:00:00', 'Produk Z', '', '1', '10.000', '10.000'],
        ], 'Cancel.xlsx'), 'cancel');
        $this->assertSame(2026, (int) DB::table('import_errors')->value('partition_year'));

        $service = app(ArchiveYearService::class);
        $first = $service->run(2026);

        $this->assertSame(2, $first['counts']['sales_orders']);
        $this->assertSame(1, $first['counts']['sales_returns']);
        $this->assertSame(1, $first['counts']['import_errors']);
        $this->assertSame(3, $first['counts']['import_files']); // order_all + return + cancel (periode 2026)
        $this->assertNotEmpty($first['checksums']['sales_orders']);

        $this->assertSame(2, DB::table('sales_orders_archive')->where('archive_year', 2026)->count());
        $this->assertDatabaseHas('sales_orders_archive', ['archive_year' => 2026, 'marketplace_order_no' => 'A1', 'partition_month' => 10]);
        $this->assertDatabaseHas('sales_orders_archive', ['archive_year' => 2026, 'marketplace_order_no' => 'A2', 'partition_month' => 11]);
        $this->assertSame(1, DB::table('sales_returns_archive')->where('archive_year', 2026)->count());
        $this->assertSame(1, DB::table('import_errors_archive')->where('archive_year', 2026)->count());

        // Database panas tidak dihapus oleh arsip.
        $this->assertSame(2, SalesOrder::count());
        $this->assertSame(1, SalesReturn::count());

        // File periode 2026 terverifikasi terarsip.
        $this->assertSame(3, ImportFile::where('period_year', 2026)->whereNotNull('archived_at')->count());

        $run = ArchiveYearRun::where('year', 2026)->latest()->firstOrFail();
        $this->assertSame('completed', $run->status);
        $this->assertSame(2, $run->counts['sales_orders']);

        // Run kedua: tidak ada duplikat, count & checksum identik.
        $second = $service->run(2026);
        $this->assertSame($first['counts'], $second['counts']);
        $this->assertSame($first['checksums'], $second['checksums']);
        $this->assertSame(2, DB::table('sales_orders_archive')->where('archive_year', 2026)->count());
        $this->assertSame(3, DB::table('import_files_archive')->where('archive_year', 2026)->count());
    }

    public function test_return_lintas_tahun_tetap_di_tahun_pesanan(): void
    {
        // Pesanan Desember 2025 yang diimpor lewat file periode Oct 2026;
        // return-nya selesai 5 Jan 2026, tapi partition tetap Dec 2025
        // karena mengikuti Tanggal Pesanan Dibuat.
        $this->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('B1', [3 => '2025-12-20 08:15:00', 14 => '2025-12-25 10:00:00']),
        ], 'Order.all-lama.xlsx'), 'order_all');
        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-X', 'B1', '2025-12-20 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Rusak', '40.000', '2026-01-05 10:00:00', 'Diterima'],
        ], 'return-lama.xlsx'), 'return');

        $order = SalesOrder::where('marketplace_order_no', 'B1')->firstOrFail();
        $this->assertSame([2025, 12], [$order->partition_year, $order->partition_month]);
        $return = SalesReturn::where('marketplace_return_no', 'RET-X')->firstOrFail();
        $this->assertSame([2025, 12], [$return->partition_year, $return->partition_month]);

        $service = app(ArchiveYearService::class);

        $r2026 = $service->run(2026);
        $this->assertSame(0, $r2026['counts']['sales_orders']);
        $this->assertSame(0, $r2026['counts']['sales_returns']);

        $r2025 = $service->run(2025);
        $this->assertSame(1, $r2025['counts']['sales_orders']);
        $this->assertSame(1, $r2025['counts']['sales_returns']);
        $this->assertDatabaseHas('sales_orders_archive', ['archive_year' => 2025, 'marketplace_order_no' => 'B1']);
        $this->assertDatabaseHas('sales_returns_archive', ['archive_year' => 2025, 'marketplace_return_no' => 'RET-X']);
    }

    public function test_archive_tetap_benar_untuk_baris_lama_tanpa_partition(): void
    {
        $this->uploadOct2026();

        // Simulasi data sebelum Fase 2: partition belum terisi sama sekali.
        foreach (['sales_orders', 'sales_order_items', 'sales_returns', 'sales_return_items', 'transaction_financials'] as $table) {
            DB::table($table)->update(['partition_year' => null, 'partition_month' => null]);
        }

        $result = app(ArchiveYearService::class)->run(2026);

        $this->assertSame(2, $result['counts']['sales_orders']);
        $this->assertSame(1, $result['counts']['sales_returns']);
        $this->assertDatabaseHas('sales_orders_archive', ['archive_year' => 2026, 'marketplace_order_no' => 'A1', 'partition_year' => 2026, 'partition_month' => 10]);
        $this->assertDatabaseHas('sales_orders_archive', ['archive_year' => 2026, 'marketplace_order_no' => 'A2', 'partition_year' => 2026, 'partition_month' => 11]);
        $this->assertDatabaseHas('sales_returns_archive', ['archive_year' => 2026, 'marketplace_return_no' => 'RET-1', 'partition_year' => 2026, 'partition_month' => 10]);
        $this->assertSame(2, DB::table('transaction_financials_archive')->where('archive_year', 2026)->count());
    }

    public function test_perintah_archive_year_dry_run_dan_eksekusi(): void
    {
        $this->uploadOct2026();

        $this->assertSame(0, $this->artisan('imports:archive-year 2026 --dry-run'));
        $this->assertSame(0, DB::table('sales_orders_archive')->count());
        $this->assertSame(0, ArchiveYearRun::count());

        $this->assertSame(0, $this->artisan('imports:archive-year 2026'));
        $this->assertSame(2, DB::table('sales_orders_archive')->where('archive_year', 2026)->count());
        $this->assertSame('completed', ArchiveYearRun::where('year', 2026)->latest()->value('status'));
    }
}
