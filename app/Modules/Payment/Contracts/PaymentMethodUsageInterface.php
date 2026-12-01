<?php

declare(strict_types=1);

namespace Modules\Payment\Contracts;

use Modules\Payment\Models\PaymentMethod;

interface PaymentMethodUsageInterface
{
    public const TAG = 'payment.method-usage';

    public function assertDeletable(PaymentMethod $method): void;
}
