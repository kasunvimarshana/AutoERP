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

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Customer\Models\Customer;
use Modules\Finance\Enums\FinanceAccountRoleCode;
use Modules\Finance\Enums\FinancePostingProfileCode;
use Modules\Hr\Models\HrEmployee;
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
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\Invoice\Services\TaxedSourceInvoiceFactory;
use Modules\ReferenceData\Models\CurrencyModel;
use Modules\Supplier\Models\Supplier;
use Modules\Tax\Models\TaxGroup;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Enums\RentalExpenseAllocationType;
use Modules\VehicleRental\Enums\RentalExpenseStatus;
use Modules\VehicleRental\Enums\RentalExpenseType;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleUse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RentalExpenseService
{
    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        RentalExpenseStatus::Draft->value => [RentalExpenseStatus::Submitted->value, RentalExpenseStatus::Reversed->value],
        RentalExpenseStatus::Submitted->value => [RentalExpenseStatus::Approved->value, RentalExpenseStatus::Rejected->value, RentalExpenseStatus::Reversed->value],
        RentalExpenseStatus::Approved->value => [RentalExpenseStatus::Allocated->value, RentalExpenseStatus::Reversed->value],
        RentalExpenseStatus::Rejected->value => [RentalExpenseStatus::Draft->value, RentalExpenseStatus::Reversed->value],
        RentalExpenseStatus::Allocated->value => [RentalExpenseStatus::Reversed->value],
        RentalExpenseStatus::Reversed->value => [],
    ];

    public function __construct(
        private readonly DecimalMath $math,
        private readonly TaxedSourceInvoiceFactory $factory,
        private readonly InvoiceCreationService $invoices,
    ) {}

    public function create(array $data, int $tenantId, ?int $organizationUnitId, ?int $userId): RentalExpense
    {
        return DB::transaction(function () use ($data, $tenantId, $organizationUnitId, $userId): RentalExpense {
            $expense = RentalExpense::query()->create($this->draftAttributes($data, $tenantId, $organizationUnitId) + [
                'tenant_id' => $tenantId,
                'row_version' => 1,
                'status' => RentalExpenseStatus::Draft,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            return $expense->load($this->relations());
        });
    }

    public function update(RentalExpense $expense, array $data, int $expectedVersion, int $userId): RentalExpense
    {
        return DB::transaction(function () use ($expense, $data, $expectedVersion, $userId): RentalExpense {
            $expense = RentalExpense::query()->forContext($expense->tenant_id, $expense->organization_unit_id)
                ->lockForUpdate()->findOrFail($expense->getKey());
            $this->assertVersion($expense, $expectedVersion);

            if ($expense->status !== RentalExpenseStatus::Draft) {
                throw new ConflictHttpException('Only draft expenses can be edited. Reopen a rejected expense before editing.');
            }

            $input = $data + $expense->only([
                'customer_agreement_id', 'vehicle_use_id', 'running_chart_id', 'supplier_id', 'employee_id',
                'expense_type', 'currency_id', 'tax_group_id', 'tax_amount', 'reference_number', 'description',
                'expense_number', 'vehicle_id', 'net_amount',
            ]) + ['expense_date' => $expense->expense_date->toDateString()];
            $expense->fill($this->draftAttributes($input, $expense->tenant_id, $expense->organization_unit_id, $expense));
            $expense->row_version = $expectedVersion + 1;
            $expense->updated_by = $userId;
            $expense->save();

            return $expense->load($this->relations());
        });
    }

    private function draftAttributes(array $data, int $tenantId, ?int $organizationUnitId, ?RentalExpense $existing = null): array
    {
        $vehicle = $existing !== null && $existing->vehicle_id === (int) $data['vehicle_id']
            ? $existing->vehicle
            : Vehicle::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['vehicle_id']);
        $organizationUnitId ??= $vehicle->organization_unit_id;
        $this->validateReferences($data, $tenantId, $organizationUnitId, $existing);

        $net = $this->math->normalize((string) $data['net_amount']);
        $tax = $this->math->normalize((string) (($data['tax_amount'] ?? null) ?: '0'));
        $gross = $this->math->add($net, $tax);
        if (! preg_match(AgreementFields::DECIMAL_PATTERN, $gross)) {
            throw ValidationException::withMessages(['tax_amount' => ['Net amount plus tax exceeds the supported expense total.']]);
        }

        $type = $data['expense_type'] instanceof RentalExpenseType
            ? $data['expense_type']
            : RentalExpenseType::from((string) $data['expense_type']);
        $currency = CurrencyModel::query()->findOrFail((int) $data['currency_id']);
        $reference = trim((string) ($data['reference_number'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $fingerprint = hash('sha256', implode('|', [
            $tenantId, $organizationUnitId, $vehicle->id, $type->value, $data['expense_date'], $reference, $gross,
        ]));

        $otherExpenses = RentalExpense::query()->forTenant($tenantId)
            ->when($existing !== null, fn (Builder $q) => $q->whereKeyNot($existing->getKey()));
        if ((clone $otherExpenses)->where('fingerprint', $fingerprint)->exists()) {
            throw new InvalidArgumentException('A matching rental expense already exists for this vehicle, date and reference.');
        }
        $number = trim((string) ($data['expense_number'] ?? ''));
        $number = $number !== '' ? $number : ($existing?->expense_number ?? 'REX-'.strtoupper(bin2hex(random_bytes(4))));
        if ((clone $otherExpenses)->where('expense_number', $number)->exists()) {
            throw ValidationException::withMessages(['expense_number' => ['This expense number is already in use.']]);
        }

        return [
            'organization_unit_id' => $organizationUnitId,
            'expense_number' => $number,
            'customer_agreement_id' => $data['customer_agreement_id'] ?? null,
            'vehicle_use_id' => $data['vehicle_use_id'] ?? null,
            'running_chart_id' => $data['running_chart_id'] ?? null,
            'vehicle_id' => $vehicle->id,
            'vehicle_label_snapshot' => $vehicle->id === $existing?->vehicle_id
                ? $existing->vehicle_label_snapshot
                : ($vehicle->registration_number ?? $vehicle->vehicle_number),
            'supplier_id' => $data['supplier_id'] ?? null,
            'employee_id' => $data['employee_id'] ?? null,
            'expense_type' => $type,
            'expense_date' => $data['expense_date'],
            'currency_id' => $currency->id,
            'currency_code_snapshot' => $currency->id === $existing?->currency_id ? $existing->currency_code_snapshot : $currency->code,
            'net_amount' => $net,
            'tax_group_id' => $data['tax_group_id'] ?? null,
            'tax_amount' => $tax,
            'gross_amount' => $gross,
            'reference_number' => $reference !== '' ? $reference : null,
            'description' => $description !== '' ? $description : null,
            'fingerprint' => $fingerprint,
        ];
    }

    public function transition(
        RentalExpense $expense,
        RentalExpenseStatus $to,
        int $expectedVersion,
        ?int $userId = null,
        array $allocations = [],
    ): RentalExpense {
        return DB::transaction(function () use ($expense, $to, $expectedVersion, $userId, $allocations): RentalExpense {
            $expense = RentalExpense::query()->forContext($expense->tenant_id, $expense->organization_unit_id)->lockForUpdate()->findOrFail($expense->getKey());
            $this->assertVersion($expense, $expectedVersion);

            $from = $expense->status;
            if ($from === $to) {
                return $expense->load($this->relations());
            }

            if (! in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true)) {
                throw new InvalidArgumentException("Invalid expense transition from {$from->value} to {$to->value}.");
            }

            if ($to === RentalExpenseStatus::Allocated) {
                $this->createAllocations($expense, $allocations, $userId);
            } elseif ($to === RentalExpenseStatus::Reversed) {
                $splits = $expense->allocations()->orderBy('id')->lockForUpdate()->get();
                if ($splits->contains(fn (RentalExpenseAllocation $split) => $split->invoice_id !== null)) {
                    throw new ConflictHttpException('Cancel or reverse the linked billing documents before reversing this expense.');
                }
                foreach ($splits as $split) {
                    $split->status = RentalExpenseAllocationStatus::Reversed;
                    $split->row_version += 1;
                    $split->updated_by = $userId;
                    $split->save();
                }
            }

            $expense->status = $to;
            if ($to === RentalExpenseStatus::Submitted) {
                $expense->submitted_by = $userId;
                $expense->submitted_at = now();
            } elseif ($to === RentalExpenseStatus::Approved) {
                $expense->approved_by = $userId;
                $expense->approved_at = now();
            } elseif ($to === RentalExpenseStatus::Rejected) {
                $expense->rejected_by = $userId;
                $expense->rejected_at = now();
            } elseif ($to === RentalExpenseStatus::Reversed) {
                $expense->reversed_by = $userId;
                $expense->reversed_at = now();
            }
            $expense->row_version = $expectedVersion + 1;
            $expense->updated_by = $userId;
            $expense->save();

            return $expense->refresh()->load($this->relations());
        });
    }

    public function paginate(int $tenantId, ?int $organizationUnitId, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = RentalExpense::query()->forContext($tenantId, $organizationUnitId)->with($this->relations());

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn (Builder $scope) => $scope
                ->where('expense_number', 'like', "%{$search}%")
                ->orWhere('reference_number', 'like', "%{$search}%")
                ->orWhere('vehicle_label_snapshot', 'like', "%{$search}%")
                ->orWhereHas('vehicle', fn (Builder $v) => $v->where(fn (Builder $vehicle) => $vehicle
                    ->where('vehicle_number', 'like', "%{$search}%")->orWhere('registration_number', 'like', "%{$search}%"))));
        }

        foreach (['expense_type', 'status', 'vehicle_id', 'customer_agreement_id'] as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $query->where($key, $filters[$key]);
            }
        }

        if (! empty($filters['date_from'])) {
            $query->where('expense_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->where('expense_date', '<', CarbonImmutable::parse($filters['date_to'])->addDay()->toDateString());
        }

        return $query->latest('expense_date')->latest('id')->paginate($perPage);
    }

    public function relations(): array
    {
        return [
            'vehicle.make',
            'vehicle.model',
            'customerAgreement',
            'vehicleUse',
            'runningChart',
            'supplier',
            'employee',
            'currency',
            'taxGroup',
            'allocations.customer',
            'allocations.supplier',
            'allocations.targetCustomerAgreement',
            'allocations.targetOwnerAgreement',
            'allocations.invoice',
        ];
    }

    public function billAllocation(
        RentalExpenseAllocation $allocation,
        AgreementContext $context,
        array $input,
    ): Invoice {
        return DB::transaction(function () use ($allocation, $context, $input): Invoice {
            // Serialize standalone and cycle billing on the same customer agreement.
            $agreement = $allocation->target_customer_agreement_id === null ? null : CustomerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($allocation->target_customer_agreement_id);
            $expense = RentalExpense::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($allocation->expense_id);

            $lockedAlloc = $expense->allocations()
                ->where('organization_unit_id', $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($allocation->getKey());

            $expectedAllocVersion = (int) ($input['expected_allocation_version'] ?? 0);
            if ($lockedAlloc->row_version !== $expectedAllocVersion) {
                throw new ConflictHttpException('This expense allocation changed. Reload before billing.');
            }

            if ($lockedAlloc->allocation_type !== RentalExpenseAllocationType::CustomerRecovery) {
                throw ValidationException::withMessages([
                    'allocation' => ['Only customer recovery allocations can be billed to a customer agreement.'],
                ]);
            }

            if ($lockedAlloc->invoice_id !== null) {
                throw new ConflictHttpException('This allocation has already been invoiced.');
            }
            if ($expense->status !== RentalExpenseStatus::Allocated || $lockedAlloc->status !== RentalExpenseAllocationStatus::Confirmed) {
                throw ValidationException::withMessages(['allocation' => ['Only confirmed allocations on an allocated expense can be billed.']]);
            }

            if ($agreement === null || $lockedAlloc->target_customer_agreement_id !== $agreement->id) {
                throw ValidationException::withMessages([
                    'allocation' => ['This allocation does not target the selected customer agreement.'],
                ]);
            }

            if (isset($input['expected_agreement_version']) && $agreement->row_version !== (int) $input['expected_agreement_version']) {
                throw new ConflictHttpException('This agreement changed. Reload before billing.');
            }

            if ($agreement->status === AgreementStatus::Draft) {
                throw ValidationException::withMessages([
                    'agreement' => ['Activate the agreement before billing.'],
                ]);
            }

            if ((int) $expense->currency_id !== (int) $agreement->currency_id) {
                throw ValidationException::withMessages(['allocation' => ['The expense and customer agreement must use the same currency to bill this recovery.']]);
            }
            if (! $this->math->isZero($lockedAlloc->markup_amount) || ! $this->math->isZero($lockedAlloc->withholding_amount)) {
                throw ValidationException::withMessages(['allocation' => ['This billing flow requires an allocation without markup or withholding. Review the allocation before creating a draft.']]);
            }

            $isDebitNote = ! empty($input['is_debit_note']);
            $invoiceType = $isDebitNote ? InvoiceType::Debit : InvoiceType::Sales;
            $sourceType = RentalInvoiceQuery::CUSTOMER_RECOVERY;
            $description = 'Customer recovery · '.$expense->expense_type->label().' · '.$expense->expense_number.' ('.$agreement->reference.')';

            $invoiceDate = (string) ($input['invoice_date'] ?? now()->toDateString());
            $dueDate = ! empty($input['due_date']) ? (string) $input['due_date'] : null;
            $exchangeRate = (string) ($input['exchange_rate'] ?? '1.000000');

            $source = new CreateInvoiceData(
                tenantId: $context->tenantId,
                organizationUnitId: $context->organizationUnitId,
                invoiceType: $invoiceType,
                direction: InvoiceDirection::Outbound,
                invoiceDate: $invoiceDate,
                dueDate: $dueDate,
                currencyId: $agreement->currency_id,
                exchangeRate: $exchangeRate,
                partyType: InvoicePartyType::Customer->value,
                partyId: (int) $agreement->customer_id,
                createdBy: $context->actorId,
                supplyPeriodStart: $expense->expense_date->toDateString(),
                supplyPeriodEnd: $expense->expense_date->toDateString(),
                lines: [
                    new InvoiceLineData(
                        lineNumber: 1,
                        description: $description,
                        quantity: '1.000000',
                        unitPrice: (string) $lockedAlloc->net_amount,
                        lineType: InvoiceLineType::Charge,
                        sourceLineType: $sourceType,
                        sourceLineId: $lockedAlloc->id,
                    ),
                ],
                sources: [
                    new InvoiceSourceData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: $sourceType,
                        sourceId: $lockedAlloc->id,
                        sourceDocumentNumber: $agreement->reference,
                        sourceDocumentDate: $expense->expense_date->toDateString(),
                        sourceSubtotal: (string) $lockedAlloc->net_amount,
                        sourceGrandTotal: (string) $lockedAlloc->total_amount,
                    ),
                ],
                sourceLines: [
                    new InvoiceSourceLineData(
                        tenantId: $context->tenantId,
                        organizationUnitId: $context->organizationUnitId,
                        sourceType: $sourceType,
                        sourceId: $lockedAlloc->id,
                        sourceLineType: $sourceType,
                        sourceLineId: $lockedAlloc->id,
                        sourceQuantity: '1.000000',
                        invoicedQuantity: '1.000000',
                        sourceUnitPrice: (string) $lockedAlloc->net_amount,
                        sourceLineTotal: (string) $lockedAlloc->total_amount,
                        invoicedLineTotal: (string) $lockedAlloc->total_amount,
                    ),
                ],
            );

            $prepared = $this->factory->prepare(
                $source,
                FinancePostingProfileCode::CustomerRentalInvoice,
                FinanceAccountRoleCode::RentalRevenue,
            );

            $invoice = $this->invoices->create($prepared);

            $lockedAlloc->invoice_id = $invoice->id;
            $lockedAlloc->status = RentalExpenseAllocationStatus::Invoiced;
            $lockedAlloc->row_version = $lockedAlloc->row_version + 1;
            $lockedAlloc->save();

            return $invoice;
        });
    }

    public function unlinkCancelledInvoice(RentalExpenseAllocation $allocation, AgreementContext $context, ?int $expectedVersion = null): RentalExpenseAllocation
    {
        $expectedVersion ??= $allocation->row_version;

        return DB::transaction(function () use ($allocation, $context, $expectedVersion): RentalExpenseAllocation {
            $lockedAlloc = RentalExpenseAllocation::query()
                ->forTenant($context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($allocation->getKey());

            if ($lockedAlloc->row_version !== $expectedVersion) {
                throw new ConflictHttpException('This expense allocation changed. Reload before unlinking its bill.');
            }
            if ($lockedAlloc->invoice_id === null) {
                return $lockedAlloc;
            }

            $invoice = Invoice::query()->forTenant($context->tenantId)->findOrFail($lockedAlloc->invoice_id);
            if (! in_array($invoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
                throw new ConflictHttpException('Cancel or reverse the invoice before unlinking it from the expense allocation.');
            }

            $lockedAlloc->invoice_id = null;
            $lockedAlloc->status = RentalExpenseAllocationStatus::Confirmed;
            $lockedAlloc->row_version = $lockedAlloc->row_version + 1;
            $lockedAlloc->updated_by = $context->actorId;
            $lockedAlloc->save();

            return $lockedAlloc;
        });
    }

    private function createAllocations(RentalExpense $expense, array $allocations, ?int $userId): void
    {
        if ($allocations === []) {
            throw ValidationException::withMessages(['allocations' => ['Allocating an expense requires at least one allocation split.']]);
        }

        $allocatedTotal = '0.000000';
        $sequence = 1;

        foreach ($allocations as $row) {
            $type = $row['allocation_type'] instanceof RentalExpenseAllocationType
                ? $row['allocation_type']
                : RentalExpenseAllocationType::from((string) $row['allocation_type']);
            $customerId = ! empty($row['customer_id']) ? (int) $row['customer_id'] : null;
            $supplierId = ! empty($row['supplier_id']) ? (int) $row['supplier_id'] : null;

            if (! empty($row['target_customer_agreement_id'])) {
                $targetCustomer = CustomerAgreement::query()->forContext($expense->tenant_id, $expense->organization_unit_id)->findOrFail((int) $row['target_customer_agreement_id']);
                if ($customerId !== null && $customerId !== (int) $targetCustomer->customer_id) {
                    throw ValidationException::withMessages(['allocations' => ['The customer must match the selected agreement.']]);
                }
                $customerId = $customerId ?? (int) $targetCustomer->customer_id;
            }
            if (! empty($row['target_owner_agreement_id'])) {
                $targetOwner = OwnerAgreement::query()->forContext($expense->tenant_id, $expense->organization_unit_id)->findOrFail((int) $row['target_owner_agreement_id']);
                if ($supplierId !== null && $supplierId !== (int) $targetOwner->supplier_id) {
                    throw ValidationException::withMessages(['allocations' => ['The supplier must match the selected owner agreement.']]);
                }
                $supplierId = $supplierId ?? (int) $targetOwner->supplier_id;
            }
            if (! empty($row['target_vehicle_use_id'])) {
                VehicleUse::query()->forContext($expense->tenant_id, $expense->organization_unit_id)
                    ->where('vehicle_id', $expense->vehicle_id)->findOrFail((int) $row['target_vehicle_use_id']);
            }
            if ($customerId !== null) {
                Customer::query()->forTenant((int) $expense->tenant_id)->findOrFail($customerId);
            }
            if ($supplierId !== null) {
                Supplier::query()->forTenant((int) $expense->tenant_id)->findOrFail($supplierId);
            }
            if (! empty($row['employee_id'])) {
                HrEmployee::query()->forTenant((int) $expense->tenant_id, $expense->organization_unit_id)->findOrFail((int) $row['employee_id']);
            }

            $hasValidTarget = match ($type) {
                RentalExpenseAllocationType::CompanyCost => $customerId === null && $supplierId === null && empty($row['employee_id']),
                RentalExpenseAllocationType::CustomerRecovery => $customerId !== null && $supplierId === null && empty($row['employee_id']),
                RentalExpenseAllocationType::OwnerDeduction => $supplierId !== null && $customerId === null && empty($row['employee_id']),
                RentalExpenseAllocationType::EmployeeReimbursement => ! empty($row['employee_id']) && $customerId === null && $supplierId === null,
            };
            if (! $hasValidTarget) {
                throw ValidationException::withMessages(['allocations' => ['Select the applicable party for each allocation type.']]);
            }

            $net = (string) $row['net_amount'];
            $tax = (isset($row['tax_amount']) && trim((string) $row['tax_amount']) !== '') ? (string) $row['tax_amount'] : '0.000000';
            $markup = (isset($row['markup_amount']) && trim((string) $row['markup_amount']) !== '') ? (string) $row['markup_amount'] : '0.000000';
            $withholding = (isset($row['withholding_amount']) && trim((string) $row['withholding_amount']) !== '') ? (string) $row['withholding_amount'] : '0.000000';
            $total = $this->math->sub($this->math->sum([$net, $tax, $markup]), $withholding);
            if (! $this->math->isPositive($total) || ! preg_match(AgreementFields::DECIMAL_PATTERN, $total)) {
                throw ValidationException::withMessages(['allocations' => ['Each allocation must have a positive total within the supported amount.']]);
            }
            if (! empty($row['tax_group_id'])) {
                TaxGroup::query()->forTenant($expense->tenant_id)->findOrFail((int) $row['tax_group_id']);
            }

            $expense->allocations()->create([
                'tenant_id' => $expense->tenant_id,
                'organization_unit_id' => $expense->organization_unit_id,
                'row_version' => 1,
                'sequence' => $sequence++,
                'allocation_type' => $type,
                'target_customer_agreement_id' => ! empty($row['target_customer_agreement_id']) ? (int) $row['target_customer_agreement_id'] : null,
                'target_owner_agreement_id' => ! empty($row['target_owner_agreement_id']) ? (int) $row['target_owner_agreement_id'] : null,
                'target_vehicle_use_id' => ! empty($row['target_vehicle_use_id']) ? (int) $row['target_vehicle_use_id'] : null,
                'customer_id' => $customerId,
                'supplier_id' => $supplierId,
                'employee_id' => ! empty($row['employee_id']) ? (int) $row['employee_id'] : null,
                'net_amount' => $net,
                'tax_group_id' => ! empty($row['tax_group_id']) ? (int) $row['tax_group_id'] : null,
                'tax_amount' => $tax,
                'withholding_amount' => $withholding,
                'markup_amount' => $markup,
                'total_amount' => $total,
                'status' => RentalExpenseAllocationStatus::Confirmed,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $allocatedTotal = $this->math->add($allocatedTotal, $total);
        }

        if ($this->math->compare($allocatedTotal, (string) $expense->gross_amount) !== 0) {
            throw new InvalidArgumentException('Total allocated amount must match the expense gross amount.');
        }
    }

    private function validateReferences(array $data, int $tenantId, ?int $organizationUnitId, ?RentalExpense $existing): void
    {
        if (! empty($data['customer_agreement_id'])) {
            CustomerAgreement::query()->where('tenant_id', $tenantId)
                ->where('organization_unit_id', $organizationUnitId)->findOrFail((int) $data['customer_agreement_id']);
        }
        if (! empty($data['vehicle_use_id'])) {
            VehicleUse::query()->where('tenant_id', $tenantId)->where('organization_unit_id', $organizationUnitId)
                ->where('vehicle_id', $data['vehicle_id'])
                ->when(! empty($data['customer_agreement_id']), fn (Builder $use) => $use->where('customer_agreement_id', $data['customer_agreement_id']))
                ->findOrFail((int) $data['vehicle_use_id']);
        }
        if (! empty($data['running_chart_id'])) {
            RunningChart::query()->where('tenant_id', $tenantId)->where('organization_unit_id', $organizationUnitId)
                ->when(! empty($data['vehicle_use_id']), fn (Builder $chart) => $chart->where('vehicle_use_id', $data['vehicle_use_id']))
                ->whereHas('vehicleUse', fn (Builder $use) => $use->where('vehicle_id', $data['vehicle_id'])
                    ->when(! empty($data['customer_agreement_id']), fn (Builder $query) => $query->where('customer_agreement_id', $data['customer_agreement_id'])))
                ->findOrFail((int) $data['running_chart_id']);
        }
        if (! empty($data['supplier_id']) && (int) $data['supplier_id'] !== $existing?->supplier_id) {
            Supplier::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['supplier_id']);
        }
        if (! empty($data['employee_id']) && (int) $data['employee_id'] !== $existing?->employee_id) {
            HrEmployee::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['employee_id']);
        }
        if (! empty($data['tax_group_id'])) {
            TaxGroup::query()->forTenant($tenantId)->findOrFail((int) $data['tax_group_id']);
        }
    }

    private function assertVersion(RentalExpense $expense, int $expectedVersion): void
    {
        if ((int) $expense->row_version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'expected_version' => ['The rental expense changed after it was loaded. Reload and review the latest version.'],
            ]);
        }
    }
}
