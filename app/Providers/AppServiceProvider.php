<?php

namespace App\Providers;

use App\Services\Import\ImportFileValidator;
use App\Services\Import\ImportService;
use App\Services\Import\ParserRegistry;
use App\Services\ProductMapping\ProductMappingService;
use App\Services\Reporting\CustomerReportService;
use App\Services\Reporting\ExcelExporter;
use App\Services\Reporting\FileRecapService;
use App\Services\Reporting\SalesReportService;
use App\Services\Transaction\FinanceService;
use App\Services\Transaction\RowApplier;
use App\Services\Transaction\StatusResolver;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ParserRegistry::class);
        $this->app->singleton(ImportFileValidator::class);
        $this->app->singleton(StatusResolver::class);
        $this->app->singleton(ProductMappingService::class);
        $this->app->singleton(FinanceService::class);
        $this->app->singleton(RowApplier::class);
        $this->app->singleton(ImportService::class);
        $this->app->singleton(SalesReportService::class);
        $this->app->singleton(CustomerReportService::class);
        $this->app->singleton(FileRecapService::class);
        $this->app->singleton(ExcelExporter::class);
    }

    public function boot(): void
    {
        Blade::directive('angka', static fn (string $expression): string => "<?php echo format_angka({$expression}); ?>");
        Blade::directive('rupiah', static fn (string $expression): string => "<?php echo format_rupiah({$expression}); ?>");
        Blade::directive('persen', static fn (string $expression): string => "<?php echo format_persen({$expression}); ?>");
    }
}
