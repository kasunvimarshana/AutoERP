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
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\DTOs\InvoiceLineData;
use Modules\Invoice\DTOs\InvoiceSourceData;
use Modules\Invoice\DTOs\InvoiceSourceLineData;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLineType;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Services\InvoiceCreationService;
use Modules\ReferenceData\Models\CurrencyModel;
use Modules\Supplier\Models\Supplier;
use Modules\Tax\Models\TaxGroup;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Enums\VehicleFinanceAgreementStatus;
use Modules\VehicleRental\Enums\VehicleFinanceInstallmentStatus;
use Modules\VehicleRental\Models\VehicleFinanceAgreement;
use Modules\VehicleRental\Models\VehicleFinanceInstallment;
use Modules\VehicleRental\Models\VehicleFinanceStatusHistory;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class VehicleFinanceService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly VehicleFinanceSchedule $schedules,
        private readonly InvoiceCreationService $invoices,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function preview(array $data): array
    {
        $currency = CurrencyModel::query()->where('is_active', true)->findOrFail((int) $data['currency_id']);

        return $this->schedules->calculate($data, $currency->decimal_places) + ['currency_code' => $currency->code];
    }

    public function create(array $data, int $tenantId, ?int $organizationUnitId, ?int $userId): VehicleFinanceAgreement
    {
        return DB::transaction(function () use ($data, $tenantId, $organizationUnitId, $userId): VehicleFinanceAgreement {
            $supplier = Supplier::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['supplier_id']);
            $vehicle = Vehicle::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['vehicle_id']);
            $currency = CurrencyModel::query()->where('is_active', true)->findOrFail((int) $data['currency_id']);
            $schedule = $this->schedules->calculate($data, $currency->decimal_places);
            if (! empty($data['tax_group_id'])) {
                TaxGroup::query()->forTenant($tenantId)->findOrFail((int) $data['tax_group_id']);
            }

            $agreementNumber = (isset($data['agreement_number']) && trim((string) $data['agreement_number']) !== '')
                ? trim((string) $data['agreement_number'])
                : 'VFA-'.strtoupper(bin2hex(random_bytes(4)));

            if (VehicleFinanceAgreement::query()->forTenant($tenantId)->where('agreement_number', $agreementNumber)->exists()) {
                throw ValidationException::withMessages(['agreement_number' => ['This finance agreement number is already in use.']]);
            }

            $agreement = VehicleFinanceAgreement::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $organizationUnitId ?? $supplier->organization_unit_id,
                'row_version' => 1,
                'agreement_number' => $agreementNumber,
                'supplier_id' => $supplier->id,
                'supplier_name_snapshot' => $supplier->name,
                'vehicle_id' => $vehicle->id,
                'vehicle_label_snapshot' => $vehicle->registration_number ?? $vehicle->vehicle_number,
                'agreement_date' => $data['agreement_date'],
                'starts_at' => CarbonImmutable::parse($data['starts_at']),
                'matures_at' => CarbonImmutable::parse($data['matures_at']),
                'currency_id' => $currency->id,
                'currency_code_snapshot' => $currency->code,
                'principal_amount' => $data['principal_amount'],
                'initial_deposit_amount' => $data['initial_deposit_amount'] ?? '0',
                'residual_value' => $data['residual_value'] ?? '0',
                'interest_method' => $data['interest_method'] ?? 'flat',
                'annual_interest_rate' => (isset($data['annual_interest_rate']) && trim((string) $data['annual_interest_rate']) !== '') ? (string) $data['annual_interest_rate'] : '0.000000',
                'installment_frequency' => $data['installment_frequency'],
                'installment_count' => $data['installment_count'],
                'payment_term_days' => ! empty($data['payment_term_days']) ? (int) $data['payment_term_days'] : 0,
                'tax_group_id' => ! empty($data['tax_group_id']) ? (int) $data['tax_group_id'] : null,
                'status' => VehicleFinanceAgreementStatus::Draft,
                'remarks' => (isset($data['remarks']) && trim((string) $data['remarks']) !== '') ? trim((string) $data['remarks']) : null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            foreach ($schedule['installments'] as $row) {
                $agreement->installments()->create($row + [
                    'tenant_id' => $agreement->tenant_id,
                    'organization_unit_id' => $agreement->organization_unit_id,
                    'paid_amount' => '0',
                    'balance_due' => $row['total_due'],
                    'status' => VehicleFinanceInstallmentStatus::Scheduled,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }
            $this->recordHistory($agreement, null, VehicleFinanceAgreementStatus::Draft->value, $userId);

            return $agreement->load($this->relations());
        });
    }

    public function cancel(VehicleFinanceAgreement $agreement, int $expectedVersion, ?int $userId, ?string $reason = null): VehicleFinanceAgreement
    {
        return DB::transaction(function () use ($agreement, $expectedVersion, $userId, $reason): VehicleFinanceAgreement {
            $agreement = VehicleFinanceAgreement::query()->forContext($agreement->tenant_id, $agreement->organization_unit_id)->lockForUpdate()->findOrFail($agreement->getKey());
            $this->assertAgreementVersion($agreement, $expectedVersion);

            if ($agreement->status !== VehicleFinanceAgreementStatus::Draft) {
                throw new InvalidArgumentException('Only draft finance agreements can be cancelled.');
            }

            $agreement->status = VehicleFinanceAgreementStatus::Cancelled;
            $agreement->row_version = $expectedVersion + 1;
            $agreement->updated_by = $userId;
            $agreement->save();

            $this->recordHistory($agreement, VehicleFinanceAgreementStatus::Draft->value, VehicleFinanceAgreementStatus::Cancelled->value, $userId, reason: $reason);

            return $agreement->refresh()->load($this->relations());
        });
    }

    public function activate(VehicleFinanceAgreement $agreement, int $expectedVersion, ?int $userId): VehicleFinanceAgreement
    {
        return DB::transaction(function () use ($agreement, $expectedVersion, $userId): VehicleFinanceAgreement {
            $agreement = VehicleFinanceAgreement::query()->forContext($agreement->tenant_id, $agreement->organization_unit_id)->lockForUpdate()->findOrFail($agreement->getKey());
            $this->assertAgreementVersion($agreement, $expectedVersion);

            if ($agreement->status !== VehicleFinanceAgreementStatus::Draft) {
                throw new InvalidArgumentException('Only draft finance agreements can be activated.');
            }

            $agreement->status = VehicleFinanceAgreementStatus::Active;
            $agreement->approved_by = $userId;
            $agreement->approved_at = now();
            $agreement->row_version = $expectedVersion + 1;
            $agreement->updated_by = $userId;
            $agreement->save();

            $this->recordHistory($agreement, VehicleFinanceAgreementStatus::Draft->value, VehicleFinanceAgreementStatus::Active->value, $userId);

            return $agreement->refresh()->load($this->relations());
        });
    }

    public function createPayableInvoice(
        VehicleFinanceInstallment $installment,
        string $invoiceDate,
        int $expectedVersion,
        ?int $userId,
        InvoiceStatus $status = InvoiceStatus::Draft,
    ): Invoice {
        return DB::transaction(function () use ($installment, $invoiceDate, $expectedVersion, $userId, $status): Invoice {
            $installment = VehicleFinanceInstallment::query()->forContext($installment->tenant_id, $installment->organization_unit_id)->lockForUpdate()->findOrFail($installment->getKey());
            $this->assertInstallmentVersion($installment, $expectedVersion);

            if ($installment->invoice_id !== null) {
                throw new InvalidArgumentException('The vehicle finance installment already has an invoice.');
            }
            if (! $this->math->isPositive($installment->balance_due) || in_array($installment->status, [VehicleFinanceInstallmentStatus::Waived, VehicleFinanceInstallmentStatus::Reversed], true)) {
                throw ValidationException::withMessages(['installment' => ['A payable requires an installment with an amount due.']]);
            }

            $agreement = $installment->financeAgreement;
            if ($agreement->status !== VehicleFinanceAgreementStatus::Active) {
                throw new InvalidArgumentException('Invoices can only be generated for active finance agreements.');
            }

            $components = [
                'Principal due' => [$installment->principal_due, '0'],
                'Interest due' => [$installment->interest_due, '0'],
                'Fee due' => [$installment->fee_due, $installment->tax_due],
            ];

            $lines = [];
            $sourceLines = [];
            $number = 1;
            foreach ($components as $description => [$amount, $tax]) {
                if ($this->math->isZero($amount) && $this->math->isZero($tax)) {
                    continue;
                }
                $total = $this->math->add($amount, $tax);
                $sourceLineId = ((int) $installment->getKey() * 10) + $number;
                $lines[] = new InvoiceLineData(
                    lineNumber: $number,
                    description: $description.' - installment '.$installment->installment_number,
                    quantity: '1.000000',
                    unitPrice: $amount,
                    lineType: InvoiceLineType::Charge,
                    taxAmount: $tax,
                    lineTotal: $total,
                    sourceLineType: 'vehicle_finance_installment_component',
                    sourceLineId: $sourceLineId,
                );
                $sourceLines[] = new InvoiceSourceLineData(
                    tenantId: (int) $installment->tenant_id,
                    sourceType: 'vehicle_finance_installment',
                    sourceId: (int) $installment->getKey(),
                    sourceLineType: 'vehicle_finance_installment_component',
                    sourceLineId: $sourceLineId,
                    sourceQuantity: '1.000000',
                    invoicedQuantity: '1.000000',
                    sourceUnitPrice: $amount,
                    sourceLineTotal: $total,
                    organizationUnitId: $installment->organization_unit_id,
                );
                $number++;
            }

            $invoice = $this->invoices->create(new CreateInvoiceData(
                tenantId: (int) $installment->tenant_id,
                invoiceType: InvoiceType::Purchase,
                direction: InvoiceDirection::Inbound,
                invoiceDate: $invoiceDate,
                organizationUnitId: $installment->organization_unit_id,
                partyType: 'supplier',
                partyId: (int) $agreement->supplier_id,
                dueDate: max($invoiceDate, $installment->due_date->toDateString()),
                currencyId: (int) $agreement->currency_id,
                status: $status,
                notes: 'Vehicle finance installment '.$installment->installment_number.' for '.$agreement->agreement_number,
                createdBy: $userId,
                lines: $lines,
                sources: [new InvoiceSourceData(
                    tenantId: (int) $installment->tenant_id,
                    sourceType: 'vehicle_finance_installment',
                    sourceId: (int) $installment->getKey(),
                    organizationUnitId: $installment->organization_unit_id,
                    sourceDocumentNumber: $agreement->agreement_number.'-'.$installment->installment_number,
                    sourceDocumentDate: $installment->due_date->toDateString(),
                    sourceSubtotal: $this->math->add($this->math->add((string) $installment->principal_due, (string) $installment->interest_due), (string) $installment->fee_due),
                    sourceGrandTotal: (string) $installment->total_due,
                )],
                sourceLines: $sourceLines,
            ));

            $installment->invoice_id = $invoice->getKey();
            $installment->row_version = $expectedVersion + 1;
            $installment->updated_by = $userId;
            $installment->save();

            return $invoice;
        });
    }

    public function refreshDueStatuses(int $tenantId, ?int $organizationUnitId, ?string $asAt = null): int
    {
        $date = $asAt ?? $this->timezones->todayDateString($tenantId, $organizationUnitId);
        $eligible = VehicleFinanceInstallment::query()
            ->forContext($tenantId, $organizationUnitId)
            ->whereNotIn('status', [VehicleFinanceInstallmentStatus::Waived->value, VehicleFinanceInstallmentStatus::Reversed->value])
            ->whereRelation('financeAgreement', 'status', VehicleFinanceAgreementStatus::Active->value);
        $updated = 0;

        foreach ((clone $eligible)->select('id')->lazyById(200) as $candidate) {
            $updated += (int) DB::transaction(function () use ($eligible, $candidate, $date): bool {
                $installment = (clone $eligible)->with(['invoice.balance', 'financeAgreement'])->lockForUpdate()->find($candidate->id);
                if ($installment === null) {
                    return false;
                }

                $invoice = $installment->invoice;
                if ($invoice === null || in_array($invoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true)) {
                    $installment->resetSettlement();
                } else {
                    $posted = in_array($invoice->status, [InvoiceStatus::Posted, InvoiceStatus::PartiallyPaid, InvoiceStatus::Paid], true);
                    $balance = $invoice->balance?->remaining_amount ?? $invoice->balance_due;
                    $paid = $posted ? $this->math->sub($invoice->grand_total, $balance) : '0.000000';
                    $paid = $this->math->isNegative($paid) ? '0.000000' : $paid;
                    $remaining = $this->math->sub($installment->total_due, $paid);
                    $installment->paid_amount = $this->math->isNegative($remaining) ? $installment->total_due : $paid;
                    $installment->balance_due = $this->math->isNegative($remaining) ? '0.000000' : $remaining;
                }

                $old = $installment->status;
                $installment->status = $installment->statusOn($date, $this->math);
                if (! $installment->isDirty(['status', 'invoice_id', 'paid_amount', 'balance_due'])) {
                    return false;
                }

                $installment->row_version += 1;
                $installment->save();
                $this->recordHistory($installment->financeAgreement, $old->value, $installment->status->value, null, $installment->id);

                return true;
            });
        }

        return $updated;
    }

    public function paginate(int $tenantId, ?int $organizationUnitId, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = VehicleFinanceAgreement::query()->forContext($tenantId, $organizationUnitId)
            ->with(! empty($filters['summary_only']) ? ['vehicle.make', 'vehicle.model'] : $this->relations());

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn (Builder $scope) => $scope
                ->where('agreement_number', 'like', "%{$search}%")
                ->orWhere('supplier_name_snapshot', 'like', "%{$search}%")
                ->orWhere('vehicle_label_snapshot', 'like', "%{$search}%")
                ->orWhereHas('supplier', fn (Builder $s) => $s->where('name', 'like', "%{$search}%"))
                ->orWhereHas('vehicle', fn (Builder $v) => $v->where(fn (Builder $vehicle) => $vehicle
                    ->where('vehicle_number', 'like', "%{$search}%")->orWhere('registration_number', 'like', "%{$search}%"))));
        }

        foreach (['supplier_id', 'vehicle_id', 'status'] as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $query->where($key, $filters[$key]);
            }
        }

        return $query->latest('agreement_date')->latest('id')->paginate($perPage);
    }

    public function relations(): array
    {
        return ['supplier', 'vehicle.make', 'vehicle.model', 'currency', 'taxGroup', 'installments.invoice'];
    }

    private function assertAgreementVersion(VehicleFinanceAgreement $agreement, int $expectedVersion): void
    {
        if ((int) $agreement->row_version !== $expectedVersion) {
            throw new ConflictHttpException('The vehicle finance agreement changed after it was loaded. Reload and review the latest version.');
        }
    }

    private function assertInstallmentVersion(VehicleFinanceInstallment $installment, int $expectedVersion): void
    {
        if ((int) $installment->row_version !== $expectedVersion) {
            throw new ConflictHttpException('The vehicle finance installment changed after it was loaded. Reload and review the latest version.');
        }
    }

    private function recordHistory(
        VehicleFinanceAgreement $agreement,
        ?string $oldStatus,
        string $newStatus,
        ?int $userId,
        ?int $installmentId = null,
        ?string $reason = null,
    ): void {
        VehicleFinanceStatusHistory::query()->create([
            'tenant_id' => $agreement->tenant_id,
            'organization_unit_id' => $agreement->organization_unit_id,
            'finance_agreement_id' => $agreement->getKey(),
            'installment_id' => $installmentId,
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'reason' => $reason,
            'changed_by' => $userId,
            'changed_at' => now(),
        ]);
    }
}
