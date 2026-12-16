<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema produksi Upload Center (laporan bulanan XLSX/CSV).
 *
 *  report_periods    : periode laporan bulanan (year, month) — unik per bulan.
 *  uploads           : satu baris per file (metadata, pemilik, periode, status).
 *  upload_attempts   : satu baris per percobaan parsing sebuah file.
 *  upload_columns    : katalog kolom per (upload, attempt, sheet).
 *  upload_rows       : arsip detail tiap row (JSON headers + values, alasan gagal).
 *  upload_row_values : proyeksi nilai tiap sel (text/angka/tanggal) agar bisa
 *                      di-SUM / GROUP BY per kolom & per periode.
 *  upload_events     : audit trail kejadian (upload, parsing, penolakan).
 *
 * Data 7.000 row/bulan → 7.000 upload_rows + ±140.000 upload_row_values
 * (20 kolom) per laporan. JSON di upload_rows tetap menjadi arsip apa adanya;
 * upload_row_values adalah turunan yang bisa di-query.
 *
 * Catatan: skema ini menggantikan skema uji sebelumnya (3 tabel tanpa kolom
 * periode/pemilik). Database lama yang sudah menjalankan migrasi ini perlu
 * dibangun ulang dengan: php artisan migrate:fresh
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_periods', function (Blueprint $table): void {
            $table->id();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('label', 32);
            $table->timestamps();

            $table->unique(['year', 'month']);
        });

        Schema::create('uploads', function (Blueprint $table): void {
            $table->id();
            $table->char('upload_id', 32)->unique();
            $table->foreignId('period_id')->nullable()->constrained('report_periods')->nullOnDelete();
            $table->string('original_name', 255);
            $table->string('extension', 16);
            $table->unsignedBigInteger('size_bytes');
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('storage_path', 255)->nullable();
            $table->string('uploaded_by', 100)->nullable();
            $table->string('status', 16)->default('STORED');
            $table->char('latest_attempt', 16)->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('success_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->text('reason')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->index('created_at');
            $table->index('status');
            $table->index(['period_id', 'status']);
            $table->index(['uploaded_by', 'created_at']);
        });

        Schema::create('upload_attempts', function (Blueprint $table): void {
            $table->id();
            $table->char('upload_id', 32);
            $table->char('attempt', 16);
            $table->string('status', 16);
            $table->unsignedInteger('total')->default(0);
            $table->unsignedInteger('expected')->nullable();
            $table->unsignedInteger('success')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->boolean('complete')->default(false);
            $table->text('reason')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->timestamps();

            $table->unique(['upload_id', 'attempt']);
            $table->index(['status', 'created_at']);
            $table->foreign('upload_id')->references('upload_id')->on('uploads')->cascadeOnDelete();
        });

        Schema::create('upload_columns', function (Blueprint $table): void {
            $table->id();
            $table->char('upload_id', 32);
            $table->char('attempt', 16);
            $table->string('sheet', 255)->default('');
            $table->unsignedSmallInteger('position');
            $table->string('name', 255);
            $table->string('normalized_name', 255);
            $table->string('inferred_type', 16)->nullable();
            $table->timestamps();

            $table->unique(['upload_id', 'attempt', 'sheet', 'position'], 'upload_columns_unique');
            $table->index(['upload_id', 'attempt', 'normalized_name'], 'upload_columns_name_index');
            $table->foreign('upload_id')->references('upload_id')->on('uploads')->cascadeOnDelete();
        });

        Schema::create('upload_rows', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('upload_pk');
            $table->char('upload_id', 32);
            $table->char('attempt', 16);
            $table->string('kind', 8);
            $table->unsignedInteger('row_number');
            $table->string('sheet', 255)->default('');
            $table->string('reason_code', 32)->default('');
            $table->string('reason', 512)->default('');
            $table->json('headers');
            $table->json('values');
            $table->timestamp('created_at')->useCurrent();

            // Index utama untuk pagination per file + status row.
            $table->index(['upload_id', 'attempt', 'kind', 'row_number'], 'upload_rows_page_index');
            // Rekap penyebab gagal (EMPTY_ROW, COLUMN_MISMATCH, ...).
            $table->index(['upload_id', 'attempt', 'kind', 'reason_code'], 'upload_rows_reason_index');
            $table->index('upload_pk');
            $table->foreign('upload_pk')->references('id')->on('uploads')->cascadeOnDelete();
        });

        Schema::create('upload_row_values', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('row_id');
            $table->unsignedBigInteger('column_id');
            $table->char('upload_id', 32);
            $table->char('attempt', 16);
            $table->text('value_text')->nullable();
            $table->decimal('value_num', 24, 6)->nullable();
            $table->date('value_date')->nullable();

            $table->index('row_id');
            $table->index('column_id');
            $table->index(['upload_id', 'attempt', 'column_id', 'value_num'], 'upload_row_values_lookup_index');
            $table->foreign('row_id')->references('id')->on('upload_rows')->cascadeOnDelete();
            $table->foreign('column_id')->references('id')->on('upload_columns')->cascadeOnDelete();
        });

        Schema::create('upload_events', function (Blueprint $table): void {
            $table->id();
            $table->char('upload_id', 32)->nullable();
            $table->char('attempt', 16)->nullable();
            $table->string('level', 8)->default('INFO');
            $table->string('event', 64);
            $table->string('message', 1024)->default('');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['upload_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_events');
        Schema::dropIfExists('upload_row_values');
        Schema::dropIfExists('upload_rows');
        Schema::dropIfExists('upload_columns');
        Schema::dropIfExists('upload_attempts');
        Schema::dropIfExists('uploads');
        Schema::dropIfExists('report_periods');
    }
};
