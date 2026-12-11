<?php

namespace App\Providers;

use App\Services\ExcelStatus;
use App\Services\ParseService;
use App\Services\ResultStore;
use App\Services\RowParser;
use App\Services\UploadLog;
use App\Services\UploadService;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Service upload/parsing bersifat stateless; instance dibagi per request.
        $this->app->singleton(UploadLog::class);
        $this->app->singleton(ResultStore::class);
        $this->app->singleton(ExcelStatus::class);
        $this->app->singleton(RowParser::class);
        $this->app->singleton(ParseService::class);
        $this->app->singleton(UploadService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Direktif praktis untuk view: @angka($value) dan @bytes($bytes).
        Blade::directive('angka', static fn (string $expression): string => "<?php echo format_angka({$expression}); ?>");
        Blade::directive('bytes', static fn (string $expression): string => "<?php echo format_bytes((int) ({$expression})); ?>");
    }
}
