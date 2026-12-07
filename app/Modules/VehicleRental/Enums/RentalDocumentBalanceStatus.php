<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum RentalDocumentBalanceStatus: string
{
    case Unposted = 'unposted';
    case Cancelled = 'cancelled';
    case Unpaid = 'unpaid';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';
    case Overdue = 'overdue';
    case Overpaid = 'overpaid';
    case CreditAvailable = 'credit_available';
    case CreditPartiallyApplied = 'credit_partially_applied';
    case CreditApplied = 'credit_applied';

    public function label(): string
    {
        return match ($this) {
            self::Unposted => 'Awaiting posting',
            self::Cancelled => 'Closed',
            self::Paid => 'Settled',
            self::PartiallyPaid => 'Partially settled',
            default => ucfirst(str_replace('_', ' ', $this->value)),
        };
    }
}
