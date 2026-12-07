<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\DTOs;

use Modules\Payroll\Enums\PayRunType;

final readonly class CreateOffCyclePayRunData
{
    /** @param array<int, int> $adjustmentVersions */
    public function __construct(
        public int $payPeriodId,
        public PayRunType $type,
        public array $adjustmentVersions,
        public string $employeeContribution,
        public string $employerContribution,
        public string $withholdingTax,
        public string $assessmentReference,
    ) {}
}
