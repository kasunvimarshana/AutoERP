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

enum AdjustmentType: string
{
    case Addition = 'addition';
    case Deduction = 'deduction';
    case RetroPay = 'retro_pay';
    case Reimbursement = 'reimbursement';
    case Correction = 'correction';
    case Bonus = 'bonus';

    public function label(): string
    {
        return match ($this) {
            self::Addition => 'Addition',
            self::Deduction => 'Deduction',
            self::RetroPay => 'Retroactive pay',
            self::Reimbursement => 'Reimbursement',
            self::Correction => 'Deduction correction',
            self::Bonus => 'Bonus',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
