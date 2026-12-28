<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Fase 1 penataan storage import:
     * - path fisik mengikuti periode laporan (bukan tanggal upload),
     * - satu file berhasil terbaru menjadi versi aktif untuk kunci alami
     *   toko + akun + periode + jenis file,
     * - versi berhasil sebelumnya dan file gagal tetap tersimpan sebagai
     *   history/failed agar bisa diaudit dan diproses ulang.
     *
     * Migrasi ini hanya mengisi kolom registry. Pemindahan fisik file lama
     * dilakukan oleh perintah `imports:organize-storage` agar administrator
     * dapat memeriksa rencana pemindahannya dengan --dry-run terlebih dulu.
     */
    public function up(): void
    {
        Schema::table('import_files', function (Blueprint $table): void {
            $table->string('storage_disk', 32)->default('local')->after('stored_path');
            $table->string('storage_state', 16)->default('staging')->index('import_files_storage_state_idx')->after('storage_disk');
            $table->boolean('is_current')->default(false)->after('storage_state');
            $table->unsignedSmallInteger('period_year')->nullable()->after('is_current');
            $table->unsignedTinyInteger('period_month')->nullable()->after('period_year');
            $table->unsignedBigInteger('superseded_by_id')->nullable()->after('previous_file_id');
            $table->timestamp('superseded_at')->nullable()->after('superseded_by_id');

            $table->index(
                ['shop_id', 'marketplace_account_id', 'import_period_id', 'file_type', 'is_current'],
                'import_files_current_natural_idx'
            );
            $table->index(['period_year', 'period_month'], 'import_files_period_ym_idx');
        });

        Schema::table('import_files', function (Blueprint $table): void {
            $table->foreign('superseded_by_id')
                ->references('id')
                ->on('import_files')
                ->nullOnDelete();
        });

        $this->backfillExistingRows();
    }

    public function down(): void
    {
        Schema::table('import_files', function (Blueprint $table): void {
            $table->dropForeign(['superseded_by_id']);
            $table->dropIndex('import_files_storage_state_idx');
            $table->dropIndex('import_files_current_natural_idx');
            $table->dropIndex('import_files_period_ym_idx');
            $table->dropColumn([
                'storage_disk',
                'storage_state',
                'is_current',
                'period_year',
                'period_month',
                'superseded_by_id',
                'superseded_at',
            ]);
        });
    }

    private function backfillExistingRows(): void
    {
        $rows = DB::table('import_files as f')
            ->join('import_periods as p', 'p.id', '=', 'f.import_period_id')
            ->select([
                'f.id',
                'f.shop_id',
                'f.marketplace_account_id',
                'f.import_period_id',
                'f.file_type',
                'f.status',
                'f.created_at',
                'f.finished_at',
                'p.year',
                'p.month',
            ])
            ->orderBy('f.id')
            ->get();

        $disk = (string) config('marketplace.import.disk', 'local');

        foreach ($rows as $row) {
            DB::table('import_files')->where('id', $row->id)->update([
                'storage_disk' => $disk,
                'period_year' => (int) $row->year,
                'period_month' => (int) $row->month,
            ]);
        }

        foreach ($rows->where('status', 'failed') as $row) {
            DB::table('import_files')->where('id', $row->id)->update([
                'storage_state' => 'failed',
                'is_current' => false,
            ]);
        }

        $successful = $rows
            ->whereIn('status', ['completed', 'partial'])
            ->groupBy(fn ($row) => implode('|', [
                $row->shop_id,
                $row->marketplace_account_id,
                $row->import_period_id,
                $row->file_type,
            ]));

        foreach ($successful as $group) {
            $ordered = $group->sortBy('id')->values();

            foreach ($ordered as $index => $row) {
                $isLatest = $index === $ordered->count() - 1;
                $successor = $isLatest ? null : $ordered[$index + 1];

                DB::table('import_files')->where('id', $row->id)->update([
                    'storage_state' => $isLatest ? 'active' : 'history',
                    'is_current' => $isLatest,
                    'superseded_by_id' => $successor?->id,
                    'superseded_at' => $successor
                        ? ($successor->finished_at ?? $successor->created_at)
                        : null,
                ]);
            }
        }
    }
};
