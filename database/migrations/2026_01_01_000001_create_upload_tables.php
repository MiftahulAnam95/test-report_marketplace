<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema Upload Center.
 *
 *  uploads         : satu baris per file yang diunggah (metadata + ringkasan).
 *  upload_attempts : satu baris per percobaan parsing sebuah file.
 *  upload_rows     : detail setiap row hasil parsing (bisa ratusan ribu baris).
 *
 * Detail row disimpan sebagai kolom JSON agar jumlah kolom tetap stabil
 * walaupun header file berbeda-beda, dan tetap bisa dicari lewat index
 * (upload_id, kind, row_number).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('uploads', function (Blueprint $table): void {
            $table->id();
            $table->char('upload_id', 32)->unique();
            $table->string('original_name', 255);
            $table->string('extension', 16);
            $table->unsignedBigInteger('size_bytes');
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('status', 16)->default('STORED');
            $table->char('latest_attempt', 16)->nullable();
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('success_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->text('reason')->nullable();
            $table->timestamps();

            $table->index('created_at');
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
            $table->timestamps();

            $table->unique(['upload_id', 'attempt']);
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
            $table->string('reason', 512)->default('');
            $table->json('headers');
            $table->json('values');
            $table->timestamp('created_at')->useCurrent();

            // Index utama untuk pagination per file + status row.
            $table->index(['upload_id', 'attempt', 'kind', 'row_number'], 'upload_rows_page_index');
            $table->foreign('upload_pk')->references('id')->on('uploads')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_rows');
        Schema::dropIfExists('upload_attempts');
        Schema::dropIfExists('uploads');
    }
};
