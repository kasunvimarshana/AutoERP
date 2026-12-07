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

use InvalidArgumentException;
use Modules\Payment\Contracts\PaymentAllocationPolicyInterface;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\Payment;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Models\CustomerAgreement;

final readonly class RentalDepositAllocationPolicy implements PaymentAllocationPolicyInterface
{
    public function __construct(private RentalInvoiceQuery $invoices) {}

    public function assertCanAllocate(Payment $payment, int $invoiceId): void
    {
        if ($payment->source_type === PaymentSourceType::RentalDepositRequirement->value) {
            throw new InvalidArgumentException('The original agreement for this legacy security deposit must be verified before it can be applied.');
        }
        if ($payment->source_type !== PaymentSourceType::RentalAgreementDeposit->value) {
            return;
        }

        if ($payment->organization_unit_id === null || $payment->source_id === null) {
            throw new InvalidArgumentException('The rental deposit has no agreement in its organization.');
        }

        $context = new AgreementContext($payment->tenant_id, $payment->organization_unit_id, (int) $payment->created_by);
        $agreement = CustomerAgreement::query()->forContext($context->tenantId, $context->organizationUnitId)
            ->where('customer_id', $payment->party_id)
            ->find($payment->source_id);

        if ($agreement === null || ! $this->invoices->forAgreement($context, $agreement)->whereKey($invoiceId)->exists()) {
            throw new InvalidArgumentException('Security deposits can only be allocated to invoices of their rental agreement.');
        }
    }
}
