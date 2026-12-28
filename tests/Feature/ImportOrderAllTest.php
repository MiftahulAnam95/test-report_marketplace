<?php

namespace Tests\Feature;

use App\Models\ImportError;
use App\Models\ImportFile;
use App\Models\ImportJob;
use App\Models\ImportStagingRow;
use App\Models\ProductMarketplaceMapping;
use App\Models\SalesOrder;
use App\Models\SalesOrderEvent;
use App\Models\SalesOrderItem;
use App\Models\TransactionFinancial;
use App\Models\User;
use App\Services\Import\ImportService;
use App\Services\Import\ImportValidationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportOrderAllTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function upload(array $rows, string $periodStart = '2026-10-01', string $periodEnd = '2026-10-31', string $name = 'Order.all.xlsx'): ImportFile
    {
        return app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), $rows, $name),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => $periodStart, 'period_end' => $periodEnd],
            $this->operator,
        );
    }

    public function test_upload_order_all_membuat_pesanan_item_event_mapping_dan_keuangan(): void
    {
        $file = $this->upload([
            $this->orderRow('2410010001'),
            $this->orderRow('2410010001', [5 => 'Produk B', 6 => 'SKU-B', 7 => 'Biru M', 8 => '30.000', 9 => '2', 10 => '60.000']),
            $this->orderRow('2410010002', [11 => 'siti_r', 14 => null]),
        ]);

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $this->assertSame(3, $file->total_rows);
        $this->assertSame(3, $file->success_rows);
        $this->assertSame(0, $file->failed_rows);
        $this->assertSame(2, $file->new_rows);
        $this->assertSame('order_all_20261001_20261031.xlsx', $file->standard_name);
        $this->assertFalse($file->is_reupload);

        $this->assertSame(2, SalesOrder::count());
        $this->assertSame(3, SalesOrderItem::count());
        // Event dicatat per pesanan (bukan per baris item).
        $this->assertSame(2, SalesOrderEvent::where('event_type', 'created')->count());
        $this->assertSame(2, TransactionFinancial::count());
        $this->assertDatabaseHas('product_marketplace_mappings', ['sku' => 'SKU-A', 'status' => 'pending']);
        $this->assertDatabaseHas('product_marketplace_mappings', ['sku' => 'SKU-B', 'status' => 'pending']);
        $this->assertSame(2, ProductMarketplaceMapping::count());

        $order = SalesOrder::where('marketplace_order_no', '2410010001')->firstOrFail();
        $this->assertSame('completed', $order->status);
        $this->assertSame('budi_s', $order->buyer_username);
        $this->assertSame('110.00', $order->subtotal);
        $this->assertSame('3.00', $order->product_count);
        $this->assertSame('Bekasi', $order->city);
        $this->assertSame('Jawa Barat', $order->province);
        $this->assertSame('COD', $order->payment_method);
        $this->assertSame('RESI-2410010001', $order->tracking_no);
        $this->assertSame(2, $order->items()->count());

        // Order tanpa Waktu Pesanan Selesai → status processing.
        $this->assertSame('processing', SalesOrder::where('marketplace_order_no', '2410010002')->value('status'));

        // Job antrean tercatat: 1 parse + 1 chunk.
        $this->assertSame(1, ImportJob::where('job_type', 'parse')->where('status', 'completed')->count());
        $this->assertSame(1, ImportJob::where('job_type', 'chunk')->where('status', 'completed')->count());
        $this->assertSame(3, ImportStagingRow::where('status', 'applied')->count());
        $this->assertSame(0, ImportError::count());
    }

    public function test_upload_ulang_idempoten_tanpa_duplikat_dan_tanpa_menghapus_data_lama(): void
    {
        $file1 = $this->upload([
            $this->orderRow('A1'),
            $this->orderRow('A2', [11 => 'siti_r']),
        ]);
        $this->assertSame(2, SalesOrder::count());

        // Re-upload: A1 harga berubah (updated), A2 sama (unchanged), A3 baru.
        $file2 = $this->upload([
            $this->orderRow('A1', [8 => '55.000', 10 => '55.000']),
            $this->orderRow('A2', [11 => 'siti_r']),
            $this->orderRow('A3', [11 => 'andi']),
        ], name: 'Order.all.revisi.xlsx');

        $this->assertTrue($file2->is_reupload);
        $this->assertSame($file1->id, $file2->previous_file_id);
        $this->assertSame(ImportFile::STATUS_COMPLETED, $file2->status);
        $this->assertSame(1, $file2->new_rows);
        $this->assertSame(1, $file2->updated_rows);
        $this->assertSame(1, $file2->unchanged_rows);

        // Tidak ada pesanan ganda; status A1 tetap completed, nilainya terbarui.
        $this->assertSame(3, SalesOrder::count());
        $this->assertSame(3, SalesOrderItem::count());
        $this->assertSame('55.00', SalesOrder::where('marketplace_order_no', 'A1')->value('subtotal'));
        $this->assertSame('55.00', SalesOrderItem::whereHas('order', fn ($q) => $q->where('marketplace_order_no', 'A1'))->value('subtotal'));

        // Data transaksi lama (file1) tetap ada; file1 & file2 sama-sama tercatat.
        $this->assertSame(2, ImportFile::count());
        $this->assertSame('completed', $file1->fresh()->status);
    }

    public function test_upload_ulang_tidak_menghapus_pesanan_yang_hilang_dari_file_baru(): void
    {
        $this->upload([
            $this->orderRow('A1'),
            $this->orderRow('A2', [11 => 'siti_r']),
        ]);
        // File berikutnya hanya berisi A1 — A2 tidak boleh terhapus.
        $file2 = $this->upload([$this->orderRow('A1')], name: 'Order.all.kecil.xlsx');

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file2->status);
        $this->assertSame(2, SalesOrder::count());
        $this->assertDatabaseHas('sales_orders', ['marketplace_order_no' => 'A2']);
    }

    public function test_database_lama_tanpa_tabel_pajak_gagal_rapi_lalu_pulih_setelah_migrasi(): void
    {
        // Simulasi database lama: 000006 terekam sebelum tabel pajak dibuat.
        Schema::drop('tax_configurations');

        $rows = [
            $this->orderRow('2512010001'),
            $this->orderRow('2512010001', [5 => 'Produk B', 6 => 'SKU-B', 7 => 'Biru M', 8 => '30.000', 9 => '2', 10 => '60.000']),
        ];
        $file1 = $this->upload($rows);

        // Fase 3: keuangan disinkronkan massal sebelum commit chunk, jadi
        // chunk gagal utuh KARENA tabel pajak hilang — bukan FK 1452 yang
        // menyesatkan. Pesan kegagalan tercatat jelas di job chunk.
        $chunkJob = ImportJob::where('import_file_id', $file1->id)->where('job_type', 'chunk')->first();
        $this->assertNotNull($chunkJob);
        $this->assertSame('failed', $chunkJob->status);
        $this->assertStringContainsString('tax_configurations', (string) $chunkJob->error_message);
        $this->assertStringNotContainsString('foreign key', strtolower((string) $chunkJob->error_message));
        $this->assertSame(0, SalesOrder::count());
        $this->assertNotSame(ImportFile::STATUS_COMPLETED, $file1->fresh()->status);

        // Migrasi upgrade (000007) melengkapi skema → upload ulang sukses penuh.
        (require base_path('database/migrations/2026_01_01_000007_upgrade_support_tables_pajak.php'))->up();

        $file2 = $this->upload($rows, name: 'Order.all.pulih.xlsx');
        $this->assertSame(ImportFile::STATUS_COMPLETED, $file2->status);
        $this->assertSame(0, ImportError::where('import_file_id', $file2->id)->count());
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(2, SalesOrderItem::count());
        $this->assertSame(1, TransactionFinancial::count());
    }

    public function test_baris_identik_dalam_satu_file_tidak_saling_menimpa(): void
    {
        $same = $this->orderRow('A4', [5 => 'Produk D', 6 => 'SKU-D', 8 => '20.000', 10 => '20.000']);
        $file = $this->upload([$same, $same]);

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $this->assertSame(1, SalesOrder::count());
        $this->assertSame(2, SalesOrderItem::count());
        $this->assertSame(2, ImportStagingRow::where('status', 'applied')->distinct()->count('line_key'));
        $this->assertSame('40.00', SalesOrder::first()->subtotal);
    }

    public function test_baris_rusak_dicatat_ke_import_errors_dan_file_berstatus_partial(): void
    {
        $file = $this->upload([
            $this->orderRow('A1'),
            $this->orderRow('A5', [3 => 'bukan-tanggal', 11 => 'rusak']),
            $this->orderRow('A6', [9 => '0', 10 => '0.000']),
        ]);

        $this->assertSame(ImportFile::STATUS_PARTIAL, $file->status);
        $this->assertSame(3, $file->total_rows);
        $this->assertSame(1, $file->success_rows);
        $this->assertSame(2, $file->failed_rows);
        $this->assertNotNull($file->error_summary);
        $this->assertSame(1, SalesOrder::count());

        $errors = ImportError::orderBy('row_number')->get();
        $this->assertCount(2, $errors);
        $this->assertSame('TANGGAL_TIDAK_VALID', $errors[0]->error_code);
        $this->assertSame('Waktu Pesanan Dibuat', $errors[0]->column_name);
        $this->assertSame(2, $errors[0]->row_number);
        $this->assertSame('JUMLAH_TIDAK_VALID', $errors[1]->error_code);
        $this->assertSame(3, $errors[1]->row_number);
        $this->assertSame('A1', SalesOrder::first()->marketplace_order_no);
    }

    public function test_file_dengan_header_salah_ditolak_sebelum_diproses(): void
    {
        $upload = $this->makeXlsx(['Kolom A', 'Kolom B'], [['1', '2']], 'salah.xlsx');

        try {
            app(ImportService::class)->store($upload, [
                'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
                'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            ], $this->operator);
            $this->fail('Header salah seharusnya ditolak.');
        } catch (ImportValidationException $e) {
            $this->assertStringContainsString('Header file tidak sesuai', $e->errors[0]);
        }

        $this->assertSame(0, ImportFile::count());
        $this->assertSame(0, SalesOrder::count());
    }

    public function test_ekstensi_tidak_didukung_ditolak(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mkt_bad_').'.php';
        file_put_contents($path, '<?php echo 1;');
        $upload = new UploadedFile($path, 'shell.php', null, null, true);

        $this->expectException(ImportValidationException::class);
        try {
            app(ImportService::class)->store($upload, [
                'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
                'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            ], $this->operator);
        } catch (ImportValidationException $e) {
            $this->assertStringContainsString('Ekstensi file .php tidak didukung', $e->errors[0]);
            throw $e;
        }
    }

    public function test_hash_identik_ditolak_sebagai_duplikat(): void
    {
        // Salinan byte-identik (copyUpload) memaksa jalur cek SHA-256;
        // membuat ulang XLSX bisa menghasilkan byte berbeda karena metadata waktu.
        $first = $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('A1')], 'Order.all.xlsx');
        app(ImportService::class)->store($first, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);

        $this->expectException(ImportValidationException::class);
        try {
            app(ImportService::class)->store($this->copyUpload($first, 'salinan.xlsx'), [
                'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
                'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            ], $this->operator);
        } catch (ImportValidationException $e) {
            $this->assertStringContainsString('sudah pernah diunggah', $e->errors[0]);
            throw $e;
        }
    }

    public function test_toko_tidak_dikenal_dan_periode_terbalik_ditolak(): void
    {
        try {
            app(ImportService::class)->store(
                $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('A1')]),
                ['shop' => 'toko-hantu', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
                $this->operator,
            );
            $this->fail('Toko tidak dikenal seharusnya ditolak.');
        } catch (ImportValidationException $e) {
            $this->assertContains('Toko tidak ditemukan.', $e->errors);
        }

        try {
            app(ImportService::class)->store(
                $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('A1')]),
                ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-31', 'period_end' => '2026-10-01'],
                $this->operator,
            );
            $this->fail('Periode terbalik seharusnya ditolak.');
        } catch (ImportValidationException $e) {
            $this->assertNotEmpty(array_filter($e->errors, fn ($m) => str_contains($m, 'tidak boleh lebih awal')));
        }
    }

    public function test_jenis_file_tidak_cocok_dengan_header_ditolak(): void
    {
        // File Cancel Order diunggah sebagai Order.all → header wajib Order.all tidak lengkap.
        $cancelRow = ['A1', 'Batal', 'Alasan', '2026-10-01 08:00:00', 'Produk', 'M', '1', '10.000', '10.000'];
        $upload = $this->makeXlsx($this->cancelHeaders(), [$cancelRow], 'cancel.xlsx');

        $this->expectException(ImportValidationException::class);
        app(ImportService::class)->store($upload, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);
    }

    public function test_csv_dan_header_di_baris_judul_bisa_diproses(): void
    {
        $upload = $this->makeCsv($this->orderAllHeaders(), [
            ['2410010001', 'RESI1', 'Reguler', '2026-10-01 08:15:00', 'COD', 'Produk A', 'SKU-A', 'M', '50.000', '1', '50.000', 'budi_s', 'Bekasi', 'Jawa Barat', '2026-10-05 10:00:00'],
        ], 'order.all.csv');

        $file = app(ImportService::class)->store($upload, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);
        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $this->assertSame(1, SalesOrder::count());

        // XLSX dengan baris judul di atas header.
        $xlsx = $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('B1')], 'dengan-judul.xlsx', 'Laporan Order Shopee Bertamed');
        $file2 = app(ImportService::class)->store($xlsx, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);
        $this->assertSame(ImportFile::STATUS_COMPLETED, $file2->status);
        $this->assertSame(2, SalesOrder::count());
    }

    public function test_upload_lewat_http_json_mengembalikan_redirect_dan_mencatat_aktivitas(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
        $upload = $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('H1')], 'Order.all.http.xlsx');

        $response = $this->actingAs($admin)->post('/upload', [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
            'file' => $upload,
        ], ['Accept' => 'application/json']);

        $response->assertOk()->assertJsonStructure(['id', 'status', 'redirect']);
        $id = $response->json('id');
        $this->assertSame(route('imports.show', $id), $response->json('redirect'));
        $this->assertSame(1, SalesOrder::count());
        $this->assertDatabaseHas('activity_logs', ['action' => 'upload_file', 'subject_id' => $id]);
        $this->assertDatabaseHas('activity_logs', ['action' => 'import_completed', 'subject_id' => $id]);
    }
}
