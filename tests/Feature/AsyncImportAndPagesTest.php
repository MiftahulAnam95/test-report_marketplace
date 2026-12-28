<?php

namespace Tests\Feature;

use App\Jobs\ProcessImportFile;
use App\Models\ImportFile;
use App\Models\ImportJob;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Import\ImportService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AsyncImportAndPagesTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function queueUpload(array $rows, string $name = 'Queue.xlsx'): ImportFile
    {
        return app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), $rows, $name),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
    }

    public function test_antrean_database_menunda_proses_sampai_worker_dijalankan(): void
    {
        config(['queue.default' => 'database']);
        config(['queue.connections.database.table' => 'jobs']);

        $file = $this->queueUpload([
            $this->orderRow('Q1'),
            $this->orderRow('Q2', [11 => 'siti_r']),
            $this->orderRow('Q3', [3 => 'bukan-tanggal']),
        ]);

        // Upload tidak memproses langsung di request HTTP.
        $this->assertSame(ImportFile::STATUS_QUEUED, $file->status);
        $this->assertSame(0, SalesOrder::count());
        $this->assertGreaterThanOrEqual(1, DB::table('jobs')->count());

        // Progress endpoint: JSON nyata sebelum diproses.
        $this->actingAs($this->operator)->get('/hasil-parsing/'.$file->id.'/progress')
            ->assertOk()
            ->assertJson(['status' => 'queued', 'finished' => false, 'total_rows' => 0, 'processed_rows' => 0]);

        // Worker memproses antrean sampai habis.
        $this->runQueue();

        $file->refresh();
        $this->assertSame(ImportFile::STATUS_PARTIAL, $file->status);
        $this->assertSame(3, $file->total_rows);
        $this->assertSame(2, $file->success_rows);
        $this->assertSame(1, $file->failed_rows);
        $this->assertSame(100, $file->progressPercent());
        $this->assertSame(2, SalesOrder::count());
        $this->assertSame(0, DB::table('jobs')->count());

        $payload = $this->actingAs($this->operator)->get('/hasil-parsing/'.$file->id.'/progress')->assertOk()->json();
        $this->assertSame('partial', $payload['status']);
        $this->assertTrue($payload['finished']);
        $this->assertSame(3, $payload['total_rows']);
        $this->assertSame(2, $payload['success_rows']);
        $this->assertSame(1, $payload['failed_rows']);
        $this->assertSame(2, $payload['new_rows']);
        $this->assertSame(100, $payload['percent']);
        $this->assertSame(1, $payload['chunks_total']);
        $this->assertSame(1, $payload['chunks_done']);
        $this->assertSame('completed', $payload['parse_status']);
    }

    public function test_chunk_size_kecil_membuat_banyak_job_chunk_dan_progress_bertahap(): void
    {
        config(['queue.default' => 'database']);
        config(['marketplace.import.chunk_size' => 50]); // minimum yang diizinkan kode

        $rows = [];
        for ($i = 1; $i <= 130; $i++) {
            $rows[] = $this->orderRow('C'.$i, [11 => 'buyer'.($i % 10)]);
        }
        $file = $this->queueUpload($rows, 'Chunk.xlsx');

        $this->runQueue();
        $file->refresh();

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $this->assertSame(130, $file->success_rows);
        $this->assertSame(0, $file->failed_rows);
        $chunks = ImportJob::where('import_file_id', $file->id)->where('job_type', 'chunk')->orderBy('chunk_index')->get();
        $this->assertCount(3, $chunks); // 50 + 50 + 30
        $this->assertSame(50, (int) $chunks[0]->total_rows);
        $this->assertSame(30, (int) $chunks[2]->total_rows);
        $this->assertSame(130, SalesOrder::count());
        $this->assertSame(130, $file->processed_rows);
    }

    public function test_job_gagal_dicatat_dan_file_berstatus_gagal_tanpa_error_mentah(): void
    {
        // File rusak yang lolos header tapi tidak bisa dibaca saat parse:
        // simulasikan dengan menghapus berkas tersimpan sebelum job jalan.
        config(['queue.default' => 'database']);
        $file = $this->queueUpload([$this->orderRow('G1')], 'Hilang.xlsx');
        \Illuminate\Support\Facades\Storage::disk('local')->delete($file->stored_path);

        $this->runQueue();
        $file->refresh();

        $this->assertSame(ImportFile::STATUS_FAILED, $file->status);
        $this->assertNotNull($file->error_summary);
        $parse = ImportJob::where('import_file_id', $file->id)->where('job_type', 'parse')->firstOrFail();
        $this->assertSame('failed', $parse->status);
        $this->assertNotEmpty($parse->error_message);
        $this->assertSame(0, SalesOrder::count());
    }

    public function test_halaman_hasil_parsing_detail_error_dan_export(): void
    {
        $file = app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [
                $this->orderRow('P1'),
                $this->orderRow('P2', [3 => 'rusak']),
            ], 'Halaman.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );

        $this->actingAs($this->operator)->get('/hasil-parsing')
            ->assertOk()->assertSee('Halaman.xlsx')->assertSee('Sebagian');

        $this->actingAs($this->operator)->get('/hasil-parsing/'.$file->id)
            ->assertOk()->assertSee('Halaman.xlsx')->assertSee('TANGGAL_TIDAK_VALID')->assertSee('data-progress-url', false);

        $this->actingAs($this->operator)->get('/hasil-parsing/'.$file->id.'/errors')
            ->assertOk()->assertSee('TANGGAL_TIDAK_VALID');

        $export = $this->actingAs($this->operator)->get('/hasil-parsing/'.$file->id.'/errors/export');
        $export->assertOk();
        $this->assertStringContainsString('text/csv', (string) $export->headers->get('content-type'));
        $this->assertDatabaseHas('activity_logs', ['action' => 'export_report']);
    }

    public function test_transaksi_daftar_detail_json_dan_export(): void
    {
        $file = app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [
                $this->orderRow('T1'),
                $this->orderRow('T1', [5 => 'Produk B', 6 => 'SKU-B', 7 => 'Biru M', 8 => '30.000', 9 => '2', 10 => '60.000']),
                $this->orderRow('T2', [11 => 'siti_r', 14 => null]),
            ], 'Transaksi.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);

        $this->actingAs($this->operator)->get('/transaksi?q=T1&year=2026&month=10')
            ->assertOk()->assertSee('T1')->assertDontSee('T2');

        $this->actingAs($this->operator)->get('/transaksi?status=processing&year=2026&month=10')
            ->assertOk()->assertSee('T2')->assertDontSee('T1');

        $order = SalesOrder::where('marketplace_order_no', 'T1')->firstOrFail();

        $json = $this->actingAs($this->operator)->getJson('/transaksi/'.$order->id)->assertOk()->json();
        $this->assertSame('T1', $json['order']['order_no']);
        $this->assertSame('Completed', $json['order']['status_label']);
        $this->assertSame('budi_s', $json['order']['buyer']);
        $this->assertSame('Bertamed', $json['order']['shop']);
        $this->assertCount(2, $json['items']);
        $this->assertSame(110.0, (float) $json['order']['subtotal']);
        $this->assertSame(110.0, (float) $json['financial']['sales_amount']);
        $this->assertArrayHasKey('events', $json);
        $this->assertArrayHasKey('returns', $json);

        $show = $this->actingAs($this->operator)->get('/transaksi/'.$order->id)->assertOk()->getContent();
        $this->assertStringContainsString('T1', $show);
        // Desain baru "Detail Pesanan": tombol back, judul, baris No Pesanan + badge.
        $this->assertMatchesRegularExpression('/<a class="page-back"[^>]*href="[^"]*"[^>]*>← Kembali ke Detail Customer<\/a>/', $show);
        $this->assertStringContainsString('Detail Pesanan', $show);
        $this->assertStringContainsString('No Pesanan: T1', $show);
        // 3 kartu info memakai field readonly (kolom lama col-lg-5/7 sudah tidak ada).
        $this->assertStringContainsString('class="detail-pesanan"', $show);
        $this->assertStringContainsString('readonly value=', $show);
        $this->assertStringNotContainsString('col-lg-5', $show);
        $this->assertStringNotContainsString('col-lg-7', $show);
        $this->assertStringContainsString('Nama Username', $show);
        $this->assertStringContainsString('Total Nominal', $show);
        // Pesanan sukses (completed, tanpa pengembalian): field Alasan TIDAK tampil.
        $this->assertStringNotContainsString('id="od-alasan"', $show);
        // Panel Daftar Barang Pesanan: tabel 7 kolom + Export Data + pencarian Cari Produk.
        $this->assertStringContainsString('Daftar Barang Pesanan', $show);
        $this->assertStringContainsString('<th class="num">Sub Total</th>', $show);
        $this->assertStringContainsString('id="itemSearch"', $show);
        // Satu search bar saja: input "Cari Produk" mengendalikan DataTables
        // (data-dt-search-input) sehingga kotak "Cari:" bawaan tidak dirender.
        $this->assertStringContainsString('data-dt-search-input="#itemSearch"', $show);
        $this->assertMatchesRegularExpression('/<a[^>]*href="[^"]*transaksi\/\d+\/export[^"]*"[\s\S]{0,400}?Export Data/', $show);
        // Export per pesanan berfungsi (xlsx).
        $exp = $this->actingAs($this->operator)->get('/transaksi/'.$order->id.'/export')->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $exp->headers->get('content-type'));

        $export = $this->actingAs($this->operator)->get('/transaksi/export?year=2026&month=10');
        $export->assertOk();
        $this->assertStringContainsString('spreadsheetml', (string) $export->headers->get('content-type'));

        // Field Alasan pada halaman detail:
        // status cancel → tampil berisi alasan pembatalan.
        $order->update(['status' => 'cancelled', 'cancel_reason' => 'Pembeli membatalkan pesanan']);
        $showCancel = $this->actingAs($this->operator)->get('/transaksi/'.$order->id)->assertOk()->getContent();
        $this->assertStringContainsString('id="od-alasan"', $showCancel);
        $this->assertStringContainsString('value="Pembeli membatalkan pesanan"', $showCancel);

        // status gagal (failed_delivery) → tampil berisi keterangan gagal kirim.
        $order->update(['status' => 'failed_delivery', 'cancel_reason' => null, 'failed_delivery_status' => 'Alamat tidak valid']);
        $showFailed = $this->actingAs($this->operator)->get('/transaksi/'.$order->id)->assertOk()->getContent();
        $this->assertStringContainsString('id="od-alasan"', $showFailed);
        $this->assertStringContainsString('value="Alamat tidak valid"', $showFailed);

        // kembali sukses tanpa pengembalian → field hilang lagi.
        $order->update(['status' => 'completed', 'failed_delivery_status' => null]);
        $showOk = $this->actingAs($this->operator)->get('/transaksi/'.$order->id)->assertOk()->getContent();
        $this->assertStringNotContainsString('id="od-alasan"', $showOk);
    }

    public function test_hapus_data_file_menghapus_transaksinya_dan_boleh_saat_masih_diproses(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');

        $done = app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('D1')], 'Selesai.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );

        $this->actingAs($admin)->delete('/hasil-parsing/'.$done->id)->assertRedirect('/hasil-parsing');
        $this->assertNull(ImportFile::find($done->id));
        // Pesanan D1 hanya berasal dari file ini — ikut terhapus bersama file-nya.
        $this->assertSame(0, SalesOrder::count());
        $this->assertSame(0, ImportJob::where('import_file_id', $done->id)->count());

        // File yang masih queued pun boleh dihapus (prosesnya berhenti karena
        // record & staging-nya dibuang).
        config(['queue.default' => 'database']);
        $queued = app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [$this->orderRow('D2')], 'Antre.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
        $this->actingAs($admin)->delete('/hasil-parsing/'.$queued->id)->assertRedirect('/hasil-parsing');
        $this->assertNull(ImportFile::find($queued->id));
    }

    public function test_semua_halaman_utama_render_dengan_dan_tanpa_data(): void
    {
        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'admin@example.test');
        $urls = ['/', '/upload', '/hasil-parsing', '/dashboard-transaksi', '/transaksi', '/rekap-file', '/rekap-customer', '/mapping-produk', '/laporan-pajak', '/log-aktivitas', '/pengaturan'];

        // Kosong (tanpa data) — termasuk empty state.
        foreach ($urls as $url) {
            $this->actingAs($admin)->get($url)->assertOk();
        }

        // Setelah ada data.
        app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), [
                $this->orderRow('V1'),
                $this->orderRow('V2', [11 => 'siti_r', 14 => null]),
            ], 'View.xlsx'),
            ['shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all', 'period_start' => '2026-10-01', 'period_end' => '2026-10-31'],
            $this->operator,
        );
        foreach ($urls as $url) {
            $this->actingAs($admin)->get($url.'?year=2026&month=10')->assertOk();
        }
        $this->actingAs($admin)->get('/?year=2026&month=10')->assertOk()->assertSee('V1', false)->assertSee('dashboardData', false)
            ->assertSee('<th>No.</th>', false); // kolom No. di tabel Customer Teratas/Penjualan per Toko/File Terbaru
        $this->actingAs($admin)->get('/dashboard-transaksi?year=2026&month=10')->assertOk()->assertSee('dashboardData', false)
            ->assertSee('<th>No.</th>', false); // kolom No. di tabel Penjualan per Toko
    }
}
