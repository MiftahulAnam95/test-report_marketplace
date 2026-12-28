<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\User;
use App\Services\Import\ImportService;
use Tests\TestCase;

class ImportShowBackToRecapTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'operator@example.test');
    }

    public function test_tombol_kembali_ke_rekap_per_file_selalu_tampil_di_halaman_hasil_parsing(): void
    {
        $file = app(ImportService::class)->store($this->makeXlsx($this->orderAllHeaders(), [
            $this->orderRow('A1'),
        ], 'Order.all.xlsx'), [
            'shop' => 'bertamed', 'marketplace' => 'shopee', 'file_type' => 'order_all',
            'period_start' => '2026-10-01', 'period_end' => '2026-10-31',
        ], $this->operator);

        $expectedUrl = route('recap.file', [
            'year' => 2026, 'month' => 10, 'shop' => 'bertamed', 'marketplace' => 'shopee',
        ]);

        // Berlaku untuk semua status — termasuk saat baru selesai upload dan
        // file masih diproses (sebelumnya tombol hanya muncul setelah selesai).
        foreach ([ImportFile::STATUS_COMPLETED, ImportFile::STATUS_PROCESSING, ImportFile::STATUS_QUEUED, ImportFile::STATUS_FAILED] as $status) {
            $file->update(['status' => $status]);

            $this->actingAs($this->operator)
                ->get(route('imports.show', $file))
                ->assertOk()
                ->assertSee('Kembali ke Rekap Per File')
                ->assertSee('class="page-back"', false)
                ->assertSee($expectedUrl);
        }
    }
}
