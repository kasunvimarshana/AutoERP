<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvimarshana@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Enums;

enum RevenueLicenceEvidence: string
{
    case Document = 'document';
    case Legacy = 'legacy';
    case MissingExpiry = 'missing_expiry';
    case InvalidDates = 'invalid_dates';
    case FutureIssue = 'future_issue';
    case Inactive = 'inactive';
    case NoRecord = 'no_record';

    public function label(string $document = 'licence'): string
    {
        return match ($this) {
            self::Document => 'Vehicle document',
            self::Legacy => 'Legacy vehicle metadata',
            self::MissingExpiry => 'Expiry date missing',
            self::InvalidDates => "Invalid {$document} dates",
            self::FutureIssue => 'Issue date is in the future',
            self::Inactive => "Pending or revoked {$document}",
            self::NoRecord => "No {$document} on file",
        };
    }
}
