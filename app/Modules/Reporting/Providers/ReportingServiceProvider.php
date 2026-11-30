<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Reporting\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Core\Contracts\PermissionDefinitionRegistryInterface;
use Modules\Payment\Contracts\HistoricalReceivableBalancesInterface;
use Modules\Reporting\Contracts\ReportDataProvider;
use Modules\Reporting\Services\CustomerOutstandingAsOfBalances;
use Modules\Reporting\Services\EloquentReportDataProvider;
use Modules\Reporting\Services\ReportingAuthorizationService;

final class ReportingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../Config/reporting.php', 'reporting');
        $this->app->bind(ReportDataProvider::class, EloquentReportDataProvider::class);
        $this->app->bind(HistoricalReceivableBalancesInterface::class, CustomerOutstandingAsOfBalances::class);
    }

    public function boot(): void
    {
        $this->app->make(PermissionDefinitionRegistryInterface::class)
            ->register('reporting', ReportingAuthorizationService::descriptions());

        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
    }
}
