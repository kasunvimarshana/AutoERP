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

use InvalidArgumentException;
use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class PreviewSequenceNumberService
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
            $tokens = $this->domain->formattingTokens($payload, $tenantId, $organizationUnitId, $documentType, $periodValue);

            $sequence = $this->sequences->findByScope($tenantId, $organizationUnitId, $documentType, $periodValue);
            if ($sequence !== null && ($sequence->get('deleted_at') !== null || $sequence->require('period_type') !== $periodType)) {
                return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'The sequence scope is unavailable for this period type.'));
            }

            $settings = $this->domain->numberSettings($payload, $sequence?->toArray() ?? []);
            if ($settings['next_number'] === PHP_INT_MAX || $sequence?->get('row_version') === PHP_INT_MAX) {
                return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'The sequence has exhausted its supported number range.'));
            }

            return Result::success([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $organizationUnitId,
                'document_type' => $documentType,
                'period_type' => $periodType,
                'period_value' => $periodValue,
                'next_number' => $settings['next_number'],
                'preview_number' => $this->domain->formatSequenceNumber($settings['prefix'], $settings['suffix'], $settings['padding'], $settings['next_number'], $tokens),
            ]);
        } catch (InvalidArgumentException $exception) {
            return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, $exception->getMessage()));
        }
    }
}
