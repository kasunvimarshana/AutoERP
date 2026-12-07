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

enum RevenueLicenceExpiryStatus: string
{
    case Expired = 'expired';
    case Missing = 'missing';
    case ExpiringSoon = 'expiring_soon';
    case Active = 'active';

    public function label(): string
    {
        return match ($this) {
            self::Expired => 'Expired',
            self::Missing => 'Needs review',
            self::ExpiringSoon => 'Expiring soon',
            self::Active => 'Valid',
        };
    }
}
