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
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Models\BillingCycle;
use RuntimeException;

final class BillingCycleNumberService
{
    private const DOCUMENT_TYPE = 'vehicle_rental_billing_cycle';

    private const PREFIX = 'VRBC-{PERIOD}-';

    private const PERIOD_TYPE = 'yearly';

    private const PADDING = 5;

    public function __construct(private readonly GenerateSequenceNumberService $sequences) {}

    public function next(AgreementContext $context, ?string $atDate = null): string
    {
        $result = $this->sequences->execute([
            'tenant_id' => $context->tenantId,
            'organization_unit_id' => null,
            'document_type' => self::DOCUMENT_TYPE,
            'period_type' => self::PERIOD_TYPE,
            'at_date' => $atDate,
            'prefix' => self::PREFIX,
            'padding' => self::PADDING,
        ],
            numberExists: static fn (string $number): bool => BillingCycle::query()
                ->forTenant($context->tenantId)
                ->where('cycle_number', $number)
                ->exists(),
            maxLength: 64,
        );

        if ($result->isFailure()) {
            throw new RuntimeException($result->errorOrFail()->message);
        }

        return (string) $result->valueOrFail()['generated_number'];
    }
}
