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
            $vehicle = Vehicle::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['vehicle_id']);
            $organizationUnitId ??= $vehicle->organization_unit_id;
            $this->validateReferences($data, $tenantId, $organizationUnitId);

            $net = $this->math->normalize((string) $data['net_amount']);
            $taxInput = isset($data['tax_amount']) && trim((string) $data['tax_amount']) !== '' ? (string) $data['tax_amount'] : '0.000000';
            $tax = $this->math->normalize($taxInput);
            $gross = $this->math->add($net, $tax);

            if (! preg_match(AgreementFields::DECIMAL_PATTERN, $gross)) {
                throw ValidationException::withMessages(['tax_amount' => ['Net amount plus tax exceeds the supported expense total.']]);
            }

            $type = $data['expense_type'] instanceof RentalExpenseType
                ? $data['expense_type']
                : RentalExpenseType::from((string) $data['expense_type']);
            $currency = CurrencyModel::query()->findOrFail((int) $data['currency_id']);

            $fingerprint = hash('sha256', implode('|', [
                $tenantId,
                $organizationUnitId ?? '',
                $data['vehicle_id'],
                $type->value,
                $data['expense_date'],
                $data['reference_number'] ?? '',
                $gross,
            ]));

            if (RentalExpense::query()->forTenant($tenantId)->where('fingerprint', $fingerprint)->exists()) {
                throw new InvalidArgumentException('A matching rental expense already exists for this vehicle, date and reference.');
            }

            $expenseNumber = (isset($data['expense_number']) && trim((string) $data['expense_number']) !== '')
                ? trim((string) $data['expense_number'])
                : 'REX-'.strtoupper(bin2hex(random_bytes(4)));

            $expense = RentalExpense::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $organizationUnitId ?? $vehicle->organization_unit_id,
                'row_version' => 1,
                'expense_number' => $expenseNumber,
                'customer_agreement_id' => ! empty($data['customer_agreement_id']) ? (int) $data['customer_agreement_id'] : null,
                'vehicle_use_id' => ! empty($data['vehicle_use_id']) ? (int) $data['vehicle_use_id'] : null,
                'running_chart_id' => ! empty($data['running_chart_id']) ? (int) $data['running_chart_id'] : null,
                'vehicle_id' => $vehicle->id,
                'vehicle_label_snapshot' => $vehicle->registration_number ?? $vehicle->vehicle_number,
                'supplier_id' => ! empty($data['supplier_id']) ? (int) $data['supplier_id'] : null,
                'employee_id' => ! empty($data['employee_id']) ? (int) $data['employee_id'] : null,
                'expense_type' => $type,
                'expense_date' => $data['expense_date'],
                'currency_id' => $currency->id,
                'currency_code_snapshot' => $currency->code,
                'net_amount' => $net,
                'tax_group_id' => ! empty($data['tax_group_id']) ? (int) $data['tax_group_id'] : null,
                'tax_amount' => $tax,
                'gross_amount' => $gross,
                'reference_number' => (isset($data['reference_number']) && trim((string) $data['reference_number']) !== '') ? trim((string) $data['reference_number']) : null,
                'description' => (isset($data['description']) && trim((string) $data['description']) !== '') ? trim((string) $data['description']) : null,
                'status' => RentalExpenseStatus::Draft,
                'fingerprint' => $fingerprint,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            return $expense->load($this->relations());
        });
    }

    public function transition(
        RentalExpense $expense,
        RentalExpenseStatus $to,
        int $expectedVersion,
        ?int $userId = null,
        array $allocations = [],
    ): RentalExpense {
        return DB::transaction(function () use ($expense, $to, $expectedVersion, $userId, $allocations): RentalExpense {
            $expense = RentalExpense::query()->lockForUpdate()->findOrFail($expense->getKey());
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
                ->orWhereHas('vehicle', fn (Builder $v) => $v->where('vehicle_number', 'like', "%{$search}%")->orWhere('registration_number', 'like', "%{$search}%")));
        }

        foreach (['expense_type', 'status', 'vehicle_id', 'customer_agreement_id'] as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $query->where($key, $filters[$key]);
            }
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('expense_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('expense_date', '<=', $filters['date_to']);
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

            if ($lockedAlloc->target_customer_agreement_id === null) {
                throw ValidationException::withMessages([
                    'allocation' => ['This allocation does not target a customer agreement.'],
                ]);
            }

            $agreement = CustomerAgreement::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($lockedAlloc->target_customer_agreement_id);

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

    public function unlinkCancelledInvoice(RentalExpenseAllocation $allocation, AgreementContext $context): RentalExpenseAllocation
    {
        return DB::transaction(function () use ($allocation, $context): RentalExpenseAllocation {
            $lockedAlloc = RentalExpenseAllocation::query()
                ->forTenant($context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->lockForUpdate()
                ->findOrFail($allocation->getKey());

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
            $lockedAlloc->save();

            return $lockedAlloc;
        });
    }

    private function createAllocations(RentalExpense $expense, array $allocations, ?int $userId): void
    {
        if (empty($allocations)) {
            throw new InvalidArgumentException('Allocating an expense requires at least one allocation split.');
        }

        $allocatedTotal = '0.000000';
        $sequence = 1;

        foreach ($allocations as $row) {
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
                HrEmployee::query()->forTenant((int) $expense->tenant_id)->findOrFail((int) $row['employee_id']);
            }

            $net = (string) $row['net_amount'];
            $tax = (isset($row['tax_amount']) && trim((string) $row['tax_amount']) !== '') ? (string) $row['tax_amount'] : '0.000000';
            $markup = (isset($row['markup_amount']) && trim((string) $row['markup_amount']) !== '') ? (string) $row['markup_amount'] : '0.000000';
            $withholding = (isset($row['withholding_amount']) && trim((string) $row['withholding_amount']) !== '') ? (string) $row['withholding_amount'] : '0.000000';
            $total = $this->math->sub($this->math->add($this->math->add($net, $tax), $markup), $withholding);

            $expense->allocations()->create([
                'tenant_id' => $expense->tenant_id,
                'organization_unit_id' => $expense->organization_unit_id,
                'row_version' => 1,
                'sequence' => $sequence++,
                'allocation_type' => $row['allocation_type'] instanceof RentalExpenseAllocationType ? $row['allocation_type'] : RentalExpenseAllocationType::from((string) $row['allocation_type']),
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

    private function validateReferences(array $data, int $tenantId, ?int $organizationUnitId): void
    {
        CurrencyModel::query()->findOrFail((int) $data['currency_id']);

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
        if (! empty($data['supplier_id'])) {
            Supplier::query()->forTenant($tenantId)->findOrFail((int) $data['supplier_id']);
        }
        if (! empty($data['employee_id'])) {
            HrEmployee::query()->forTenant($tenantId)->findOrFail((int) $data['employee_id']);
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
