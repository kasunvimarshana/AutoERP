<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Illuminate\Auth\Access\AuthorizationException;
use Modules\Invoice\Constants\InvoicePermission;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\IncidentPermission;
use Modules\VehicleRental\Enums\RunningChartAction;

class RentalAuthorization
{
    public const CUSTOMER_BILL = 'vehicle-rental.customer-agreements.bill';

    public const OWNER_BILL = 'vehicle-rental.owner-agreements.bill';

    public const CHART_VIEW = 'vehicle-rental.running-charts.view';

    public const CHART_MANAGE = 'vehicle-rental.running-charts.manage';

    public const CHART_FINALIZE = 'vehicle-rental.running-charts.finalize';

    public const CHART_REVERSE = 'vehicle-rental.running-charts.reverse';

    public const USE_VIEW = 'vehicle-rental.vehicle-use.view';

    public const USE_MANAGE = 'vehicle-rental.vehicle-use.manage';

    public const CUSTOMER_VIEW = 'vehicle-rental.customer-agreements.view';

    public const CUSTOMER_MANAGE = 'vehicle-rental.customer-agreements.manage';

    public const OWNER_VIEW = 'vehicle-rental.owner-agreements.view';

    public const OWNER_MANAGE = 'vehicle-rental.owner-agreements.manage';

    public const RESERVATION_VIEW = 'vehicle-rental.reservations.view';

    public const RESERVATION_MANAGE = 'vehicle-rental.reservations.manage';

    public const FINANCE_VIEW = 'vehicle-rental.finance.view';

    public const FINANCE_MANAGE = 'vehicle-rental.finance.manage';

    public const EXPENSE_VIEW = 'vehicle-rental.expenses.view';

    public const EXPENSE_MANAGE = 'vehicle-rental.expenses.manage';

    public const DASHBOARD_VIEW = 'vehicle-rental.dashboard.view';

    public const REPORT_VIEW = 'vehicle-rental.reports.view';

    public function __construct(private readonly UserAccessResolver $access) {}

    public static function descriptions(): array
    {
        return [
            IncidentPermission::View->value => 'View Rental incident evidence and history.',
            IncidentPermission::Record->value => 'Record immutable Rental incident evidence.',
            IncidentPermission::Review->value => 'Confirm or reject Rental incident evidence without creating charges.',
            self::CUSTOMER_BILL => 'Create customer rental invoice drafts.',
            self::OWNER_BILL => 'Create owner rental payable drafts.',
            self::CHART_VIEW => 'View Running Chart evidence.',
            self::CHART_MANAGE => 'Create and edit draft Running Charts.',
            self::CHART_FINALIZE => 'Finalize physical usage evidence.',
            self::CHART_REVERSE => 'Reverse finalized physical usage evidence.',
            self::USE_VIEW => 'View assigned vehicles and custody history.',
            self::USE_MANAGE => 'Plan, hand over, return and cancel vehicle use.',
            self::CUSTOMER_VIEW => 'View customer rental agreements.',
            self::CUSTOMER_MANAGE => 'Create, edit drafts, activate and close customer rental agreements.',
            self::OWNER_VIEW => 'View owner rental agreements.',
            self::OWNER_MANAGE => 'Create, edit drafts, activate and close owner rental agreements.',
            self::RESERVATION_VIEW => 'View rental reservations.',
            self::RESERVATION_MANAGE => 'Create, edit, transition, and convert rental reservations.',
            self::FINANCE_VIEW => 'View vehicle finance agreements and installment schedules.',
            self::FINANCE_MANAGE => 'Create and activate vehicle finance agreements and generate payable invoices.',
            self::EXPENSE_VIEW => 'View vehicle rental expenses and allocations.',
            self::EXPENSE_MANAGE => 'Record, approve, allocate, and reverse vehicle rental expenses.',
            self::DASHBOARD_VIEW => 'View the vehicle rental operational overview dashboard.',
            self::REPORT_VIEW => 'View vehicle rental operational and financial reports.',
        ];
    }

    public function assertIncident(AgreementContext $context, IncidentPermission $permission): void
    {
        if (! $this->access->can($context->actorId, $context->tenantId, $permission->value)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission->value);
        }
    }

    public function assert(AgreementContext $context, AgreementKind $kind, bool $write): void
    {
        $permission = match ($kind) {
            AgreementKind::Customer => $write ? self::CUSTOMER_MANAGE : self::CUSTOMER_VIEW,
            AgreementKind::Owner => $write ? self::OWNER_MANAGE : self::OWNER_VIEW,
        };
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertBilling(AgreementContext $context, AgreementKind $kind): void
    {
        $permission = $kind === AgreementKind::Customer ? self::CUSTOMER_BILL : self::OWNER_BILL;
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertInvoicePosting(AgreementContext $context): void
    {
        foreach ([InvoicePermission::APPROVE, InvoicePermission::POST] as $permission) {
            if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
                throw new AuthorizationException('Posting this rental document requires permission: '.$permission);
            }
        }
    }

    public function canViewOrBillCycle(AgreementContext $context, AgreementKind $kind): bool
    {
        $viewPerm = $kind === AgreementKind::Customer ? self::CUSTOMER_VIEW : self::OWNER_VIEW;
        $billPerm = $kind === AgreementKind::Customer ? self::CUSTOMER_BILL : self::OWNER_BILL;

        return $this->access->can($context->actorId, $context->tenantId, $viewPerm)
            || $this->access->can($context->actorId, $context->tenantId, $billPerm);
    }

    public function assertCycleView(AgreementContext $context, AgreementKind $kind): void
    {
        if (! $this->canViewOrBillCycle($context, $kind)) {
            $viewPerm = $kind === AgreementKind::Customer ? self::CUSTOMER_VIEW : self::OWNER_VIEW;
            throw new AuthorizationException('This Rental action requires permission: '.$viewPerm);
        }
    }

    public function assertUse(AgreementContext $context, bool $write): void
    {
        $permission = $write ? self::USE_MANAGE : self::USE_VIEW;
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertChart(AgreementContext $context, RunningChartAction $action, bool $write): void
    {
        $permission = ! $write ? self::CHART_VIEW : match ($action) {
            RunningChartAction::Finalize => self::CHART_FINALIZE,
            RunningChartAction::Reverse => self::CHART_REVERSE,
            default => self::CHART_MANAGE,
        };
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertReservation(AgreementContext $context, bool $write): void
    {
        $permission = $write ? self::RESERVATION_MANAGE : self::RESERVATION_VIEW;
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertFinance(AgreementContext $context, bool $write): void
    {
        $permission = $write ? self::FINANCE_MANAGE : self::FINANCE_VIEW;
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertExpense(AgreementContext $context, bool $write): void
    {
        $permission = $write ? self::EXPENSE_MANAGE : self::EXPENSE_VIEW;
        if (! $this->access->can($context->actorId, $context->tenantId, $permission)) {
            throw new AuthorizationException('This Rental action requires permission: '.$permission);
        }
    }

    public function assertReport(AgreementContext $context): void
    {
        if (! $this->access->can($context->actorId, $context->tenantId, self::REPORT_VIEW)
            && ! $this->access->can($context->actorId, $context->tenantId, self::DASHBOARD_VIEW)
            && ! $this->access->can($context->actorId, $context->tenantId, self::CUSTOMER_VIEW)
            && ! $this->access->can($context->actorId, $context->tenantId, self::USE_VIEW)
            && ! $this->access->can($context->actorId, $context->tenantId, self::CHART_VIEW)) {
            throw new AuthorizationException('This Rental action requires report viewing permission.');
        }
    }

    public function assertDashboard(AgreementContext $context): void
    {
        if (! $this->access->can($context->actorId, $context->tenantId, self::DASHBOARD_VIEW)
            && ! $this->access->can($context->actorId, $context->tenantId, self::CUSTOMER_VIEW)
            && ! $this->access->can($context->actorId, $context->tenantId, self::USE_VIEW)) {
            throw new AuthorizationException('This Rental action requires permission: '.self::DASHBOARD_VIEW);
        }
    }
}
