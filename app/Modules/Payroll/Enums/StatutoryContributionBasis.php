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

enum StatutoryContributionBasis: string
{
    // Keep the persisted value used by existing contribution rules.
    case EligibleEarnings = 'basic';
    case BasicSalary = 'base_salary';
}
