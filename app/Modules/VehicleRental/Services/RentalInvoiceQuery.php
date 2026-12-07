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

use Illuminate\Database\Eloquent\Builder;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Models\Invoice;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Models\Agreement;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\CustomerBaseCharge;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\OwnerBaseCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RentalExpenseAllocation;

final class RentalInvoiceQuery
{
    public const ADJUSTMENT = 'vehicle_rental_agreement_adjustment';

    public const CUSTOMER_RECOVERY = 'vehicle_rental_customer_recovery';

    public const CUSTOMER_CYCLE_CHART = 'vehicle_rental_customer_running_chart';

    public const OWNER_CYCLE_CHART = 'vehicle_rental_owner_cycle_chart';

    public const CYCLE_SOURCES = [
        'vehicle_rental_billing_cycle',
        'vehicle_rental_billing_cycle_supplementary',
        'vehicle_rental_billing_cycle_consolidated',
        'vehicle_rental_billing_cycle_credit_note',
    ];

    private const TYPED_AGREEMENT_SOURCES = [
        ...self::CYCLE_SOURCES,
        self::ADJUSTMENT,
        self::CUSTOMER_RECOVERY,
        self::CUSTOMER_CYCLE_CHART,
        self::OWNER_CYCLE_CHART,
        BaseChargeSource::Customer->value,
        BaseChargeSource::Owner->value,
        UsageChargeSource::Customer->value,
        UsageChargeSource::Owner->value,
        OwnerSettlementBillingService::SOURCE_TYPE,
        OwnerSettlementBillingService::CHART_SOURCE_TYPE,
        OwnerSettlementBillingService::EXPENSE_DEDUCTION_SOURCE,
    ];

    /** @return Builder<Invoice> */
    public function forContext(AgreementContext $context): Builder
    {
        return $this->whereRental($this->scoped($context));
    }

    /** @param Builder<Invoice> $invoices */
    public function whereRental(Builder $invoices): Builder
    {
        $cycles = BillingCycle::query()
            ->whereColumn('vehicle_rental_billing_cycles.tenant_id', 'invoices.tenant_id')
            ->whereColumn('vehicle_rental_billing_cycles.organization_unit_id', 'invoices.organization_unit_id');

        return $invoices->where(fn (Builder $invoice) => $invoice
            ->whereHas('sources', fn (Builder $source) => $source
                ->whereColumn('invoice_sources.organization_unit_id', 'invoices.organization_unit_id')
                ->where(fn (Builder $type) => $type->where('source_type', 'like', 'vehicle_rental_%')
                    ->orWhere('source_type', 'like', 'rental_%')))
            ->orWhereExists($this->linkedCycles($cycles)));
    }

    /** @return Builder<Invoice> */
    public function forAgreement(AgreementContext $context, Agreement $agreement): Builder
    {
        $customer = $agreement instanceof CustomerAgreement;
        $partyId = $customer ? $agreement->customer_id : $agreement->supplier_id;
        $agreementKey = $customer ? 'customer_agreement_id' : 'owner_agreement_id';
        $otherAgreements = $this->scoped($context, $agreement::class)
            ->where($customer ? 'customer_id' : 'supplier_id', $partyId)
            ->whereKeyNot($agreement->id);
        $otherIds = (clone $otherAgreements)->select('id');
        $scopedCycles = $this->cycles($context);
        $cycles = (clone $scopedCycles)->where($agreementKey, $agreement->id);
        $otherCycles = (clone $scopedCycles)->whereIn($agreementKey, $otherIds);

        $inBranch = fn (Builder $sources) => $sources->whereColumn('invoice_sources.organization_unit_id', 'invoices.organization_unit_id');
        $rentalSource = fn (Builder $sources) => $inBranch($sources)
            ->where(fn (Builder $type) => $type->where('source_type', 'like', 'vehicle_rental_%')
                ->orWhere('source_type', 'like', 'rental_%'));
        $typedMatch = fn (Builder $sources) => $this->whereTypedAgreementSources($inBranch($sources), $context, $customer, [$agreement->id]);
        $typedConflict = fn (Builder $sources) => $this->whereTypedAgreementSources($inBranch($sources), $context, $customer, $otherIds);
        $otherReferences = $otherAgreements->select('reference');
        $legacyMatch = fn (Builder $legacy) => $legacy
            ->whereDoesntHave('sources', fn (Builder $sources) => $inBranch($sources)->whereIn('source_type', self::TYPED_AGREEMENT_SOURCES))
            ->whereHas('sources', fn (Builder $sources) => $rentalSource($sources)
                ->where('source_document_number', $agreement->reference))
            ->whereDoesntHave('sources', fn (Builder $sources) => $rentalSource($sources)
                ->whereIn('source_document_number', $otherReferences));

        return $this->scoped($context)
            ->where('invoices.direction', $customer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound)
            ->where('invoices.party_type', $customer ? InvoicePartyType::Customer : InvoicePartyType::Supplier)
            ->where('invoices.party_id', $partyId)
            ->where(function (Builder $invoice) use ($scopedCycles, $cycles, $otherCycles, $typedMatch, $typedConflict, $legacyMatch): void {
                $invoice->where(fn (Builder $direct) => $direct->whereExists($this->linkedCycles($cycles))
                    ->whereNotExists($this->linkedCycles($otherCycles)))
                    ->orWhere(fn (Builder $fallback) => $fallback
                        ->whereNotExists($this->linkedCycles($scopedCycles))
                        ->where(fn (Builder $source) => $source
                            ->where(fn (Builder $typed) => $typed->whereHas('sources', $typedMatch)->whereDoesntHave('sources', $typedConflict))
                            ->orWhere($legacyMatch)));
            });
    }

    private function whereTypedAgreementSources(Builder $sources, AgreementContext $context, bool $customer, array|Builder $agreementIds): void
    {
        $agreementKey = $customer ? 'customer_agreement_id' : 'owner_agreement_id';
        $cycles = $this->cycles($context)->whereIn($agreementKey, $agreementIds)->select('id');
        $records = [
            ($customer ? BaseChargeSource::Customer : BaseChargeSource::Owner)->value => $this->scoped($context, $customer ? CustomerBaseCharge::class : OwnerBaseCharge::class)->whereIn('agreement_id', $agreementIds),
            ($customer ? UsageChargeSource::Customer : UsageChargeSource::Owner)->value => $this->scoped($context, $customer ? CustomerUsageCharge::class : OwnerUsageCharge::class)->whereIn('agreement_id', $agreementIds),
            self::ADJUSTMENT => $this->scoped($context, AgreementAdjustment::class)->whereIn($agreementKey, $agreementIds),
        ];
        if ($customer) {
            $records[self::CUSTOMER_RECOVERY] = $this->scoped($context, RentalExpenseAllocation::class)
                ->whereIn('target_customer_agreement_id', $agreementIds);
        }

        $sources->where(function (Builder $matches) use ($customer, $agreementIds, $cycles, $records): void {
            $matches->where(fn (Builder $q) => $q->whereIn('source_type', self::CYCLE_SOURCES)->whereIn('source_id', $cycles));
            foreach ($records as $type => $record) {
                $matches->orWhere(fn (Builder $q) => $q->where('source_type', $type)->whereIn('source_id', $record->select('id')));
            }
            if (! $customer) {
                $matches->orWhere(fn (Builder $q) => $q->where('source_type', OwnerSettlementBillingService::SOURCE_TYPE)
                    ->whereIn('source_id', $agreementIds));
            }
        });
    }

    public static function isLegacyAgreementSource(string $type): bool
    {
        return (str_starts_with($type, 'vehicle_rental_') || str_starts_with($type, 'rental_'))
            && ! in_array($type, self::TYPED_AGREEMENT_SOURCES, true);
    }

    public static function isTypedAgreementSource(string $type): bool
    {
        return in_array($type, self::TYPED_AGREEMENT_SOURCES, true);
    }

    private function scoped(AgreementContext $context, string $model = Invoice::class): Builder
    {
        $query = $model::query();

        return $query->where($query->qualifyColumn('tenant_id'), $context->tenantId)
            ->where($query->qualifyColumn('organization_unit_id'), $context->organizationUnitId);
    }

    private function cycles(AgreementContext $context): Builder
    {
        return BillingCycle::query()->forContext($context->tenantId, $context->organizationUnitId);
    }

    private function linkedCycles(Builder $cycles): Builder
    {
        return $cycles->select('id')->where(fn (Builder $cycle) => $cycle
            ->whereColumn('initial_invoice_id', 'invoices.id')
            ->orWhereColumn('supplementary_invoice_id', 'invoices.id')
            ->orWhereColumn('final_invoice_id', 'invoices.id'));
    }
}
