<?php

namespace Tests\Feature;

use App\Models\ImportError;
use App\Models\ImportFile;
use App\Models\SalesOrder;
use App\Models\SalesOrderEvent;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\TransactionFinancial;
use App\Models\User;
use App\Services\Import\ImportService;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ImportSupportingFilesTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    private function store(UploadedFile $upload, string $fileType): ImportFile
    {
        return app(ImportService::class)->store($upload, [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => $fileType,
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function uploadOrderAll(array $rows): ImportFile
    {
        return $this->store($this->makeXlsx($this->orderAllHeaders(), $rows, 'Order.all.xlsx'), 'order_all');
    }

    public function test_cancel_hanya_melengkapi_pesanan_yang_ada_dan_tidak_membuat_transaksi_baru(): void
    {
        $this->uploadOrderAll([
            $this->orderRow('A1'),
            $this->orderRow('A2', [11 => 'siti_r']),
        ]);

        $file = $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['A2', 'Batal', 'Pembeli mengajukan pembatalan', '2026-10-02 08:00:00', 'Produk B', 'L', '1', '30.000', '30.000'],
            ['ZZ9', 'Batal', 'Stok habis', '2026-10-09 08:00:00', 'Produk Z', '', '1', '10.000', '10.000'],
        ], 'Cancel.xlsx'), 'cancel');

        // Baris ZZ9 (pesanan tidak dikenal) gagal, bukan membuat transaksi.
        $this->assertSame(ImportFile::STATUS_PARTIAL, $file->status);
        $this->assertSame(2, SalesOrder::count());
        $this->assertNull(SalesOrder::where('marketplace_order_no', 'ZZ9')->first());

        $a2 = SalesOrder::where('marketplace_order_no', 'A2')->firstOrFail();
        $this->assertSame('cancelled', $a2->status);
        $this->assertSame('Pembeli mengajukan pembatalan', $a2->cancel_reason);
        $this->assertNotNull($a2->cancelled_at);
        $this->assertDatabaseHas('sales_order_events', ['sales_order_id' => $a2->id, 'event_type' => 'cancelled', 'source' => 'cancel', 'old_status' => 'completed', 'new_status' => 'cancelled']);

        $err = ImportError::firstOrFail();
        $this->assertSame('PESANAN_TIDAK_DITEMUKAN', $err->error_code);
        $this->assertSame(2, $err->row_number);

        // Keuangan A2 ikut diperbarui (cancelled_amount = subtotal penjualan).
        $fin = TransactionFinancial::where('sales_order_id', $a2->id)->firstOrFail();
        $this->assertSame('50.00', $fin->cancelled_amount);
        $this->assertSame('0.00', $fin->net_amount);
    }

    public function test_cancel_tidak_menurunkan_status_cancel_ke_status_lain(): void
    {
        $this->uploadOrderAll([$this->orderRow('A2')]);
        $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['A2', 'Batal', 'Alasan', '2026-10-02 08:00:00', 'Produk A', 'M', '1', '50.000', '50.000'],
        ], 'c1.xlsx'), 'cancel');

        // Order.all ulang (status completed) tidak boleh menimpa status cancelled.
        $this->uploadOrderAll([$this->orderRow('A2', [3 => '2026-10-01 09:00:00'])]);

        $this->assertSame('cancelled', SalesOrder::where('marketplace_order_no', 'A2')->value('status'));
    }

    public function test_failed_delivery_menyimpan_kompensasi_dan_tidak_dianggap_cancel(): void
    {
        $this->uploadOrderAll([$this->orderRow('A3')]);

        $file = $this->store($this->makeXlsx($this->failedDeliveryHeaders(), [
            ['A3', 'Gagal Kirim', 'RESI-A3', 'Reguler', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', '12.500'],
            ['X9', 'Gagal Kirim', 'RESI-X9', 'Reguler', '2026-10-03 08:00:00', 'Produk X', '', '1', '0'],
        ], 'Failed.xlsx'), 'failed_delivery');

        $this->assertSame(ImportFile::STATUS_PARTIAL, $file->status);
        $a3 = SalesOrder::where('marketplace_order_no', 'A3')->firstOrFail();
        $this->assertSame('failed_delivery', $a3->status);
        $this->assertNotSame('cancelled', $a3->status);
        $this->assertSame('12.50', $a3->compensation_amount);
        $this->assertNotNull($a3->failed_delivery_at);
        $this->assertDatabaseHas('sales_order_events', ['sales_order_id' => $a3->id, 'event_type' => 'failed_delivery', 'source' => 'failed_delivery', 'new_status' => 'failed_delivery']);

        // Kompensasi tercermin di transaction_financials; bukan pembatalan.
        $fin = TransactionFinancial::where('sales_order_id', $a3->id)->firstOrFail();
        $this->assertSame('12.50', $fin->compensation_amount);
        $this->assertSame('0.00', $fin->cancelled_amount);
        $this->assertSame('50.00', $fin->net_amount);

        $this->assertSame('PESANAN_TIDAK_DITEMUKAN', ImportError::firstOrFail()->error_code);
    }

    public function test_return_dicatat_terpisah_dan_tidak_mengubah_status_transaksi(): void
    {
        $this->uploadOrderAll([$this->orderRow('A1')]);

        $file = $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Barang rusak', '25.000', '2026-11-02 10:00:00', 'Diterima'],
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk B', 'Biru M', '1', 'Dana dikembalikan', 'Return Barang', 'Barang rusak', '25.000', '2026-11-02 10:00:00', 'Diterima'],
        ], 'Return.xlsx'), 'return');

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $this->assertSame(1, SalesReturn::count());
        $this->assertSame(2, SalesReturnItem::count());

        $return = SalesReturn::with('items')->firstOrFail();
        $this->assertSame('RET-1', $return->marketplace_return_no);
        $this->assertSame('A1', $return->marketplace_order_no);
        $this->assertSame('25.00', $return->refund_total);
        $this->assertSame('Return Barang', $return->return_type);
        $this->assertSame('Barang rusak', $return->reason);
        $this->assertSame('Diterima', $return->item_return_status);
        $order = SalesOrder::where('marketplace_order_no', 'A1')->firstOrFail();
        $this->assertSame($order->id, $return->sales_order_id);

        // Status transaksi utama tidak berubah karena return.
        $this->assertSame('completed', $order->status);
        $this->assertDatabaseHas('sales_order_events', ['sales_order_id' => $order->id, 'event_type' => 'return_recorded', 'source' => 'return']);

        // Refund mengurangi nilai bersih transaksi.
        $fin = TransactionFinancial::where('sales_order_id', $order->id)->firstOrFail();
        $this->assertSame('25.00', $fin->refund_amount);
        $this->assertSame('25.00', $fin->net_amount);
    }

    /**
     * Revisi Test Report poin 1+2: refund_amount hanya dihitung dari baris
     * Return yang statusnya "Dana dikembalikan"; status lain (diproses/
     * menunggu) tercatat tapi tidak mengurangi nilai bersih. Status & tipe
     * pengembalian tampil di halaman Detail Pesanan.
     */
    public function test_refund_hanya_dihitung_bila_status_dana_dikembalikan(): void
    {
        $this->uploadOrderAll([$this->orderRow('A1')]); // subtotal 50.000, completed

        // Status masih menunggu barang dikembalikan → refund belum dihitung.
        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Menunggu pengembalian barang', 'Return Barang', 'Rusak', '25.000', null, 'Menunggu'],
        ], 'Return-proses.xlsx'), 'return');

        $order = SalesOrder::where('marketplace_order_no', 'A1')->firstOrFail();
        $fin = TransactionFinancial::where('sales_order_id', $order->id)->firstOrFail();
        $this->assertSame('25.00', (string) SalesReturn::firstOrFail()->refund_total);
        $this->assertSame('0.00', $fin->refund_amount);
        $this->assertSame('50.00', $fin->net_amount);

        // Upload ulang: status menjadi "Dana dikembalikan" → refund dihitung.
        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Rusak', '25.000', '2026-10-06 10:00:00', 'Diterima'],
        ], 'Return-selesai.xlsx'), 'return');

        $fin = TransactionFinancial::where('sales_order_id', $order->id)->firstOrFail();
        $this->assertSame('25.00', $fin->refund_amount);
        $this->assertSame('25.00', $fin->net_amount);

        // Halaman Detail Pesanan menampilkan status & tipe pengembalian.
        $this->actingAs($this->operator)
            ->get(route('transactions.show', $order))
            ->assertOk()
            ->assertSee('Data Pengembalian (Refund)')
            ->assertSee('Dana dikembalikan')
            ->assertSee('Return Barang');
    }

    public function test_satu_pesanan_boleh_punya_banyak_return_dan_upload_ulang_memperbarui(): void
    {
        $this->uploadOrderAll([$this->orderRow('A1')]);

        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Diproses', 'Return Barang', 'Rusak', '10.000', null, 'Menunggu'],
        ], 'r1.xlsx'), 'return');
        $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-2', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Diproses', 'Refund Saja', 'Tidak sesuai', '5.000', null, '-'],
        ], 'r2.xlsx'), 'return');

        $this->assertSame(2, SalesReturn::where('marketplace_order_no', 'A1')->count());
        $this->assertSame(2, SalesReturnItem::count());

        // Upload ulang RET-1 dengan status & refund selesai → diperbarui, tidak ganda.
        $file3 = $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', 'Dana dikembalikan', 'Return Barang', 'Rusak', '15.000', '2026-11-05 09:00:00', 'Diterima'],
        ], 'r3.xlsx'), 'return');

        $this->assertTrue($file3->is_reupload);
        $this->assertSame(1, $file3->updated_rows);
        $this->assertSame(0, $file3->new_rows);
        $this->assertSame(2, SalesReturn::count());
        $this->assertSame(2, SalesReturnItem::count());
        $ret1 = SalesReturn::where('marketplace_return_no', 'RET-1')->firstOrFail();
        $this->assertSame('Dana dikembalikan', $ret1->status);
        $this->assertSame('15.00', $ret1->refund_total);
        $this->assertNotNull($ret1->refund_completed_at);
    }

    public function test_return_untuk_pesanan_belum_ada_tetap_tercatat_tanpa_link_ke_order(): void
    {
        $file = $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-9', 'BELUM-ADA', '2026-10-20 08:15:00', 'Produk Z', '', '1', 'Dana dikembalikan', 'Refund Saja', 'Rusak', '8.000', '2026-11-01 10:00:00', '-'],
        ], 'r9.xlsx'), 'return');

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $return = SalesReturn::firstOrFail();
        $this->assertNull($return->sales_order_id);
        $this->assertSame('BELUM-ADA', $return->marketplace_order_no);
        $this->assertSame(0, SalesOrder::count());
        $this->assertSame(0, SalesOrderEvent::count());
    }

    public function test_urutan_berkas_pendukung_sebelum_order_all_menghasilkan_error_jelas(): void
    {
        // Cancel diunggah sebelum Order.all → semua baris gagal dengan kode jelas.
        $file = $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['A1', 'Batal', 'Alasan', '2026-10-01 08:00:00', 'Produk A', 'M', '1', '50.000', '50.000'],
        ], 'c-awal.xlsx'), 'cancel');

        $this->assertSame(ImportFile::STATUS_FAILED, $file->status);
        $this->assertSame(0, SalesOrder::count());
        $this->assertSame(1, ImportError::count());
        $this->assertSame('PESANAN_TIDAK_DITEMUKAN', ImportError::first()->error_code);
    }

    public function test_upload_ulang_berkas_pendukung_yang_sama_identik_ditolak_tapi_revisi_diterima(): void
    {
        $this->uploadOrderAll([$this->orderRow('A1')]);

        $rows = [['A1', 'Batal', 'Alasan', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', '50.000', '50.000']];
        $first = $this->makeXlsx($this->cancelHeaders(), $rows, 'c1.xlsx');
        $this->store($first, 'cancel');

        // Salinan byte-identik dengan nama berbeda → ditolak oleh cek SHA-256.
        try {
            $this->store($this->copyUpload($first, 'c1-salinan.xlsx'), 'cancel');
            $this->fail('File identik seharusnya ditolak.');
        } catch (\App\Services\Import\ImportValidationException $e) {
            $this->assertStringContainsString('sudah pernah diunggah', $e->errors[0]);
        }

        $file = $this->store($this->makeXlsx($this->cancelHeaders(), [
            ['A1', 'Batal', 'Alasan revisi', '2026-10-01 08:15:00', 'Produk A', 'Merah L', '1', '50.000', '50.000'],
        ], 'c1-revisi.xlsx'), 'cancel');
        $this->assertSame(ImportFile::STATUS_COMPLETED, $file->status);
        $this->assertSame('Alasan revisi', SalesOrder::where('marketplace_order_no', 'A1')->value('cancel_reason'));
    }

    /**
     * File return ekspor sering keliru ekstensi (.xls padahal isinya XLSX/CSV/HTML).
     * Pembaca kini sniff isi file, bukan ekstensi — tidak lagi gagal
     * "not recognised as an OLE file".
     */
    public function test_return_ekstensi_xls_isi_xlsx_tetap_dibaca(): void
    {
        $file = $this->store($this->makeXlsx($this->returnHeaders(), [
            ['RET-1', 'A1', '2026-10-01 10:00:00', 'Produk A', 'M', '1', 'Dana dikembalikan', 'Return Barang', 'Rusak', '25.000', '2026-10-03 10:00:00', 'Diterima'],
        ], 'Return.xls'), 'return');

        $this->assertNotSame(ImportFile::STATUS_FAILED, $file->status);
        $this->assertSame('RET-1', SalesReturn::firstOrFail()->marketplace_return_no);
    }

    public function test_return_csv_dengan_ekstensi_xls_tetap_dibaca(): void
    {
        $file = $this->store($this->makeCsv($this->returnHeaders(), [
            ['RET-2', 'A9', '2026-10-02 09:00:00', 'Produk B', 'L', '2', 'Dana dikembalikan', 'Return Barang', 'Tidak sesuai', '50.000', '2026-10-04 09:00:00', 'Diterima'],
        ], 'Return.xls'), 'return');

        $this->assertNotSame(ImportFile::STATUS_FAILED, $file->status);
        $this->assertSame('RET-2', SalesReturn::firstOrFail()->marketplace_return_no);
    }

    public function test_return_html_dengan_ekstensi_xls_tetap_dibaca(): void
    {
        $html = '<html><body><table>'
            .'<tr>'.implode('', array_map(static fn ($h) => '<th>'.$h.'</th>', $this->returnHeaders())).'</tr>'
            .'<tr><td>RET-3</td><td>A7</td><td>2026-10-03 08:00:00</td><td>Produk C</td><td>S</td><td>1</td><td>Dikembalikan</td><td>Return Barang</td><td>Rusak</td><td>15.000</td><td>2026-10-05 08:00:00</td><td>Diterima</td></tr>'
            .'</table></body></html>';
        $upload = UploadedFile::fake()->createWithContent('Return.xls', $html);
        $file = $this->store($upload, 'return');

        $this->assertNotSame(ImportFile::STATUS_FAILED, $file->status);
        $this->assertSame('RET-3', SalesReturn::firstOrFail()->marketplace_return_no);
    }
}
