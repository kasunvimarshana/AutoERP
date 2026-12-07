<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Modules\Sequence\Services\Sequences\GenerateSequenceNumberService;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Models\RunningChart;
use RuntimeException;

final class RunningChartNumberService
{
    private const DOCUMENT_TYPE = 'vehicle_rental_running_chart';

    private const PREFIX = 'RC-{PERIOD}-';

    private const PERIOD_TYPE = 'yearly';

    private const PADDING = 5;

    public function __construct(private readonly GenerateSequenceNumberService $sequences) {}

    public function next(AgreementContext $context, ?string $usageDate = null): string
    {
        $atDate = $usageDate !== null && trim($usageDate) !== ''
            ? substr($usageDate, 0, 10)
            : null;

        $result = $this->sequences->execute([
            'tenant_id' => $context->tenantId,
            'organization_unit_id' => null,
            'document_type' => self::DOCUMENT_TYPE,
            'period_type' => self::PERIOD_TYPE,
            'at_date' => $atDate,
            'prefix' => self::PREFIX,
            'padding' => self::PADDING,
        ],
            numberExists: static fn (string $number): bool => RunningChart::query()
                ->forTenant($context->tenantId)
                ->where('reference', $number)
                ->exists(),
            maxLength: AgreementFields::REFERENCE_LENGTH,
        );

        if ($result->isFailure()) {
            throw new RuntimeException($result->errorOrFail()->message);
        }

        return (string) $result->valueOrFail()['generated_number'];
    }
}
