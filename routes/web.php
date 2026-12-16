<?php

use App\Http\Controllers\UploadCenterController;
use App\Http\Controllers\UploadController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Routes Upload Center
|--------------------------------------------------------------------------
|
| Halaman dashboard berada di "/" dan endpoint JSON tetap memakai pola
| ?action=... serta /api.php agar kompatibel dengan klien dan bookmark lama.
|
*/

Route::get('/', [UploadCenterController::class, 'index'])->name('upload-center');

// Halaman sidebar: Rekap Data Per File / Per Customer per marketplace + Log Aktivitas.
Route::get('/rekap-file/{marketplace}', [UploadCenterController::class, 'recapFile'])
    ->where('marketplace', '[a-z]+')
    ->name('recap.file');
Route::get('/rekap-customer/{marketplace}', [UploadCenterController::class, 'recapCustomer'])
    ->where('marketplace', '[a-z]+')
    ->name('recap.customer');
Route::get('/log-aktivitas', [UploadCenterController::class, 'activity'])->name('activity');

// Endpoint upload harus didaftarkan sebelum route catch-all /api/{action}.
Route::post('/api/upload', UploadController::class)
    ->middleware('throttle:60,1')
    ->name('upload.store');

Route::post('/api.php', UploadController::class)
    ->middleware('throttle:60,1')
    ->name('upload.legacy');

Route::match(['get', 'post'], '/api/{action}', function (Request $request, string $action, UploadCenterController $controller) {
    return $controller->action($request, preg_replace('/\.php$/', '', $action));
})->where('action', '[a-z]+');

Route::match(['get', 'post'], '/', function (Request $request, UploadCenterController $controller) {
    $action = $request->query('action');
    if (is_string($action) && $action !== '') {
        return $controller->action($request, $action);
    }

    return $controller->index();
});

