<?php

declare(strict_types=1);

namespace Modules\Payment\Contracts;

use Modules\Payment\Models\Payment;

interface PaymentReceiptAgreementReferenceInterface
{
    public const TAG = 'payment.receipt-agreement-reference';

    public function resolve(Payment $payment): ?string;
}
