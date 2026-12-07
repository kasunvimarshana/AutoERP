<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Invoice\Contracts\InvoicePaymentMethodProviderInterface;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\PaymentAllocation;

final class InvoicePaymentMethodProvider implements InvoicePaymentMethodProviderInterface
{
    public function __construct(
        private readonly TenantExecutionContextInterface $executionContext,
    ) {}

    public function namesForInvoice(
        int $invoiceId,
        int $tenantId,
        ?int $organizationUnitId,
    ): array {
        return $this->executionContext->runForTenant(
            $tenantId,
            fn (): array => $this->scopedNames($invoiceId, $tenantId, $organizationUnitId),
        );
    }

    /** @return list<string> */
    private function scopedNames(int $invoiceId, int $tenantId, ?int $organizationUnitId): array
    {
        return $this->activeAllocations($invoiceId, $tenantId, $organizationUnitId)->orderBy('payment_id')->get()
            ->flatMap(static fn (PaymentAllocation $allocation) => $allocation->payment?->lines ?? collect())
            ->pluck('payment_method_name_snapshot')
            ->map(static fn (mixed $name): string => trim((string) $name))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function settledAllocationsForInvoice(
        int $invoiceId,
        int $tenantId,
        ?int $organizationUnitId,
        InvoiceDirection $invoiceDirection,
        string $partyType,
        int $partyId,
    ): array {
        $direction = $invoiceDirection === InvoiceDirection::Outbound ? PaymentDirection::Inbound : PaymentDirection::Outbound;

        return $this->executionContext->runForTenant($tenantId, fn (): array => $this->activeAllocations($invoiceId, $tenantId, $organizationUnitId)
            ->withWhereHas('payment', fn ($payment) => $payment
                ->where('tenant_id', $tenantId)
                ->where('organization_unit_id', $organizationUnitId)
                ->where('party_type', $partyType)
                ->where('party_id', $partyId)
                ->where('direction', $direction)
                ->where('posting_status', PaymentPostingStatus::Posted))
            ->orderBy('allocation_date')
            ->orderBy('id')
            ->get()
            ->map(static fn (PaymentAllocation $allocation): array => [
                'number' => $allocation->payment->payment_number,
                'date' => $allocation->allocation_date?->toDateString(),
                'method' => $allocation->payment->lines->pluck('payment_method_name_snapshot')->filter()->unique()->implode(', '),
                'amount' => (string) $allocation->allocated_amount,
                'description' => PaymentSourceType::tryFrom((string) $allocation->payment->source_type)?->isRentalDeposit()
                    ? 'Security deposit applied' : null,
            ])->all(),
        );
    }

    /** @return Builder<PaymentAllocation> */
    private function activeAllocations(int $invoiceId, int $tenantId, ?int $organizationUnitId): Builder
    {
        return PaymentAllocation::query()
            ->with(['payment.lines' => static fn ($query) => $query->orderBy('line_number')])
            ->where('invoice_id', $invoiceId)
            ->where('tenant_id', $tenantId)
            ->where('organization_unit_id', $organizationUnitId)
            ->where('status', AllocationStatus::Active->value);
    }
}
