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

use Modules\Core\Models\TenantOwnedModel;

final class HrAttendanceManualOverride extends TenantOwnedModel
{
    protected $table = 'hr_attendance_manual_overrides';

    protected $guarded = ['id'];
}
