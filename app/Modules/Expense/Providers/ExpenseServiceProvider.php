<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Expense\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Core\Contracts\PermissionDefinitionRegistryInterface;
use Modules\Expense\Constants\ExpensePermission;
use Modules\Expense\Services\ExpensePaymentMethodUsage;
use Modules\Payment\Contracts\PaymentMethodUsageInterface;

final class ExpenseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([ExpensePaymentMethodUsage::class], PaymentMethodUsageInterface::TAG);
    }

    public function boot(): void
    {
        $this->app->make(PermissionDefinitionRegistryInterface::class)
            ->register('expense', ExpensePermission::descriptions());

        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
    }
}
