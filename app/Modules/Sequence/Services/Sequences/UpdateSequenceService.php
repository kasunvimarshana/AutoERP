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
use Modules\Core\Contracts\TransactionManagerInterface;
use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class UpdateSequenceService
{
    public function __construct(
        private readonly SequenceRepositoryInterface $sequences,
        private readonly SequenceDomainServiceInterface $domain,
        private readonly TransactionManagerInterface $transactions,
    ) {}

    public function execute(int|string $id, array $payload, int $tenantId, ?int $organizationUnitId): Result
    {
        try {
            return $this->transactions->runInTransaction(function () use ($id, $payload, $tenantId, $organizationUnitId): Result {
                $existing = $this->sequences->findByIdInScope($id, $tenantId, $organizationUnitId, lock: true);
                if ($existing === null) {
                    return Result::failure(new Error(SequenceErrorCode::NOT_FOUND, 'Sequence not found.'));
                }

                $expectedVersion = $payload['expected_version'] ?? $payload['row_version'] ?? null;
                if ($expectedVersion === null) {
                    return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, 'Expected version is required.'));
                }

                $currentVersion = (int) $existing->require('row_version');
                if ((int) $expectedVersion !== $currentVersion || $currentVersion === PHP_INT_MAX) {
                    return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'Sequence was modified by another transaction or its version is exhausted. Reload and retry.'));
                }

                $nextNumber = $this->domain->normalizeNextNumber($payload['next_number'] ?? $existing->require('next_number'));
                $documentType = $this->domain->normalizeDocumentType($payload['document_type'] ?? $existing->require('document_type'));
                $periodType = $this->domain->normalizePeriodType($payload['period_type'] ?? $existing->require('period_type'));
                $periodValue = $existing->get('period_value');
                if ($periodType !== $existing->require('period_type') || array_key_exists('period_value', $payload)) {
                    $periodValue = $this->domain->resolvePeriodValue(
                        $periodType,
                        array_key_exists('period_value', $payload) ? $payload['period_value'] : $periodValue,
                        null,
                        $tenantId,
                        $organizationUnitId,
                    );
                }

                $scopeChanged = $documentType !== $existing->require('document_type')
                    || $periodValue !== $existing->get('period_value');
                $currentNextNumber = (int) $existing->require('next_number');

                if ($nextNumber < $currentNextNumber || ($scopeChanged && $currentNextNumber > 1)) {
                    return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'An advanced sequence cannot be rewound or moved to another numbering scope.'));
                }

                $attributes = [
                    'document_type' => $documentType,
                    'period_type' => $periodType,
                    'period_value' => $periodValue,
                    'scope_key' => $scopeChanged ? $this->domain->scopeKey($organizationUnitId, $periodValue) : $existing->require('scope_key'),
                    'next_number' => $nextNumber,
                    'row_version' => $currentVersion + 1,
                ];
                foreach (['prefix', 'suffix'] as $field) {
                    if (array_key_exists($field, $payload)) {
                        $attributes[$field] = $this->domain->normalizeOptionalText($payload[$field]) ?? '';
                    }
                }
                if (isset($payload['padding'])) {
                    $attributes['padding'] = $this->domain->normalizePadding($payload['padding']);
                }
                if (array_key_exists('metadata', $payload)) {
                    $attributes['metadata'] = $payload['metadata'] ?? [];
                }

                return Result::success($this->sequences->update($id, $attributes));
            }, 3);
        } catch (InvalidArgumentException $exception) {
            return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, $exception->getMessage()));
        } catch (UniqueConstraintViolationException) {
            return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'This sequence scope is already reserved.'));
        }
    }
}
