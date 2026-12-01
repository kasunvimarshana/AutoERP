<?php

declare(strict_types=1);

namespace Modules\VehicleRental\Services;

use Modules\Payment\Contracts\PaymentReceiptAgreementReferenceInterface;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\Payment;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;

final class RentalPaymentAgreementReference implements PaymentReceiptAgreementReferenceInterface
{
    public function resolve(Payment $payment): ?string
    {
        $source = PaymentSourceType::tryFrom((string) $payment->source_type);
        $query = match (true) {
            $source === PaymentSourceType::RentalOwnerPayment,
            $payment->source_type === null && $payment->party_type === 'supplier' => OwnerAgreement::query()->where('supplier_id', $payment->party_id),
            in_array($source, [PaymentSourceType::RentalCustomerPayment, PaymentSourceType::RentalAgreementDeposit, PaymentSourceType::RentalAgreementAdvance], true),
            $payment->source_type === null && $payment->party_type === 'customer' => CustomerAgreement::query()->where('customer_id', $payment->party_id),
            default => null,
        };

        return $query?->where('organization_unit_id', $payment->organization_unit_id)
            ->whereKey($payment->source_id)->value('reference');
    }
}
