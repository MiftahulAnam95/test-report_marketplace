<?php

namespace Tests\Feature;

use App\Models\ImportFile;
use App\Models\ImportPeriod;
use App\Models\MarketplaceAccount;
use App\Models\Shop;
use App\Models\User;
use App\Services\Import\ImportService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportStorageLifecycleTest extends TestCase
{
    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedBertamed();
        $this->operator = $this->makeUser(User::ROLE_ADMIN_OPERATIONAL, 'storage-operator@example.test');
    }

    /** @param array<int, array<int, mixed>> $rows */
    private function upload(array $rows, string $name = 'Order.all.xlsx'): ImportFile
    {
        return app(ImportService::class)->store(
            $this->makeXlsx($this->orderAllHeaders(), $rows, $name),
            [
                'shop' => 'bertamed',
                'marketplace' => 'shopee',
                'file_type' => 'order_all',
                'period_start' => '2026-10-01',
                'period_end' => '2026-10-31',
            ],
            $this->operator,
        );
    }

    public function test_upload_berhasil_masuk_active_dan_versi_lama_masuk_history(): void
    {
        $file1 = $this->upload([
            $this->orderRow('A1'),
        ], 'Order.all.v1.xlsx');

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file1->status);
        $this->assertSame(ImportFile::STORAGE_ACTIVE, $file1->storage_state);
        $this->assertTrue($file1->is_current);
        $this->assertStringStartsWith('imports/2026/2026-10/active/shopee/bertamed/', $file1->stored_path);
        $this->assertTrue(Storage::disk('local')->exists($file1->stored_path));

        $file2 = $this->upload([
            $this->orderRow('A1', [8 => '55.000', 10 => '55.000']),
            $this->orderRow('A2', [11 => 'siti_r']),
        ], 'Order.all.v2.xlsx');

        $this->assertSame(ImportFile::STATUS_COMPLETED, $file2->status);
        $this->assertSame(ImportFile::STORAGE_ACTIVE, $file2->storage_state);
        $this->assertTrue($file2->is_current);
        $this->assertStringStartsWith('imports/2026/2026-10/active/shopee/bertamed/', $file2->stored_path);
        $this->assertTrue(Storage::disk('local')->exists($file2->stored_path));

        $old = $file1->fresh();
        $this->assertSame(ImportFile::STORAGE_HISTORY, $old->storage_state);
        $this->assertFalse($old->is_current);
        $this->assertSame($file2->id, $old->superseded_by_id);
        $this->assertNotNull($old->superseded_at);
        $this->assertStringStartsWith('imports/2026/2026-10/history/shopee/bertamed/', $old->stored_path);
        $this->assertTrue(Storage::disk('local')->exists($old->stored_path));

        $admin = $this->makeUser(User::ROLE_SUPER_ADMIN, 'storage-admin@example.test');
        $this->actingAs($admin)
            ->get(route('imports.index'))
            ->assertOk()
            ->assertSee('Aktif')
            ->assertSee('History');

        $this->actingAs($admin)
            ->get(route('imports.show', $file2))
            ->assertOk()
            ->assertSee('Posisi Storage')
            ->assertSee('versi aktif periode ini');
    }

    public function test_upload_gagal_masuk_history_failed_dan_tidak_menggantikan_yang_aktif(): void
    {
        $active = $this->upload([
            $this->orderRow('A1'),
        ], 'Order.all.valid.xlsx');

        $failed = $this->upload([
            $this->orderRow('BAD', [3 => 'bukan-tanggal', 9 => '0', 10 => '0']),
        ], 'Order.all.rusak.xlsx');

        $this->assertSame(ImportFile::STATUS_FAILED, $failed->status);
        $this->assertSame(0, $failed->success_rows);
        $this->assertSame(ImportFile::STORAGE_FAILED, $failed->storage_state);
        $this->assertFalse($failed->is_current);
        $this->assertStringStartsWith(
            'imports/2026/2026-10/history/failed/shopee/bertamed/',
            $failed->stored_path
        );
        $this->assertTrue(Storage::disk('local')->exists($failed->stored_path));

        $stillActive = $active->fresh();
        $this->assertSame(ImportFile::STORAGE_ACTIVE, $stillActive->storage_state);
        $this->assertTrue($stillActive->is_current);
        $this->assertStringContainsString('/active/', $stillActive->stored_path);
        $this->assertTrue(Storage::disk('local')->exists($stillActive->stored_path));
    }

    public function test_file_partial_tetap_menjadi_versi_aktif(): void
    {
        $file = $this->upload([
            $this->orderRow('A1'),
            $this->orderRow('A5', [3 => 'bukan-tanggal', 11 => 'rusak']),
        ], 'Order.all.partial.xlsx');

        $this->assertSame(ImportFile::STATUS_PARTIAL, $file->status);
        $this->assertSame(ImportFile::STORAGE_ACTIVE, $file->storage_state);
        $this->assertTrue($file->is_current);
        $this->assertStringStartsWith('imports/2026/2026-10/active/shopee/bertamed/', $file->stored_path);
    }

    public function test_organize_storage_memindahkan_file_lama_berdasarkan_periode(): void
    {
        $shop = Shop::query()->where('code', 'bertamed')->firstOrFail();
        $account = MarketplaceAccount::query()->where('shop_id', $shop->id)->firstOrFail();
        $period = ImportPeriod::create([
            'shop_id' => $shop->id,
            'period_start' => '2025-12-01',
            'period_end' => '2025-12-31',
            'label' => 'Desember 2025',
            'year' => 2025,
            'month' => 12,
        ]);

        $makeLegacy = function (string $status, string $path) use ($shop, $account, $period): ImportFile {
            Storage::disk('local')->put($path, 'legacy-'.$status);

            return ImportFile::create([
                'import_period_id' => $period->id,
                'shop_id' => $shop->id,
                'marketplace_account_id' => $account->id,
                'file_type' => 'order_all',
                'original_name' => basename($path),
                'standard_name' => 'order_all_20251201_20251231.xlsx',
                'stored_path' => $path,
                'extension' => 'xlsx',
                'size_bytes' => 10,
                'status' => $status,
                'total_rows' => 1,
                'processed_rows' => 1,
                'success_rows' => $status === 'failed' ? 0 : 1,
                'finished_at' => now(),
            ]);
        };

        $old = $makeLegacy('completed', 'imports/2026/01/legacy-old.xlsx');
        $latest = $makeLegacy('completed', 'imports/2026/01/legacy-latest.xlsx');
        $failed = $makeLegacy('failed', 'imports/2026/01/legacy-failed.xlsx');

        $this->assertSame(0, $this->artisan('imports:organize-storage --dry-run'));
        $this->assertTrue(Storage::disk('local')->exists('imports/2026/01/legacy-latest.xlsx'));
        $this->assertSame('imports/2026/01/legacy-latest.xlsx', $latest->fresh()->stored_path);

        $this->assertSame(0, $this->artisan('imports:organize-storage'));

        $latest = $latest->fresh();
        $this->assertSame(ImportFile::STORAGE_ACTIVE, $latest->storage_state);
        $this->assertTrue($latest->is_current);
        $this->assertSame(2025, $latest->period_year);
        $this->assertSame(12, $latest->period_month);
        $this->assertSame(
            'imports/2025/2025-12/active/shopee/bertamed/legacy-latest.xlsx',
            $latest->stored_path
        );
        $this->assertTrue(Storage::disk('local')->exists($latest->stored_path));
        $this->assertFalse(Storage::disk('local')->exists('imports/2026/01/legacy-latest.xlsx'));

        $old = $old->fresh();
        $this->assertSame(ImportFile::STORAGE_HISTORY, $old->storage_state);
        $this->assertFalse($old->is_current);
        $this->assertSame($latest->id, $old->superseded_by_id);
        $this->assertStringStartsWith('imports/2025/2025-12/history/shopee/bertamed/', $old->stored_path);
        $this->assertTrue(Storage::disk('local')->exists($old->stored_path));

        $failed = $failed->fresh();
        $this->assertSame(ImportFile::STORAGE_FAILED, $failed->storage_state);
        $this->assertFalse($failed->is_current);
        $this->assertStringStartsWith(
            'imports/2025/2025-12/history/failed/shopee/bertamed/',
            $failed->stored_path
        );
        $this->assertTrue(Storage::disk('local')->exists($failed->stored_path));
    }
}
