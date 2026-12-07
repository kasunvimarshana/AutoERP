<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Contracts;

interface EmployeeArchiveBlockerInterface
{
    public const TAG = 'hr.employee_archive_blocker';

    public function blockingReason(int $tenantId, int $employeeId): ?string;
}
