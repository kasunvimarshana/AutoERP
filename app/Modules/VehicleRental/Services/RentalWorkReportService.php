<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\VehicleRental\Services;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\TenantEntitlementReaderInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentDocumentStatus;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\Payment;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Services\UserAccessResolver;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalReservationStatus;
use Modules\VehicleRental\Enums\RentalWorkReport;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\Agreement;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RentalReservation;
use Modules\VehicleRental\Models\VehicleUse;

final class RentalWorkReportService
{
    private const PAGE_SIZE = 50;

    private const EXPORT_ROW_LIMIT = 5000;

    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly RentalCalendar $calendar,
        private readonly UserAccessResolver $access,
        private readonly TenantEntitlementReaderInterface $entitlements,
    ) {}

    public function generate(AgreementContext $context, RentalWorkReport $report, array $filters, bool $export = false): array
    {
        $this->authorization->assertReport($context);
        $now = $this->calendar->now($context);
        $earlier = (bool) ($filters['include_earlier'] ?? false);
        $from = CarbonImmutable::parse($filters['start_date'], $now->timezone)->startOfDay();
        $until = CarbonImmutable::parse($filters['end_date'], $now->timezone)->startOfDay()->addDay();

        [$query, $columns, $map, $description, $numeric] = match ($report) {
            RentalWorkReport::Reservations => $this->reservations($context, $now, $earlier ? null : $from, $until),
            RentalWorkReport::Dispatch, RentalWorkReport::Returns => $this->custody($context, $report, $now, $earlier ? null : $from, $until),
            RentalWorkReport::CustomerRenewals, RentalWorkReport::OwnerRenewals => $this->renewals(
                $context, $report === RentalWorkReport::OwnerRenewals ? AgreementKind::Owner : AgreementKind::Customer,
                $now, $earlier ? null : $filters['start_date'], $filters['end_date'],
            ),
            RentalWorkReport::CustomerBilling, RentalWorkReport::OwnerBilling => $this->billing(
                $context, $report === RentalWorkReport::OwnerBilling ? AgreementKind::Owner : AgreementKind::Customer,
                $filters['start_date'], $filters['end_date'], (bool) ($filters['unfinished_only'] ?? false),
            ),
            RentalWorkReport::Deposits => $this->deposits($context, $earlier ? null : $filters['start_date'], $filters['end_date']),
            RentalWorkReport::ExpenseRecoveries => $this->recoveries($context, $earlier ? null : $filters['start_date'], $filters['end_date']),
        };

        $pagination = null;
        if ($export) {
            $records = $query->limit(self::EXPORT_ROW_LIMIT + 1)->get();
            $total = $records->count();
            if ($total > self::EXPORT_ROW_LIMIT) {
                throw ValidationException::withMessages(['start_date' => ['The report exceeds 5,000 rows. Narrow the date range before exporting.']]);
            }
        } else {
            $total = (clone $query)->toBase()->getCountForPagination();
            $page = min((int) ($filters['page'] ?? 1), max(1, (int) ceil($total / self::PAGE_SIZE)));
            $records = $query->forPage($page, self::PAGE_SIZE)->get();
            $pagination = ['page' => $page, 'per_page' => self::PAGE_SIZE, 'total' => $total];
        }

        $dateLabel = $from->format('d/m/Y').' to '.$until->subDay()->format('d/m/Y');
        if ($earlier && in_array($report, [
            RentalWorkReport::Reservations, RentalWorkReport::Dispatch, RentalWorkReport::Returns,
            RentalWorkReport::CustomerRenewals, RentalWorkReport::OwnerRenewals, RentalWorkReport::Deposits, RentalWorkReport::ExpenseRecoveries,
        ], true)) {
            $dateLabel .= ' including earlier dates';
        }

        return [
            'header' => [
                'company_name' => TenantModel::query()->findOrFail($context->tenantId)->name,
                'report_title' => $report->title(),
                'duration' => $dateLabel,
                'report_date' => $now->format('d/m/Y H:i T'),
                'start_date' => $filters['start_date'],
            ],
            'description' => $description,
            'tables' => [[
                'title' => 'Matching records ('.$total.')',
                'columns' => $columns,
                'numeric' => array_map(static fn (int $index): bool => in_array($index, $numeric, true), array_keys($columns)),
                'rows' => $records->map($map)->all(),
            ]],
            'pagination' => $pagination,
        ];
    }

    private function reservations(AgreementContext $context, CarbonImmutable $now, ?CarbonImmutable $from, CarbonImmutable $until): array
    {
        $this->authorization->assertReservation($context, false);
        $query = RentalReservation::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereIn('status', [RentalReservationStatus::Pending, RentalReservationStatus::Confirmed])
            ->where('requested_start_at', '<', OperationalTime::database($until))
            ->when($from !== null, fn (Builder $query) => $query->where('requested_start_at', '>=', OperationalTime::database($from)))
            ->orderBy('requested_start_at')->orderBy('id');

        return [
            $query,
            ['Reservation', 'Customer', 'Requested pickup', 'Requested return', 'Status', 'Pickup timing'],
            fn (RentalReservation $row): array => [
                $row->reservation_number, $row->customer_name_snapshot,
                $this->localTimestamp($row->requested_start_at->toImmutable(), $now), $this->localTimestamp($row->requested_end_at->toImmutable(), $now),
                $row->status->label(), $row->requested_start_at < $now ? 'Past requested pickup' : 'Upcoming',
            ],
            'Pending and confirmed reservations by requested pickup date. A reservation is a request and can exist without a vehicle assignment.',
            [],
        ];
    }

    private function custody(AgreementContext $context, RentalWorkReport $report, CarbonImmutable $now, ?CarbonImmutable $from, CarbonImmutable $until): array
    {
        $this->authorization->assertUse($context, false);
        $isReturn = $report === RentalWorkReport::Returns;
        $field = $isReturn ? 'ends_at' : 'starts_at';
        $query = VehicleUse::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->where('status', $isReturn ? VehicleUseStatus::InCustody : VehicleUseStatus::Planned)
            ->with([
                'customerAgreement' => $this->branch($context),
                'ownerAgreement' => $this->branch($context),
            ])
            ->where(function (Builder $query) use ($from, $until, $field, $isReturn): void {
                $query->where(fn (Builder $dated) => $dated->where($field, '<', OperationalTime::database($until))
                    ->when($from !== null, fn (Builder $bounded) => $bounded->where($field, '>=', OperationalTime::database($from))));
                if ($isReturn) {
                    $query->orWhereNull($field);
                }
            })
            ->orderBy($field)->orderBy('id');

        return [
            $query,
            ['Vehicle', 'Customer / use', 'Customer agreement', 'Owner agreement', $isReturn ? 'Handed over' : 'Planned return',
                $isReturn ? 'Planned return' : 'Planned handover', 'Timing'],
            fn (VehicleUse $row): array => [
                $row->vehicle_label_snapshot,
                $row->customerAgreement?->party_name_snapshot ?? ($row->customer_agreement_id === null ? 'Internal use' : 'Agreement evidence unavailable'),
                $row->customerAgreement?->reference ?? '', $row->ownerAgreement?->reference ?? '',
                $this->localTimestamp($isReturn ? $row->handed_over_at : $row->ends_at, $now),
                $this->localTimestamp($row->{$field}, $now),
                match (true) {
                    $row->{$field} === null => 'No return date',
                    $row->{$field} < $now => 'Overdue',
                    default => 'Upcoming',
                },
            ],
            $isReturn
                ? 'Vehicles still in custody by planned return date. Open assignments without a planned return appear in every date range.'
                : 'Assignments still awaiting handover by planned pickup date. Completed and cancelled handovers are excluded.',
            [],
        ];
    }

    private function renewals(AgreementContext $context, AgreementKind $kind, CarbonImmutable $now, ?string $from, string $through): array
    {
        $this->authorization->assert($context, $kind, false);
        $isOwner = $kind === AgreementKind::Owner;
        $query = ($isOwner ? OwnerAgreement::query() : CustomerAgreement::query())
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('status', AgreementStatus::Active)->where('ends_on', '<=', $through)
            ->when($from !== null, fn (Builder $query) => $query->where('ends_on', '>=', $from))
            ->with(['successorAgreement' => $this->branch($context)])
            ->orderBy('ends_on')->orderBy('id');

        return [
            $query,
            ['Agreement', $isOwner ? 'Owner' : 'Customer', ...($isOwner ? ['Vehicle'] : []), 'Ends on', 'Timing', 'Successor', 'Successor status'],
            fn (Agreement $row): array => [
                $row->reference, $row->party_name_snapshot,
                ...($row instanceof OwnerAgreement ? [$row->vehicle_registration_snapshot ?: $row->vehicle_number_snapshot] : []),
                $row->ends_on->toDateString(), match ($row->ends_on->toDateString() <=> $now->toDateString()) {
                    -1 => 'Past end date',
                    0 => 'Ends today',
                    1 => 'Upcoming',
                },
                $row->successorAgreement?->reference ?? '', $this->label($row->successorAgreement?->status),
            ],
            'Active agreements with a recorded end date. A successor appears with its current status when linked through the agreement workflow.',
            [],
        ];
    }

    private function billing(AgreementContext $context, AgreementKind $kind, string $from, string $through, bool $unfinished): array
    {
        $this->authorization->assertCycleView($context, $kind);
        $agreement = $kind === AgreementKind::Owner ? 'ownerAgreement' : 'customerAgreement';
        $query = BillingCycle::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereHas($agreement, $this->branch($context))
            ->with([
                $agreement => $this->branch($context),
                'initialInvoice' => $this->branch($context),
                'finalInvoice' => $this->branch($context),
                'supplementaryInvoice' => $this->branch($context),
            ])
            ->withCount(['charts' => fn (Builder $charts) => $charts->whereHas('runningChart', $this->branch($context))])
            ->where('period_from', '<=', $through)->where('period_until', '>=', $from)
            ->when($unfinished, fn (Builder $query) => $query->whereIn('status', [
                BillingCycleStatus::Draft, BillingCycleStatus::Stage1Generated, BillingCycleStatus::Stage2Attached,
            ]))
            ->orderBy('period_until')->orderBy('id');

        return [
            $query,
            ['Cycle', 'Agreement', 'Party', 'Service from', 'Service through', 'Cycle stage', 'Charts', 'Linked documents'],
            fn (BillingCycle $row): array => [
                $row->cycle_number, $row->{$agreement}?->reference ?? '', $row->{$agreement}?->party_name_snapshot ?? '',
                $row->period_from->toDateString(), $row->period_until->toDateString(), $this->label($row->status),
                (int) $row->charts_count,
                collect([$row->initialInvoice, $row->finalInvoice, $row->supplementaryInvoice])->filter()
                    ->unique('id')->map(fn ($invoice): string => $invoice->invoice_number.' ('.$this->label($invoice->status).')')->implode(', '),
            ],
            'Recorded cycles whose service periods overlap the selected dates. '.($unfinished ? 'Showing unfinished cycles only. ' : '')
                .'The cycle stage and current statuses of linked invoices or bills are shown separately.',
            [6],
        ];
    }

    private function deposits(AgreementContext $context, ?string $from, string $through): array
    {
        $this->authorization->assert($context, AgreementKind::Customer, false);
        if (! $this->entitlements->featureEnabled($context->tenantId, TenantFeature::PAYMENT)
            || ! $this->access->can($context->actorId, $context->tenantId, PaymentPermission::PAYMENTS_VIEW)) {
            throw new AuthorizationException('Security deposits require Payment access.');
        }

        $agreements = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereColumn('id', 'payments.source_id')->whereColumn('customer_id', 'payments.party_id')->limit(1);
        $query = Payment::query()->forTenant($context->tenantId)->where('organization_unit_id', $context->organizationUnitId)
            ->where('source_type', PaymentSourceType::RentalAgreementDeposit)
            ->where('direction', PaymentDirection::Inbound)->where('party_type', AgreementKind::Customer->value)
            ->where('document_status', PaymentDocumentStatus::Approved)->where('posting_status', PaymentPostingStatus::Posted)
            ->where('payment_date', '<=', $through)->where('unapplied_amount', '>', 0)
            ->when($from !== null, fn (Builder $query) => $query->where('payment_date', '>=', $from))
            ->whereIn('source_id', CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)
                ->whereColumn('customer_id', 'payments.party_id')->select('id'))
            ->addSelect([
                'agreement_reference' => (clone $agreements)->select('reference'),
                'agreement_customer' => (clone $agreements)->select('party_name_snapshot'),
                'agreement_status' => $agreements->select('status'),
            ])->withCasts(['agreement_status' => AgreementStatus::class])->with('currency')
            ->orderBy('payment_date')->orderBy('id');

        return [
            $query,
            ['Receipt', 'Receipt date', 'Agreement', 'Customer', 'Agreement status', 'Currency', 'Received', 'Refunded', 'Unapplied'],
            fn (Payment $row): array => [
                $row->payment_number, $row->payment_date->toDateString(), $row->agreement_reference, $row->agreement_customer,
                $this->label($row->agreement_status), $row->currency_code_snapshot ?: ($row->currency?->code ?? ''),
                $row->total_amount, $row->refunded_amount, $row->unapplied_amount,
            ],
            'Posted deposit receipts with an unapplied balance today, including deposits held after an agreement closes. The dates filter original receipts. Balances include subsequent posted activity.',
            [6, 7, 8],
        ];
    }

    private function recoveries(AgreementContext $context, ?string $from, string $through): array
    {
        $this->authorization->assertExpense($context, false);
        $dates = fn ($query) => $query->where('organization_unit_id', $context->organizationUnitId)
            ->where('status', RentalExpenseStatus::Allocated)
            ->where('expense_date', '<=', $through)
            ->when($from !== null, fn (Builder $date) => $date->where('expense_date', '>=', $from));
        $expenseDate = RentalExpense::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->whereColumn('id', 'vehicle_rental_expense_allocations.expense_id')->select('expense_date');
        $query = RentalExpenseAllocation::query()->forTenant($context->tenantId)->where('organization_unit_id', $context->organizationUnitId)
            ->whereIn('allocation_type', [RentalExpenseAllocationType::CustomerRecovery, RentalExpenseAllocationType::OwnerDeduction])
            ->whereIn('status', [RentalExpenseAllocationStatus::Confirmed, RentalExpenseAllocationStatus::Invoiced])
            ->withWhereHas('expense', $dates)
            ->with([
                'targetCustomerAgreement' => $this->branch($context),
                'targetOwnerAgreement' => $this->branch($context),
                'invoice' => $this->branch($context),
            ])
            ->orderBy($expenseDate)->orderBy('id');

        return [
            $query,
            ['Expense', 'Expense date', 'Vehicle', 'Allocation', 'Agreement', 'Currency', 'Recorded amount', 'Allocation status', 'Linked document'],
            fn (RentalExpenseAllocation $row): array => [
                $row->expense->expense_number, $row->expense->expense_date->toDateString(), $row->expense->vehicle_label_snapshot,
                $row->allocation_type->label(), $row->targetCustomerAgreement?->reference ?? $row->targetOwnerAgreement?->reference ?? '',
                $row->expense->currency_code_snapshot, $row->total_amount, $row->status->label(),
                $row->invoice === null ? '' : $row->invoice->invoice_number.' ('.$this->label($row->invoice->status).')',
            ],
            'Confirmed and invoiced customer recoveries and owner deductions by original expense date. The recorded amount comes from the allocation. A linked draft document remains subject to posting.',
            [6],
        ];
    }

    private function branch(AgreementContext $context): Closure
    {
        return static fn ($query) => $query->where('organization_unit_id', $context->organizationUnitId);
    }

    private function localTimestamp(?CarbonImmutable $time, CarbonImmutable $now): string
    {
        return $time?->setTimezone($now->timezone)->format('d/m/Y H:i T') ?? '';
    }

    private function label(?BackedEnum $value): string
    {
        return $value === null ? '' : Str::headline($value->value);
    }
}
