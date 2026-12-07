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

final class HrAttendancePeriodClosure extends TenantOwnedModel
{
    protected $table = 'hr_attendance_period_closures';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();
        $preventChanges = static function (): never {
            throw new LogicException('Attendance period closures are immutable.');
        };
        self::updating($preventChanges);
        self::deleting($preventChanges);
    }
}
