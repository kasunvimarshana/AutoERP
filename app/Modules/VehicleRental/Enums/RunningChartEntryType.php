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

enum RunningChartEntryType: string
{
    case Combined = 'combined';
    case Customer = 'customer';
    case Owner = 'owner';

    public function label(): string
    {
        return match ($this) {
            self::Combined => 'Combined (Customer & Owner)',
            self::Customer => 'Customer-specific',
            self::Owner => 'Owner-specific',
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<string> */
    public function overlappingTypes(): array
    {
        return $this === self::Combined ? self::values() : [$this->value, self::Combined->value];
    }
}
