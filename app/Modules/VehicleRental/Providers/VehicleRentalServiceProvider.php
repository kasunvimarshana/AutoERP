<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Providers;

use Illuminate\Support\ServiceProvider;
use Modules\Core\Contracts\PermissionDefinitionRegistryInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Hr\Contracts\EmployeeArchiveBlockerInterface;
use Modules\Invoice\Contracts\InvoiceDefaultPrintLayoutProviderInterface;
use Modules\Invoice\Contracts\InvoiceSourceRestorationHandlerInterface;
use Modules\Payment\Contracts\PaymentAllocationPolicyInterface;
use Modules\Payment\Contracts\PaymentReceiptAgreementReferenceInterface;
use Modules\Vehicle\Contracts\VehicleAvailabilityBlockerInterface;
use Modules\VehicleRental\Services\Invoice\RentalInvoicePrintLayoutProvider;
use Modules\VehicleRental\Services\Invoice\VehicleRentalInvoiceRestorationHandler;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\RentalDepositAllocationPolicy;
use Modules\VehicleRental\Services\RentalEmployeeArchiveBlocker;
use Modules\VehicleRental\Services\RentalPaymentAgreementReference;
use Modules\VehicleRental\Services\VehicleUseAvailabilityBlocker;

final class VehicleRentalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(VehicleUseAvailabilityBlocker::class);
        $this->app->tag([VehicleUseAvailabilityBlocker::class], VehicleAvailabilityBlockerInterface::TAG);

        $this->app->singleton(VehicleRentalInvoiceRestorationHandler::class);
        $this->app->tag([VehicleRentalInvoiceRestorationHandler::class], InvoiceSourceRestorationHandlerInterface::TAG);
        $this->app->tag([RentalInvoicePrintLayoutProvider::class], InvoiceDefaultPrintLayoutProviderInterface::TAG);
        $this->app->tag([RentalDepositAllocationPolicy::class], PaymentAllocationPolicyInterface::TAG);
        $this->app->tag([RentalPaymentAgreementReference::class], PaymentReceiptAgreementReferenceInterface::TAG);
        $this->app->tag([RentalEmployeeArchiveBlocker::class], EmployeeArchiveBlockerInterface::TAG);
    }

    public function boot(): void
    {
        $this->app->make(PermissionDefinitionRegistryInterface::class)->register(TenantFeature::VEHICLE_RENTAL, RentalAuthorization::descriptions());
        $this->loadMigrationsFrom(__DIR__.'/../Database/Migrations');
        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
    }
}
