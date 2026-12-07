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

enum RentalFleetOwnership: string
{
    case Company = 'company';
    case OwnerLeased = 'owner_leased';
    case Unverified = 'unverified';

    public function label(): string
    {
        return match ($this) {
            self::Company => 'Company Owned',
            self::OwnerLeased => 'Owner Leased',
            self::Unverified => 'Supply unverified',
        };
    }
}
