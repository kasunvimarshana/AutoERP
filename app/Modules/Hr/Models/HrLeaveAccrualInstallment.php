<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use LogicException;
use Modules\Core\Models\TenantOwnedModel;

final class HrLeaveAccrualInstallment extends TenantOwnedModel
{
    protected $table = 'hr_leave_accrual_installments';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        $preventChanges = static function (): never {
            throw new LogicException('Posted leave accrual installments are immutable.');
        };
        self::updating($preventChanges);
        self::deleting($preventChanges);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'period_start' => 'date',
            'available_on' => 'date',
            'earned_days' => 'decimal:2',
            'credited_days' => 'decimal:2',
        ]);
    }
}
