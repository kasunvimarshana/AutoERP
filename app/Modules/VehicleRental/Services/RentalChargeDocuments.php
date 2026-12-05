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

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Core\Services\DecimalMath;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Idempotency\Enums\IdempotencyStatus;
use Modules\Idempotency\Services\IdempotencyService;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoiceSourceData;
use Modules\Invoice\DTOs\InvoiceSourceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceBalanceUpdater;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\InvoiceSourceService;
use Modules\Invoice\Services\InvoiceStatusService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAdjustmentCategory;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\AgreementAdjustmentType;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BillingCycleMode;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\MileagePolicy;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Models\Agreement;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\RentalCharge;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RentalChargeDocuments
{
    private const WHOLE_CHARGE = '1.000000';

    private const FIRST_LINE = 1;

    private const ACTIVE_CHARGE_DOCUMENT = 'An active document already bills one of the selected charges. Review its billing history first.';

    public function __construct(
        private readonly TaxedSourceInvoiceFactory $factory,
        private readonly InvoiceCreationService $invoices,
        private readonly InvoiceSourceService $sources,
        private readonly InvoiceStatusService $invoiceStatusService,
        private readonly InvoiceBalanceUpdater $balanceUpdater,
        private readonly DecimalMath $math,
        private readonly RentalCalendar $calendar,
        private readonly OwnerSettlementBillingService $ownerSettlements,
        private readonly RentalInvoiceQuery $rentalInvoices,
        private readonly RentalAuthorization $authorization,
        private readonly RentalUsagePricing $usagePricing,
        private readonly AgreementService $agreements,
        private readonly IdempotencyService $idempotency,
    ) {}

    public function issue(AgreementKind $kind, AgreementContext $context, Agreement $agreement, RentalCharge $charge, string $sourceType, string $description, array $data): Invoice
    {
        $this->assertCommercialCoverage($agreement, $charge, $context);

        $customer = $kind === AgreementKind::Customer;
        [$from, $until] = $this->commercialPeriod($charge, $context);
        if ($customer && $charge->component === MileagePolicy::COMPONENT) {
            $this->assertCustomerMileagePoolAvailable($context, $agreement, $charge->period_from, $charge->period_until);
        }
        $cycleAlreadyCoversCharge = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where($customer ? 'customer_agreement_id' : 'owner_agreement_id', $agreement->id)
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->where('period_from', '<=', $until)
            ->where('period_until', '>=', $from)
            ->exists();
        if ($cycleAlreadyCoversCharge) {
            throw new ConflictHttpException('A billing cycle already covers this charge period. Manage the charge from that billing cycle.');
        }
        if (! $customer) {
            $this->ownerSettlements->assertNoLiveSettlement($context, $agreement->id, $from, $until);
        }
        $quantity = self::WHOLE_CHARGE;
        $unitPrice = (string) $charge->amount;
        $metadata = ['rental_category' => 'base'];
        if ($sourceType === UsageChargeSource::forKind($kind)->value) {
            [$quantity, $unitPrice, $metadata] = $this->usageLine($charge);
        }
        $source = new CreateInvoiceData(tenantId: $context->tenantId, organizationUnitId: $context->organizationUnitId,
            invoiceType: $customer ? InvoiceType::Sales : InvoiceType::Purchase, direction: $customer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound,
            invoiceDate: $data['invoice_date'], dueDate: $data['due_date'] ?? null, currencyId: $agreement->currency_id, exchangeRate: $data['exchange_rate'],
            partyType: $customer ? InvoicePartyType::Customer->value : InvoicePartyType::Supplier->value,
            partyId: $customer ? $agreement->customer_id : $agreement->supplier_id, createdBy: $context->actorId,
            supplyPeriodStart: $from, supplyPeriodEnd: $until,
            lines: [new InvoiceLineData(lineNumber: self::FIRST_LINE, description: $description, quantity: $quantity,
                unitPrice: $unitPrice, lineType: InvoiceLineType::Service, sourceLineType: $sourceType, sourceLineId: $charge->id, metadata: $metadata)],
            sources: [new InvoiceSourceData(tenantId: $context->tenantId, organizationUnitId: $context->organizationUnitId, sourceType: $sourceType, sourceId: $charge->id,
                sourceDocumentNumber: $agreement->reference, sourceDocumentDate: $charge->period_from, sourceSubtotal: $charge->amount, sourceGrandTotal: $charge->amount)],
            sourceLines: [new InvoiceSourceLineData(tenantId: $context->tenantId, organizationUnitId: $context->organizationUnitId, sourceType: $sourceType, sourceId: $charge->id,
                sourceLineType: $sourceType, sourceLineId: $charge->id, sourceQuantity: self::WHOLE_CHARGE, invoicedQuantity: self::WHOLE_CHARGE,
                sourceUnitPrice: $charge->amount, sourceLineTotal: $charge->amount, invoicedLineTotal: $charge->amount)]);

        return $this->invoices->create($this->factory->prepare($source,
            $customer ? FinancePostingProfileCode::CustomerRentalInvoice : FinancePostingProfileCode::SupplierRentalInvoice,
            $customer ? FinanceAccountRoleCode::RentalRevenue : FinanceAccountRoleCode::RentalExpense));
    }

    public function assertCustomerMileagePoolAvailable(AgreementContext $context, Agreement $agreement, string $from, string $until): void
    {
        $cycleExists = BillingCycle::query()
            ->forContext($context->tenantId, $context->organizationUnitId)
            ->where('customer_agreement_id', $agreement->id)
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->where('period_from', '<=', $until)
            ->where('period_until', '>=', $from)
            ->where(fn ($cycles) => $cycles->where('billing_mode', BillingCycleMode::WithRunningChart)->orWhereHas('charts'))
            ->exists();
        if ($cycleExists) {
            throw new ConflictHttpException('A chart-based billing cycle overlaps this mileage allowance period. Manage the mileage from that billing cycle.');
        }
    }

    public function assertCustomerMileageDocumentsAvailable(AgreementContext $context, int $agreementId, string $from, string $until): void
    {
        if ($this->hasLiveCustomerMileageDocument($context, $agreementId, $from, $until)) {
            throw new ConflictHttpException(self::ACTIVE_CHARGE_DOCUMENT);
        }
    }

    public function hasLiveCustomerMileageDocument(AgreementContext $context, int $agreementId, string $from, string $until): bool
    {
        $chargeIds = CustomerUsageCharge::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->where('agreement_id', $agreementId)
            ->where('component', MileagePolicy::COMPONENT)
            ->whereNull('voided_at')
            ->where('period_from', '<=', $until)
            ->where('period_until', '>=', $from)
            ->pluck('id')->all();

        return $this->liveChargeIds($context, UsageChargeSource::Customer->value, $chargeIds) !== [];
    }

    /** @return array{string, string, array<string, string>} */
    private function usageLine(RentalCharge $charge): array
    {
        ['quantity' => $quantity, 'rate' => $rate, 'unit' => $unit, 'formula' => $formula, 'category' => $category] =
            $this->usagePricing->assessed($charge);
        $metadata = ['rental_category' => $category, 'rental_formula' => $formula];
        if ($this->math->isPositive($quantity)
            && $this->math->compare($this->math->mul($quantity, $rate), (string) $charge->amount) === 0) {
            return [$quantity, $rate, [...$metadata, 'rental_unit' => $unit]];
        }

        return [self::WHOLE_CHARGE, (string) $charge->amount, $metadata];
    }

    /** @param list<int> $chargeIds */
    public function assertChargesHaveNoLiveDocuments(AgreementContext $context, string $sourceType, array $chargeIds): void
    {
        if ($this->liveChargeIds($context, $sourceType, $chargeIds) !== []) {
            throw new ConflictHttpException(self::ACTIVE_CHARGE_DOCUMENT);
        }
    }

    /**
     * @param  list<int>  $chargeIds
     * @return list<int>
     */
    public function liveChargeIds(AgreementContext $context, string $sourceType, array $chargeIds): array
    {
        if ($chargeIds === []) {
            return [];
        }
        $documents = $this->sources->documents($context->tenantId, $context->organizationUnitId, $sourceType, $chargeIds);
        $liveChargeIds = [];
        foreach ($documents as $chargeId => $chargeDocuments) {
            foreach ($chargeDocuments as $document) {
                if (! in_array($document['status'], [InvoiceStatus::Cancelled->value, InvoiceStatus::Void->value, InvoiceStatus::Reversed->value], true)) {
                    $liveChargeIds[] = (int) $chargeId;
                    break;
                }
            }
        }

        return $liveChargeIds;
    }

    public function createAdjustment(AgreementKind $kind, AgreementContext $context, int $agreementId, array $input): Invoice
    {
        $this->authorization->assertBilling($context, $kind);
        $data = $this->adjustmentInput($input, $context);
        $agreement = $this->agreements->find($kind, $context, $agreementId);
        if (isset($data['target_invoice_id'])) {
            $this->authorization->assertInvoicePosting($context);
        }

        return DB::transaction(function () use ($kind, $context, $agreement, $data): Invoice {
            $record = null;
            $key = trim((string) ($data['idempotency_key'] ?? ''));
            if ($key !== '') {
                $hash = hash('sha256', json_encode([$context->actorId, $kind->value, $agreement->id, $data], JSON_THROW_ON_ERROR));
                $record = $this->idempotency->acquire(
                    $context->tenantId, $context->organizationUnitId, 'vehicle-rental.agreement.adjustment',
                    hash('sha256', $key), $hash, createdBy: $context->actorId,
                );
                if ($record->status === IdempotencyStatus::Completed) {
                    return $this->rentalInvoices->forAgreement($context, $agreement)->findOrFail($record->document_ids['invoice_id']);
                }
                if (! $record->wasRecentlyCreated) {
                    throw new ConflictHttpException('This adjustment request is still being processed.');
                }
            }

            $lockedAgreement = $agreement->newQuery()->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()->findOrFail($agreement->id);
            $this->assertAgreement($lockedAgreement, (int) $data['expected_version']);
            $invoice = $this->issueAdjustment($kind, $context, $lockedAgreement, $data['adjustment_type'], $data['amount'], $data['reason'], $data);
            if ($record !== null) {
                $result = ['invoice_id' => $invoice->id];
                $this->idempotency->complete($record, $result, $result);
            }

            return $invoice;
        }, 3);
    }

    public function issueAdjustment(
        AgreementKind $kind,
        AgreementContext $context,
        Agreement $agreement,
        string $adjustmentType,
        string $amount,
        string $reason,
        array $data,
    ): Invoice {
        $customer = $kind === AgreementKind::Customer;
        $isCredit = $adjustmentType === 'credit_note';
        $invoiceType = $isCredit ? InvoiceType::Credit : InvoiceType::Debit;
        $direction = $customer ? InvoiceDirection::Outbound : InvoiceDirection::Inbound;
        $partyType = $customer ? InvoicePartyType::Customer->value : InvoicePartyType::Supplier->value;
        $partyId = $customer ? $agreement->customer_id : $agreement->supplier_id;
        $sourceType = RentalInvoiceQuery::ADJUSTMENT;

        $targetInvoiceId = isset($data['target_invoice_id']) && is_numeric($data['target_invoice_id'])
            ? (int) $data['target_invoice_id']
            : null;

        $targetInvoice = null;
        if ($targetInvoiceId !== null) {
            if (! $isCredit) {
                throw ValidationException::withMessages(['target_invoice_id' => ['Only a credit note can be applied to an existing document.']]);
            }
            $this->authorization->assertInvoicePosting($context);
            $targetInvoice = $this->rentalInvoices->forAgreement($context, $agreement)
                ->where('invoice_type', '!=', InvoiceType::Credit)
                ->where('currency_id', $agreement->currency_id)
                ->whereIn('status', [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid])
                ->with('balance')
                ->lockForUpdate()
                ->find($targetInvoiceId);
            if ($targetInvoice === null) {
                throw ValidationException::withMessages(['target_invoice_id' => ['Select an open posted document in this agreement currency.']]);
            }
            $targetRemaining = (string) ($targetInvoice->balance?->remaining_amount ?? $targetInvoice->balance_due);
            if (! $this->math->isPositive($targetRemaining)) {
                throw ValidationException::withMessages(['target_invoice_id' => ['The selected document no longer has an open balance.']]);
            }
            if ($data['invoice_date'] < $targetInvoice->invoice_date->toDateString()) {
                throw ValidationException::withMessages(['invoice_date' => ['The credit note date cannot precede the applied invoice date.']]);
            }
        }

        $adjustment = new AgreementAdjustment;
        $adjustment->tenant_id = $context->tenantId;
        $adjustment->organization_unit_id = $context->organizationUnitId;
        if ($customer) {
            $adjustment->customer_agreement_id = $agreement->id;
        } else {
            $adjustment->owner_agreement_id = $agreement->id;
        }
        $adjustment->adjustment_type = AgreementAdjustmentType::from($adjustmentType);
        $adjustment->category = isset($data['category']) ? AgreementAdjustmentCategory::tryFrom($data['category']) ?? AgreementAdjustmentCategory::Other : AgreementAdjustmentCategory::Other;
        $adjustment->status = AgreementAdjustmentStatus::Draft;
        $adjustment->amount = $amount;
        $adjustment->original_amount = $amount;
        $adjustment->tax_amount = '0.000000';
        $adjustment->reason = trim($reason);
        $adjustment->actor_id = $context->actorId;
        $adjustment->authorized_by_user_id = $context->actorId;
        $adjustment->authorized_at = now();
        $adjustment->row_version = AgreementFields::INITIAL_VERSION;
        $adjustment->save();

        $adjustmentSourceId = (int) $adjustment->id;
        $description = ($isCredit ? 'Credit Note' : 'Debit Note').' · '.$agreement->reference.($targetInvoice ? ' · (Against '.$targetInvoice->invoice_number.')' : '').' · '.trim($reason);
        $notes = trim($reason).($targetInvoice ? ' · Target Invoice: '.$targetInvoice->invoice_number : '');

        $source = new CreateInvoiceData(
            tenantId: $context->tenantId,
            organizationUnitId: $context->organizationUnitId,
            invoiceType: $invoiceType,
            direction: $direction,
            invoiceDate: $data['invoice_date'],
            dueDate: $data['due_date'] ?? null,
            currencyId: $agreement->currency_id,
            exchangeRate: $data['exchange_rate'],
            partyType: $partyType,
            partyId: $partyId,
            createdBy: $context->actorId,
            notes: $notes,
            purchaserReferenceFields: [
                ['label' => 'Agreement Reference', 'value' => $agreement->reference],
                ...($targetInvoice === null ? [] : [['label' => 'Adjusted invoice', 'value' => $targetInvoice->invoice_number]]),
            ],
            lines: [
                new InvoiceLineData(
                    lineNumber: self::FIRST_LINE,
                    description: $description,
                    quantity: self::WHOLE_CHARGE,
                    unitPrice: $amount,
                    lineType: InvoiceLineType::Charge,
                    sourceLineType: $sourceType,
                    sourceLineId: $adjustmentSourceId,
                ),
            ],
            sources: [
                new InvoiceSourceData(
                    tenantId: $context->tenantId,
                    organizationUnitId: $context->organizationUnitId,
                    sourceType: $sourceType,
                    sourceId: $adjustmentSourceId,
                    sourceDocumentNumber: $agreement->reference,
                    sourceDocumentDate: $data['invoice_date'],
                    sourceSubtotal: $amount,
                    sourceGrandTotal: $amount,
                ),
            ],
            sourceLines: [
                new InvoiceSourceLineData(
                    tenantId: $context->tenantId,
                    organizationUnitId: $context->organizationUnitId,
                    sourceType: $sourceType,
                    sourceId: $adjustmentSourceId,
                    sourceLineType: $sourceType,
                    sourceLineId: $adjustmentSourceId,
                    sourceQuantity: self::WHOLE_CHARGE,
                    invoicedQuantity: self::WHOLE_CHARGE,
                    sourceUnitPrice: $amount,
                    sourceLineTotal: $amount,
                    invoicedLineTotal: $amount,
                ),
            ],
        );

        $invoice = $this->invoices->create(
            $this->factory->prepare(
                $source,
                $customer ? FinancePostingProfileCode::CustomerRentalInvoice : FinancePostingProfileCode::SupplierRentalInvoice,
                $customer ? FinanceAccountRoleCode::RentalRevenue : FinanceAccountRoleCode::RentalExpense,
            ),
        );

        if ($isCredit && $targetInvoice !== null) {
            $invoice = $this->invoiceStatusService->transition($invoice, InvoiceStatus::Approved, $context->actorId, 'Credit note auto-approved');
            $invoice = $this->invoiceStatusService->transition($invoice, InvoiceStatus::Posted, $context->actorId, 'Credit note auto-posted');
            $creditTotal = (string) $invoice->grand_total;
            $allocAmount = $this->math->compare($creditTotal, $targetRemaining) > 0 ? $targetRemaining : $creditTotal;
            $this->balanceUpdater->allocateCredit($targetInvoice, 'invoice', $invoice->id, $allocAmount);
            $invoice->refresh();

            $adjustment->invoice_id = $targetInvoice->id;
        } else {
            $adjustment->invoice_id = $invoice->id;
        }

        $adjustment->status = AgreementAdjustmentStatus::Applied;
        $adjustment->save();

        $history = new AgreementAdjustmentHistory;
        $history->tenant_id = $context->tenantId;
        $history->adjustment_id = $adjustment->id;
        $history->from_status = AgreementAdjustmentStatus::Draft;
        $history->to_status = AgreementAdjustmentStatus::Applied;
        $history->reason = 'Invoice generated: '.$invoice->invoice_number;
        $history->user_id = $context->actorId;
        $history->save();

        return $invoice;
    }

    private function adjustmentInput(array $input, AgreementContext $context): array
    {
        if (array_key_exists('due_date', $input) && ($input['due_date'] === null || (is_string($input['due_date']) && trim($input['due_date']) === ''))) {
            $input['due_date'] = null;
        }

        return Validator::make($input, [
            'expected_version' => ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION],
            'adjustment_type' => ['required', 'string', 'in:credit_note,debit_note'],
            'amount' => ['required', 'string', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0'],
            'reason' => ['required', 'string', 'max:'.AgreementFields::NOTES_LENGTH],
            'invoice_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT, 'before_or_equal:'.$this->calendar->today($context)->toDateString()],
            'due_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:invoice_date'],
            'exchange_rate' => ['required', 'string', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0'],
            'target_invoice_id' => ['prohibited_unless:adjustment_type,credit_note', 'nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:120'],
        ])->validate();
    }

    public function documentInput(array $input): array
    {
        if (array_key_exists('due_date', $input) && ($input['due_date'] === null || (is_string($input['due_date']) && trim($input['due_date']) === ''))) {
            $input['due_date'] = null;
        }

        return Validator::make($input, ['expected_version' => ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION],
            'invoice_date' => ['required', 'date_format:'.AgreementFields::DATE_FORMAT],
            'due_date' => ['nullable', 'date_format:'.AgreementFields::DATE_FORMAT, 'after_or_equal:invoice_date'],
            'exchange_rate' => ['required', 'string', 'regex:'.AgreementFields::DECIMAL_PATTERN, 'numeric', 'gt:0']])->validate();
    }

    public function assertAgreement(Agreement $agreement, int $version): void
    {
        if ($agreement->row_version !== $version) {
            throw new ConflictHttpException('This agreement changed. Reload before billing.');
        }
        if ($agreement->status === AgreementStatus::Draft) {
            throw ValidationException::withMessages(['agreement' => ['Activate the agreement before billing.']]);
        }
    }

    public function voidInput(array $input): array
    {
        $data = Validator::make($input, ['expected_version' => ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION],
            'expected_charge_version' => ['required', 'integer', 'min:'.AgreementFields::INITIAL_VERSION],
            'reason' => ['required', 'string', 'max:'.AgreementFields::NOTES_LENGTH]])->validate();
        if (trim($data['reason']) === '') {
            throw ValidationException::withMessages(['reason' => ['Provide the reason for voiding this charge.']]);
        }

        return $data;
    }

    // Caller holds the source mutex and charge row lock for the entire transaction.
    public function void(RentalCharge $charge, string $sourceType, AgreementContext $context, array $data): void
    {
        if ($charge->row_version !== (int) $data['expected_charge_version'] || $charge->voided_at !== null) {
            throw new ConflictHttpException('This charge changed. Reload before continuing.');
        }
        $documents = $this->sources->documents($context->tenantId, $context->organizationUnitId, $sourceType, [$charge->id]);
        foreach ($documents[$charge->id] ?? [] as $document) {
            if (! in_array($document['status'], [InvoiceStatus::Cancelled->value, InvoiceStatus::Void->value, InvoiceStatus::Reversed->value], true)) {
                throw new ConflictHttpException('Cancel or reverse every live invoice before voiding its Rental charge.');
            }
        }
        $charge->forceFill(['voided_at' => now(), 'voided_by' => $context->actorId, 'void_reason' => trim($data['reason']), 'row_version' => $charge->row_version + 1])->save();
    }

    private function assertCommercialCoverage(Agreement $agreement, RentalCharge $charge, AgreementContext $context): void
    {
        [$from, $until] = $this->commercialPeriod($charge, $context);
        $agreementStart = $agreement->starts_on->toDateString();
        $agreementEnd = $this->calendar->coverageEnd($agreement, $context);

        if ($from < $agreementStart || ($agreementEnd !== null && $until > $agreementEnd)) {
            throw ValidationException::withMessages([
                'agreement' => ['Automatic Rental billing must stay within the agreement commercial coverage. Record the physical overrun, but use a valid agreement revision or an explicitly authorized financial adjustment for any uncovered amount.'],
            ]);
        }
    }

    /** @return array{string, string} */
    private function commercialPeriod(RentalCharge $charge, AgreementContext $context): array
    {
        $calculation = $charge->calculation;
        if (isset($calculation['supply_from'], $calculation['supply_until'])) {
            return [(string) $calculation['supply_from'], (string) $calculation['supply_until']];
        }
        if (isset($calculation['from'], $calculation['until'])) {
            return [(string) $calculation['from'], (string) $calculation['until']];
        }
        if (isset($calculation['chart']['starts_at'], $calculation['chart']['ends_at'])) {
            $period = $this->calendar->coveredCivilPeriod(
                $context,
                OperationalTime::parse($calculation['chart']['starts_at'], 'starts_at'),
                OperationalTime::parse($calculation['chart']['ends_at'], 'ends_at'),
            );

            return [$period['from'], $period['until']];
        }

        return [(string) $charge->period_from, (string) $charge->period_until];
    }
}
