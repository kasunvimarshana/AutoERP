<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Services\Sequences;

use Illuminate\Database\UniqueConstraintViolationException;
use InvalidArgumentException;
use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class CreateSequenceService
{
    public function __construct(
        private readonly SequenceRepositoryInterface $sequences,
        private readonly SequenceDomainServiceInterface $domain,
    ) {}

    public function execute(array $payload): Result
    {
        try {
            $tenantId = $this->domain->normalizeNextNumber($payload['tenant_id'] ?? null);
            $organizationUnitId = isset($payload['organization_unit_id'])
                ? $this->domain->normalizeNextNumber($payload['organization_unit_id'])
                : null;
            $documentType = $this->domain->normalizeDocumentType($payload['document_type'] ?? '');
            $periodType = $this->domain->normalizePeriodType($payload['period_type'] ?? null);
            $periodValue = $this->domain->resolvePeriodValue($periodType, $payload['period_value'] ?? null, $payload['at_date'] ?? null, $tenantId, $organizationUnitId);

            $record = $this->sequences->create($this->domain->numberSettings($payload) + [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $organizationUnitId,
                'document_type' => $documentType,
                'period_type' => $periodType,
                'period_value' => $periodValue,
                'scope_key' => $this->domain->scopeKey($organizationUnitId, $periodValue),
                'metadata' => $payload['metadata'] ?? [],
                'row_version' => 1,
            ]);

            return Result::success($record);
        } catch (InvalidArgumentException $exception) {
            return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, $exception->getMessage()));
        } catch (UniqueConstraintViolationException) {
            return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'This sequence scope is already reserved.'));
        }
    }
}
