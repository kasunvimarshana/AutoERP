<?php

declare(strict_types=1);

namespace Modules\Expense\Services;

use InvalidArgumentException;
use Modules\Expense\Models\Expense;
use Modules\Payment\Contracts\PaymentMethodUsageInterface;
use Modules\Payment\Models\PaymentMethod;

final class ExpensePaymentMethodUsage implements PaymentMethodUsageInterface
{
    public function assertDeletable(PaymentMethod $method): void
    {
        if (Expense::query()->where('payment_method_id_snapshot', $method->getKey())->exists()) {
            throw new InvalidArgumentException('Payment methods used by expenses cannot be deleted; deactivate the method instead.');
        }
    }
}
