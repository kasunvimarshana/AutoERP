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

final class HrLeaveCarryover extends TenantOwnedModel
{
    protected $table = 'hr_leave_carryovers';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        self::updating(static function (self $carryover): void {
            if ($carryover->isDirty(['tenant_id', 'source_balance_id', 'target_balance_id', 'days', 'expires_on'])
                || bccomp($carryover->expired_days, (string) $carryover->getOriginal('expired_days'), 2) < 0) {
                throw new LogicException('A posted leave carry-forward can only record additional expiry.');
            }
        });
        self::deleting(static function (): never {
            throw new LogicException('Posted leave carry-forwards cannot be deleted.');
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'row_version' => 'integer',
            'days' => 'decimal:2',
            'expired_days' => 'decimal:2',
            'expires_on' => 'date',
        ]);
    }
}
