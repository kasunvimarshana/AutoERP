<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Enums;

enum PayRunType: string
{
    case Standard = 'standard';
    case Supplementary = 'supplementary';
    case Correction = 'correction';
    case Bonus = 'bonus';

    public function isOffCycle(): bool
    {
        return in_array($this, [self::Supplementary, self::Bonus], true);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
