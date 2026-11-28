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
use Modules\Invoice\Contracts\InvoiceSourceRestorationHandlerInterface;
use Modules\Invoice\Data\InvoiceSourceRestorationContext;
use Modules\Invoice\Models\InvoiceSource;
use Modules\VehicleRental\Enums\AgreementAdjustmentStatus;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\BillingFinalizationMode;
use Modules\VehicleRental\Enums\RentalExpenseAllocationStatus;
use Modules\VehicleRental\Models\AgreementAdjustment;
use Modules\VehicleRental\Models\AgreementAdjustmentHistory;
use Modules\VehicleRental\Models\BillingCycle;
use Modules\VehicleRental\Models\RentalExpenseAllocation;
use Modules\VehicleRental\Models\VehicleFinanceInstallment;

final class VehicleRentalInvoiceRestorationHandler implements InvoiceSourceRestorationHandlerInterface
{
    public function supports(InvoiceSourceRestorationContext $context): bool
    {
        return BillingCycle::query()
            ->where('tenant_id', $context->tenantId)
            ->where(function (Builder $b) use ($context): void {
                $b->where('initial_invoice_id', $context->invoiceId)
                    ->orWhere('supplementary_invoice_id', $context->invoiceId)
                    ->orWhere('final_invoice_id', $context->invoiceId);
            })
            ->exists()
            || RentalExpenseAllocation::query()
                ->where('tenant_id', $context->tenantId)
                ->where('invoice_id', $context->invoiceId)
                ->exists()
            || AgreementAdjustment::query()
                ->where('tenant_id', $context->tenantId)
                ->where('invoice_id', $context->invoiceId)
                ->exists()
            || VehicleFinanceInstallment::query()
                ->where('tenant_id', $context->tenantId)
                ->where('invoice_id', $context->invoiceId)
                ->exists()
            || InvoiceSource::query()
                ->where('tenant_id', $context->tenantId)
                ->where('invoice_id', $context->invoiceId)
                ->where(function (Builder $b): void {
                    $b->where('source_type', 'like', 'vehicle_rental_%')
                        ->orWhere('source_type', 'like', 'rental_%')
                        ->orWhere('source_type', 'vehicle_finance_installment');
                })
                ->exists();
    }

    public function restore(InvoiceSourceRestorationContext $context): void
    {
        $action = $context->terminalStatus->value;
        $reason = $context->reason ?? "Invoice #{$context->invoiceId} {$action}";

        // 1. Billing Cycles directly referencing this invoice
        $cycles = BillingCycle::query()
            ->where('tenant_id', $context->tenantId)
            ->where(function (Builder $b) use ($context): void {
                $b->where('initial_invoice_id', $context->invoiceId)
                    ->orWhere('supplementary_invoice_id', $context->invoiceId)
                    ->orWhere('final_invoice_id', $context->invoiceId);
            })
            ->where('status', '!=', BillingCycleStatus::Cancelled)
            ->lockForUpdate()
            ->get();

        $handledCycleIds = [];
        foreach ($cycles as $cycle) {
            $handledCycleIds[] = $cycle->id;
            if ($cycle->supplementary_invoice_id === $context->invoiceId) {
                $cycle->supplementary_invoice_id = null;
                $cycle->status = BillingCycleStatus::Stage2Attached;
                $cycle->finalization_mode = BillingFinalizationMode::SupplementaryInvoice;
                $cycle->finalized_at = null;
                $cycle->finalized_by = null;
                if ($cycle->initial_invoice_id !== null && $cycle->initialInvoice) {
                    $cycle->total_billed_amount = (string) $cycle->initialInvoice->grand_total;
                    $cycle->tax_amount = (string) $cycle->initialInvoice->tax_total;
                } else {
                    $cycle->total_billed_amount = '0.000000';
                    $cycle->tax_amount = '0.000000';
                }
                $cycle->notes = trim(($cycle->notes ?? '')."\n[Supplementary {$action}]: Invoice #{$context->invoiceId} {$action}: {$reason}");
            } elseif ($cycle->owner_agreement_id !== null && $cycle->initial_invoice_id === null && $cycle->final_invoice_id === $context->invoiceId) {
                $cycle->final_invoice_id = null;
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
            ->where('invoice_id', $context->invoiceId)
            ->lockForUpdate()
            ->get();

        foreach ($adjustments as $adj) {
            $fromStatus = $adj->status;
            $adj->invoice_id = null;
            $adj->status = AgreementAdjustmentStatus::Authorized;
            $adj->row_version += 1;
            $adj->save();

            $history = new AgreementAdjustmentHistory;
            $history->tenant_id = $context->tenantId;
            $history->adjustment_id = $adj->id;
            $history->from_status = $fromStatus;
            $history->to_status = AgreementAdjustmentStatus::Authorized;
            $history->reason = "Restored on invoice #{$context->invoiceId} {$action}: {$reason}";
            $history->user_id = $context->actorId;
            $history->save();
        }

        // 4. Vehicle finance installments linked to this invoice
        $installments = VehicleFinanceInstallment::query()
            ->where('tenant_id', $context->tenantId)
            ->where('invoice_id', $context->invoiceId)
            ->lockForUpdate()
            ->get();

        foreach ($installments as $inst) {
            $inst->invoice_id = null;
            $inst->row_version += 1;
            $inst->save();
        }

        // 5. Billing cycles linked via invoice sources
        $sources = InvoiceSource::query()
            ->where('tenant_id', $context->tenantId)
            ->where('invoice_id', $context->invoiceId)
            ->where('source_type', 'like', 'vehicle_rental_billing_cycle%')
            ->get();

        foreach ($sources as $source) {
            $sid = (int) $source->source_id;
            if (in_array($sid, $handledCycleIds, true)) {
                continue;
            }
            $cycle = BillingCycle::query()
                ->where('tenant_id', $context->tenantId)
                ->where('id', $sid)
                ->where('status', '!=', BillingCycleStatus::Cancelled)
                ->lockForUpdate()
                ->first();
            if ($cycle) {
                if ($cycle->supplementary_invoice_id === $context->invoiceId) {
                    $cycle->supplementary_invoice_id = null;
                    $cycle->status = BillingCycleStatus::Stage2Attached;
                    $cycle->finalization_mode = BillingFinalizationMode::SupplementaryInvoice;
                    $cycle->finalized_at = null;
                    $cycle->finalized_by = null;
                    if ($cycle->initial_invoice_id !== null && $cycle->initialInvoice) {
                        $cycle->total_billed_amount = (string) $cycle->initialInvoice->grand_total;
                        $cycle->tax_amount = (string) $cycle->initialInvoice->tax_total;
                    } else {
                        $cycle->total_billed_amount = '0.000000';
                        $cycle->tax_amount = '0.000000';
                    }
                    $cycle->notes = trim(($cycle->notes ?? '')."\n[Supplementary {$action}]: Linked invoice #{$context->invoiceId} {$action}: {$reason}");
                } elseif ($cycle->owner_agreement_id !== null && $cycle->initial_invoice_id === null && $cycle->final_invoice_id === $context->invoiceId) {
                    $cycle->final_invoice_id = null;
                    $cycle->finalization_mode = BillingFinalizationMode::SupplementaryInvoice;
                    $cycle->finalized_at = null;
                    $cycle->finalized_by = null;
                    $cycle->status = $cycle->charts()->exists() ? BillingCycleStatus::Stage2Attached : BillingCycleStatus::Draft;
                    $cycle->notes = trim(($cycle->notes ?? '')."\n[Owner Settlement {$action}]: Linked bill #{$context->invoiceId} {$action}: {$reason}");
                } else {
                    $cycle->status = BillingCycleStatus::Cancelled;
                    $cycle->notes = trim(($cycle->notes ?? '')."\n[{$action}]: Linked invoice #{$context->invoiceId} {$action}: {$reason}");
                }
                $cycle->row_version += 1;
                $cycle->save();
            }
        }
    }
}
