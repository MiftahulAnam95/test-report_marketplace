<?php

use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Import\ImportController;
use App\Http\Controllers\ProductMapping\ProductMappingController;
use App\Http\Controllers\Report\ActivityLogController;
use App\Http\Controllers\Report\RecapCustomerController;
use App\Http\Controllers\Report\RecapFileController;
use App\Http\Controllers\Report\TaxReportController;
use App\Http\Controllers\Report\TransactionReportController;
use App\Http\Controllers\Settings\SettingsController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Routes Marketplace Sales Management System
|--------------------------------------------------------------------------
| Login dinonaktifkan sementara (menunggu SSO) → tidak ada rute /login dan
| /logout. Middleware global UseLocalUser memasang pengguna lokal sementara
| (Super Admin) bila belum ada yang terautentikasi, sehingga semua halaman
| dapat dibuka tanpa langkah login. Hak kelola (upload, mapping, hapus record,
| pengaturan) tetap dibatasi middleware role dan siap dipakai SSO nanti.
*/

Route::middleware(['role'])->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');

    // Upload File & Hasil Parsing
    Route::get('/upload', [ImportController::class, 'create'])->name('imports.create');
    Route::post('/upload', [ImportController::class, 'store'])->middleware('role:super_admin,admin_operational')->name('imports.store');
    Route::get('/hasil-parsing', [ImportController::class, 'index'])->name('imports.index');
    Route::get('/hasil-parsing/{importFile}', [ImportController::class, 'show'])->name('imports.show');
    Route::get('/hasil-parsing/{importFile}/progress', [ImportController::class, 'progress'])->name('imports.progress');
    Route::get('/hasil-parsing/{importFile}/errors', [ImportController::class, 'errors'])->name('imports.errors');
    Route::get('/hasil-parsing/{importFile}/errors/export', [ImportController::class, 'exportErrors'])->name('imports.errors.export');
Route::get('/hasil-parsing/{importFile}/download', [ImportController::class, 'download'])->name('imports.download');
    Route::delete('/hasil-parsing/{importFile}', [ImportController::class, 'destroy'])->middleware('role:super_admin,admin_operational')->name('imports.destroy');

    // Dashboard Transaksi & daftar transaksi
    Route::get('/dashboard-transaksi', [TransactionReportController::class, 'dashboard'])->name('transactions.dashboard');
    Route::get('/transaksi', [TransactionReportController::class, 'index'])->name('transactions.index');
    Route::get('/transaksi/export', [TransactionReportController::class, 'export'])->name('transactions.export');
    Route::get('/transaksi/{order}', [TransactionReportController::class, 'show'])->whereNumber('order')->name('transactions.show');
    Route::get('/transaksi/{order}/export', [TransactionReportController::class, 'exportOrder'])->whereNumber('order')->name('transactions.export.order');

    // Rekap
    Route::get('/rekap-file', [RecapFileController::class, 'index'])->name('recap.file');
    Route::get('/rekap-file/export', [RecapFileController::class, 'export'])->name('recap.file.export');
    Route::get('/rekap-file/transaksi', [RecapFileController::class, 'transactions'])->name('recap.file.transactions');
    Route::get('/rekap-file/history/{file}', [RecapFileController::class, 'history'])->name('recap.file.history');
    Route::delete('/rekap-file/{file}', [RecapFileController::class, 'destroy'])->middleware('role:super_admin,admin_operational')->name('recap.file.destroy');
    Route::get('/rekap-customer', [RecapCustomerController::class, 'index'])->name('recap.customer');
    Route::get('/rekap-customer/detail', [RecapCustomerController::class, 'detail'])->name('recap.customer.detail');
    Route::get('/rekap-customer/export', [RecapCustomerController::class, 'export'])->name('recap.customer.export');

    // Mapping Produk
    Route::get('/mapping-produk', [ProductMappingController::class, 'index'])->name('mapping.index');
    Route::get('/mapping-produk/cari-produk', [ProductMappingController::class, 'searchWebsiteProducts'])->name('mapping.search');
    Route::put('/mapping-produk/{mapping}', [ProductMappingController::class, 'update'])->middleware('role:super_admin,admin_operational')->name('mapping.update');

    // Laporan Pajak (fondasi)
    Route::get('/laporan-pajak', [TaxReportController::class, 'index'])->name('tax.index');

    // Log Aktivitas
    Route::get('/log-aktivitas', [ActivityLogController::class, 'index'])->name('activity.index');

    // Pengaturan
    Route::get('/pengaturan', [SettingsController::class, 'index'])->name('settings.index');
    Route::middleware('role:super_admin')->group(function (): void {
        Route::post('/pengaturan/pengguna', [SettingsController::class, 'storeUser'])->name('settings.users.store');
        Route::put('/pengaturan/pengguna/{user}', [SettingsController::class, 'updateUser'])->name('settings.users.update');
    });
    Route::middleware('role:super_admin,admin_operational')->group(function (): void {
        Route::post('/pengaturan/pajak', [SettingsController::class, 'storeTax'])->name('settings.tax.store');
        Route::post('/pengaturan/pajak/{config}/nonaktif', [SettingsController::class, 'deactivateTax'])->name('settings.tax.deactivate');
        Route::put('/pengaturan/aplikasi', [SettingsController::class, 'updateSetting'])->name('settings.app.update');
    });
});
