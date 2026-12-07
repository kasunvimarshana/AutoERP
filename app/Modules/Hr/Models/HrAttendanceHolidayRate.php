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

final class HrAttendanceHolidayRate extends TenantOwnedModel
{
    protected $table = 'hr_attendance_holiday_rates';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        parent::booted();

        $retain = static function (): never {
            throw new LogicException('Recorded holiday overtime rates cannot be changed or deleted.');
        };
        self::updating($retain);
        self::deleting($retain);
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['multiplier' => 'decimal:2']);
    }
}
