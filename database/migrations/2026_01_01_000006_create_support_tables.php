<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Guard per tabel: aman dijalankan ulang. Database lama yang mencatat
        // migrasi ini pada versi SEBELUM tabel/kolom pajak ditambahkan — atau
        // yang gagal di tengah jalan — dilengkapi oleh 000007 yang memanggil
        // up() ini. (Migrasi yang sudah diedit tidak pernah dijalankan ulang
        // oleh `php artisan migrate` biasa.)
        if (! Schema::hasTable('jobs')) {
            Schema::create('jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('queue', 100)->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        }

        if (! Schema::hasTable('failed_jobs')) {
            Schema::create('failed_jobs', function (Blueprint $table): void {
                $table->id();
                $table->string('uuid', 191)->unique();
                $table->text('connection');
                $table->text('queue');
                $table->longText('payload');
                $table->longText('exception');
                $table->timestamp('failed_at')->useCurrent();
            });
        }

        if (! Schema::hasTable('activity_logs')) {
            Schema::create('activity_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_name', 150)->nullable();
                $table->string('role', 32)->nullable();
                $table->string('action', 64); // login, logout, upload_file, reupload, import_completed, import_failed, product_mapping, data_change, export_report, ...
                $table->string('subject_type', 100)->nullable();
                $table->unsignedBigInteger('subject_id')->nullable();
                $table->text('description')->nullable();
                $table->json('meta')->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['action', 'created_at']);
                $table->index(['user_id', 'created_at']);
                $table->index('created_at');
            });
        }

        // Konfigurasi jenis pajak & tarif (diisi setelah aturan akuntansi disetujui).
        // DIBUAT SEBELUM transaction_financials: MySQL menolak CREATE TABLE dengan
        // FK ke tabel yang belum ada.
        if (! Schema::hasTable('tax_configurations')) {
            Schema::create('tax_configurations', function (Blueprint $table): void {
                $table->id();
                $table->string('name', 150);
                $table->string('tax_type', 50);               // mis. ppn, pph_final, lainnya
                $table->decimal('rate', 8, 4)->nullable();    // persen, nullable sampai ditetapkan
                $table->string('base_component', 50)->nullable(); // komponen dasar pengenaan (net_amount dll.)
                $table->date('effective_from')->nullable();
                $table->date('effective_to')->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['tax_type', 'is_active']);
            });
        }

        // Komponen nilai keuangan per transaksi (fondasi laporan pajak).
        // Kolom nullable: hanya diisi bila sumber data tersedia.
        if (! Schema::hasTable('transaction_financials')) {
            Schema::create('transaction_financials', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('sales_order_id')->unique()->constrained('sales_orders')->cascadeOnDelete();
                $table->decimal('sales_amount', 18, 2)->nullable();       // nilai penjualan
                $table->decimal('discount_amount', 18, 2)->nullable();    // diskon
                $table->decimal('cancelled_amount', 18, 2)->nullable();   // pembatalan
                $table->decimal('refund_amount', 18, 2)->nullable();      // pengembalian dana
                $table->decimal('marketplace_fee', 18, 2)->nullable();    // biaya marketplace (butuh data settlement)
                $table->decimal('admin_fee', 18, 2)->nullable();          // biaya administrasi
                $table->decimal('compensation_amount', 18, 2)->nullable();// kompensasi
                $table->decimal('net_amount', 18, 2)->nullable();         // nilai bersih transaksi
                $table->decimal('tax_base', 18, 2)->nullable();           // dasar pengenaan pajak
                $table->decimal('tax_payable', 18, 2)->nullable();        // pajak terutang
                $table->foreignId('tax_configuration_id')->nullable()->constrained('tax_configurations')->nullOnDelete();
                $table->string('source', 32)->default('calculated');
                $table->timestamps();
            });
        }

        // Upgrade kolom: database lama bisa memiliki transaction_financials
        // dari versi sebelum kolom era pajak ditambahkan.
        if (Schema::hasTable('transaction_financials')) {
            if (! Schema::hasColumn('transaction_financials', 'tax_configuration_id')) {
                Schema::table('transaction_financials', function (Blueprint $table): void {
                    $table->unsignedBigInteger('tax_configuration_id')->nullable();
                });
                // SQLite tidak mendukung ALTER ADD CONSTRAINT; FK hanya di MySQL.
                if (DB::getDriverName() === 'mysql') {
                    Schema::table('transaction_financials', function (Blueprint $table): void {
                        $table->foreign('tax_configuration_id')
                            ->references('id')->on('tax_configurations')->nullOnDelete();
                    });
                }
            }
            if (! Schema::hasColumn('transaction_financials', 'source')) {
                Schema::table('transaction_financials', function (Blueprint $table): void {
                    $table->string('source', 32)->default('calculated');
                });
            }
        }

        // Data settlement/laporan keuangan marketplace — struktur mengikuti
        // file settlement Shopee yang BELUM tersedia; disimpan generik (JSON)
        // sampai format resmi dikonfirmasi. Tidak dipakai untuk menghitung apa pun
        // sebelum aturan akuntansi ditetapkan.
        if (! Schema::hasTable('settlement_entries')) {
            Schema::create('settlement_entries', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('shop_id')->constrained('shops')->cascadeOnDelete();
                $table->foreignId('marketplace_account_id')->constrained('marketplace_accounts')->cascadeOnDelete();
                $table->foreignId('import_file_id')->nullable()->constrained('import_files')->nullOnDelete();
                $table->string('settlement_no', 100)->nullable();
                $table->string('order_no', 64)->nullable();
                $table->date('settlement_date')->nullable();
                $table->string('entry_type', 64)->nullable();
                $table->decimal('amount', 18, 2)->default(0);
                $table->json('payload')->nullable();
                $table->timestamps();

                $table->index(['shop_id', 'settlement_date']);
                $table->index('order_no');
            });
        }

        // Pengaturan aplikasi (key-value).
        if (! Schema::hasTable('settings')) {
            Schema::create('settings', function (Blueprint $table): void {
                $table->id();
                $table->string('key', 100)->unique();
                $table->text('value')->nullable();
                $table->string('group', 50)->default('general');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('settlement_entries');
        Schema::dropIfExists('tax_configurations');
        Schema::dropIfExists('transaction_financials');
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('jobs');
    }
};
