<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('label', 64);
            $table->smallInteger('year');
            $table->tinyInteger('month');
            $table->timestamps();

            $table->unique(['shop_id', 'period_start', 'period_end'], 'import_periods_unique');
            $table->index(['year', 'month']);
        });

        Schema::create('import_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_period_id')->constrained('import_periods')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
            $table->foreignId('marketplace_account_id')->constrained('marketplace_accounts')->cascadeOnDelete();
            $table->string('file_type', 32);                          // order_all | cancel | failed_delivery | return
            $table->string('original_name', 255);
            $table->string('standard_name', 191);                     // order_all_YYYYMMDD_YYYYMMDD.xlsx
            $table->string('stored_path', 255);
            $table->string('extension', 10);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->char('checksum_sha256', 64)->nullable();
            $table->string('status', 16)->default('queued');          // queued|processing|completed|partial|failed
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('success_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->unsignedInteger('new_rows')->default(0);
            $table->unsignedInteger('updated_rows')->default(0);
            $table->unsignedInteger('unchanged_rows')->default(0);
            $table->boolean('is_reupload')->default(false);
            $table->foreignId('previous_file_id')->nullable()->constrained('import_files')->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('uploaded_by_name', 150)->nullable();
            $table->text('error_summary')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'file_type', 'checksum_sha256'], 'import_files_hash_idx');
            $table->index(['import_period_id', 'status'], 'import_files_period_status_idx');
            $table->index(['status', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('import_jobs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_file_id')->constrained('import_files')->cascadeOnDelete();
            $table->string('job_type', 16);                           // parse | chunk | finalize
            $table->unsignedInteger('chunk_index')->default(0);
            $table->unsignedInteger('row_start')->default(0);
            $table->unsignedInteger('row_end')->default(0);
            $table->string('status', 16)->default('pending');         // pending|running|completed|failed
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('processed_rows')->default(0);
            $table->unsignedInteger('success_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->unsignedInteger('new_rows')->default(0);
            $table->unsignedInteger('updated_rows')->default(0);
            $table->unsignedInteger('unchanged_rows')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['import_file_id', 'job_type', 'chunk_index'], 'import_jobs_unique');
            $table->index(['status', 'job_type']);
        });

        Schema::create('import_staging_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_file_id')->constrained('import_files')->cascadeOnDelete();
            $table->unsignedInteger('row_number');
            $table->unsignedInteger('chunk_index')->default(0);
            $table->string('status', 16)->default('pending');         // pending|processed|invalid|applied
            $table->string('fingerprint', 40)->nullable();            // sidik konten baris
            $table->string('line_key', 64)->nullable();               // fingerprint + nomor kemunculan
            $table->longText('raw_json')->nullable();
            $table->longText('normalized_json')->nullable();
            $table->text('error_text')->nullable();
            $table->timestamps();

            $table->index(['import_file_id', 'chunk_index'], 'staging_file_chunk_idx');
            $table->index(['import_file_id', 'status'], 'staging_file_status_idx');
        });

        Schema::create('import_errors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('import_file_id')->constrained('import_files')->cascadeOnDelete();
            $table->unsignedInteger('row_number')->nullable();
            $table->string('column_name', 150)->nullable();
            $table->string('severity', 10)->default('error');         // error | warning
            $table->string('error_code', 50);
            $table->text('message');
            $table->text('raw_value')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['import_file_id', 'severity'], 'import_errors_file_severity_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_errors');
        Schema::dropIfExists('import_staging_rows');
        Schema::dropIfExists('import_jobs');
        Schema::dropIfExists('import_files');
        Schema::dropIfExists('import_periods');
    }
};
