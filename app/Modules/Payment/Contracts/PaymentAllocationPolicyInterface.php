<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Contracts;

use Modules\Payment\Models\Payment;

interface PaymentAllocationPolicyInterface
{
    public const TAG = 'payment.allocation-policies';

    public function assertCanAllocate(Payment $payment, int $invoiceId): void;
}
