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
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use RuntimeException;

final class AgreementNumberService
{
    private const CUSTOMER_DOCUMENT_TYPE = 'vehicle_rental_customer_agreement';

    private const OWNER_DOCUMENT_TYPE = 'vehicle_rental_owner_agreement';

    private const CUSTOMER_PREFIX = 'VRC-{PERIOD}-';

    private const OWNER_PREFIX = 'VRO-{PERIOD}-';

    private const PERIOD_TYPE = 'yearly';

    private const PADDING = 5;

    public function __construct(private readonly GenerateSequenceNumberService $sequences) {}

    public function next(AgreementKind $kind, AgreementContext $context, ?string $agreedOn = null): string
    {
        $model = $kind === AgreementKind::Customer ? CustomerAgreement::class : OwnerAgreement::class;
        $docType = $kind === AgreementKind::Customer
            ? self::CUSTOMER_DOCUMENT_TYPE
            : self::OWNER_DOCUMENT_TYPE;
        $prefix = $kind === AgreementKind::Customer
            ? self::CUSTOMER_PREFIX
            : self::OWNER_PREFIX;

        $result = $this->sequences->execute([
            'tenant_id' => $context->tenantId,
            'organization_unit_id' => null,
            'document_type' => $docType,
            'period_type' => self::PERIOD_TYPE,
            'at_date' => $agreedOn,
            'prefix' => $prefix,
            'padding' => self::PADDING,
        ],
            numberExists: static fn (string $number): bool => $model::query()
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
