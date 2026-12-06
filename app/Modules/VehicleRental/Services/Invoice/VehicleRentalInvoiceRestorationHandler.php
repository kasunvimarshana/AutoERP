<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services\Invoice;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Contracts\InvoiceSourceRestorationHandlerInterface;
use Modules\Invoice\Data\InvoiceSourceRestorationContext;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Models\Invoice;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\BillingFinalizationMode;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\VehicleFinanceInstallment;
use Modules\VehicleRental\Models\VehicleFinanceStatusHistory;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class VehicleRentalInvoiceRestorationHandler implements InvoiceSourceRestorationHandlerInterface
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function supports(InvoiceSourceRestorationContext $context): bool
    {
        return $this->cyclesForInvoice($context)->exists()
            || RentalExpenseAllocation::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('invoice_id', $context->invoiceId)
                ->exists()
            || AgreementAdjustment::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('invoice_id', $context->invoiceId)
                ->exists()
            || VehicleFinanceInstallment::query()
                ->where('tenant_id', $context->tenantId)
                ->where('organization_unit_id', $context->organizationUnitId)
                ->where('invoice_id', $context->invoiceId)
                ->exists();
    }

    public function restore(InvoiceSourceRestorationContext $context): void
    {
        $action = $context->terminalStatus->value;
        $reason = $context->reason ?? "Invoice #{$context->invoiceId} {$action}";

        // 1. Billing Cycles directly referencing this invoice
        $cycles = $this->cyclesForInvoice($context)
            ->with('initialInvoice.balance')
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->lockForUpdate()
            ->get();

        foreach ($cycles as $cycle) {
            if ($cycle->initial_invoice_id === $context->invoiceId) {
                $dependentIds = array_filter([$cycle->supplementary_invoice_id, $cycle->final_invoice_id]);
                if ($dependentIds !== [] && Invoice::query()
                    ->where('tenant_id', $context->tenantId)
                    ->where('organization_unit_id', $context->organizationUnitId)
                    ->whereKey($dependentIds)
                    ->whereNotIn('status', [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed])
                    ->lockForUpdate()
                    ->first(['id']) !== null) {
                    throw new ConflictHttpException('Release the supplementary or final billing document before releasing its provisional invoice.');
                }
            }

            if ($cycle->supplementary_invoice_id === $context->invoiceId) {
                $cycle->supplementary_invoice_id = null;
                $cycle->status = BillingCycleStatus::Stage2Attached;
                $cycle->finalization_mode = BillingFinalizationMode::SupplementaryInvoice;
                $cycle->finalized_at = null;
                $cycle->finalized_by = null;
                if ($cycle->initial_invoice_id !== null && $cycle->initialInvoice) {
                    $cycle->total_billed_amount = (string) $cycle->initialInvoice->grand_total;
                    $cycle->tax_amount = (string) $cycle->initialInvoice->tax_total;
                    $cycle->total_paid_amount = $cycle->initialInvoice->balance?->paid_amount ?? $cycle->initialInvoice->paid_total;
                } else {
                    $cycle->total_billed_amount = '0.000000';
                    $cycle->tax_amount = '0.000000';
                    $cycle->total_paid_amount = '0.000000';
                }
                $cycle->notes = trim(($cycle->notes ?? '')."\n[Supplementary {$action}]: Invoice #{$context->invoiceId} {$action}: {$reason}");
            } elseif ($cycle->owner_agreement_id !== null && $cycle->initial_invoice_id === null && $cycle->final_invoice_id === $context->invoiceId) {
                $cycle->final_invoice_id = null;
                $cycle->total_billed_amount = '0.000000';
                $cycle->total_paid_amount = '0.000000';
                $cycle->tax_amount = '0.000000';
                $cycle->finalization_mode = BillingFinalizationMode::SupplementaryInvoice;
                $cycle->finalized_at = null;
                $cycle->finalized_by = null;
                $cycle->status = $cycle->charts()->exists() ? BillingCycleStatus::Stage2Attached : BillingCycleStatus::Draft;
                $cycle->notes = trim(($cycle->notes ?? '')."\n[Owner Settlement {$action}]: Settlement bill #{$context->invoiceId} {$action}: {$reason}");
            } else {
                $cycle->status = BillingCycleStatus::Cancelled;
                $cycle->notes = trim(($cycle->notes ?? '')."\n[{$action}]: Invoice #{$context->invoiceId} {$action}: {$reason}");
            }
            $cycle->row_version += 1;
            $cycle->save();
        }

        // 2. Unlink any rental expense allocations linked to this invoice
        $allocations = RentalExpenseAllocation::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('invoice_id', $context->invoiceId)
            ->lockForUpdate()
            ->get();

        foreach ($allocations as $alloc) {
            $alloc->invoice_id = null;
            $alloc->status = RentalExpenseAllocationStatus::Confirmed;
            $alloc->row_version += 1;
            $alloc->save();
        }

        // 3. Unlink and restore agreement adjustments linked to this invoice
        $adjustments = AgreementAdjustment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('invoice_id', $context->invoiceId)
            ->where('status', '!=', AgreementAdjustmentStatus::Voided)
            ->with(['history' => fn ($history) => $history
                ->where('from_status', AgreementAdjustmentStatus::Draft)
                ->where('to_status', AgreementAdjustmentStatus::Applied)])
            ->lockForUpdate()
            ->get();

        foreach ($adjustments as $adj) {
            $fromStatus = $adj->status;
            if ($adj->history->isNotEmpty()) {
                $adj->status = AgreementAdjustmentStatus::Voided;
            } else {
                $adj->invoice_id = null;
                $adj->status = AgreementAdjustmentStatus::Authorized;
            }
            $adj->row_version += 1;
            $adj->save();

            $history = new AgreementAdjustmentHistory;
            $history->tenant_id = $context->tenantId;
            $history->adjustment_id = $adj->id;
            $history->from_status = $fromStatus;
            $history->to_status = $adj->status;
            $history->reason = "Invoice #{$context->invoiceId} {$action}: {$reason}";
            $history->user_id = $context->actorId;
            $history->save();
        }

        // 4. Vehicle finance installments linked to this invoice
        $installments = VehicleFinanceInstallment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where('invoice_id', $context->invoiceId)
            ->lockForUpdate()
            ->get();

        foreach ($installments as $installment) {
            $date = $this->timezones->todayDateString($context->tenantId, $installment->organization_unit_id);
            $old = $installment->status;
            $installment->resetSettlement();
            $installment->status = $installment->statusOn($date, $this->math);
            $installment->row_version += 1;
            $installment->save();

            VehicleFinanceStatusHistory::query()->create([
                'tenant_id' => $installment->tenant_id,
                'organization_unit_id' => $installment->organization_unit_id,
                'finance_agreement_id' => $installment->finance_agreement_id,
                'installment_id' => $installment->id,
                'old_status' => $old->value,
                'new_status' => $installment->status->value,
                'reason' => $reason,
                'changed_by' => $context->actorId,
                'changed_at' => now(),
            ]);
        }
    }

    private function cyclesForInvoice(InvoiceSourceRestorationContext $context): Builder
    {
        return BillingCycle::query()
            ->where('tenant_id', $context->tenantId)
            ->where('organization_unit_id', $context->organizationUnitId)
            ->where(fn (Builder $query) => $query
                ->where('initial_invoice_id', $context->invoiceId)
                ->orWhere('supplementary_invoice_id', $context->invoiceId)
                ->orWhere('final_invoice_id', $context->invoiceId));
    }
}
