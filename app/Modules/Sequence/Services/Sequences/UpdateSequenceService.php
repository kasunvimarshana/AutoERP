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
use Modules\Core\DTOs\DataRecord;
use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Models\SequenceModel;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class UpdateSequenceService
{
    public function __construct(
        private readonly SequenceDomainServiceInterface $domain,
        private readonly TransactionManagerInterface $transactions,
    ) {}

    public function execute(int|string $id, array $payload, int $tenantId, ?int $organizationUnitId): Result
    {
        try {
            return $this->transactions->runInTransaction(function () use ($id, $payload, $tenantId, $organizationUnitId): Result {
                $existing = SequenceModel::query()->forOrganizationScope($tenantId, $organizationUnitId)->lockForUpdate()->find($id);
                if ($existing === null) {
                    return Result::failure(new Error(SequenceErrorCode::NOT_FOUND, 'Sequence not found.'));
                }

                $expectedVersion = $payload['expected_version'] ?? $payload['row_version'] ?? null;
                if ($expectedVersion === null) {
                    return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, 'Expected version is required.'));
                }

                $currentVersion = $existing->row_version;
                if ($this->domain->normalizeNextNumber($expectedVersion) !== $currentVersion || $currentVersion === PHP_INT_MAX) {
                    return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'Sequence was modified by another transaction or its version is exhausted. Reload and retry.'));
                }

                $currentNextNumber = $existing->next_number;
                $nextNumber = isset($payload['next_number']) ? $this->domain->normalizeNextNumber($payload['next_number']) : $currentNextNumber;
                $documentType = isset($payload['document_type']) ? $this->domain->normalizeDocumentType($payload['document_type']) : $existing->document_type;
                $periodType = isset($payload['period_type']) ? $this->domain->normalizePeriodType($payload['period_type']) : $existing->period_type;
                $periodValue = $existing->period_value;
                if (array_key_exists('period_value', $payload) || isset($payload['at_date'])) {
                    $periodValue = $this->domain->resolvePeriodValue(
                        $periodType,
                        $payload['period_value'] ?? null,
                        $payload['at_date'] ?? null,
                        $tenantId,
                        $organizationUnitId,
                    );
                } elseif ($periodType !== $existing->period_type && ! $this->domain->periodValueMatchesType($periodValue, $periodType)) {
                    $periodValue = $this->domain->resolvePeriodValue($periodType, null, null, $tenantId, $organizationUnitId);
                }

                $scopeChanged = $documentType !== $existing->document_type || $periodValue !== $existing->period_value;

                if ($nextNumber < $currentNextNumber || ($scopeChanged && $currentNextNumber > 1)) {
                    return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'An advanced sequence cannot be rewound or moved to another numbering scope.'));
                }

                $attributes = [
                    'document_type' => $documentType,
                    'period_type' => $periodType,
                    'period_value' => $periodValue,
                    'scope_key' => $scopeChanged ? $this->domain->scopeKey($organizationUnitId, $periodValue) : $existing->scope_key,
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

                if (! $existing->fill($attributes)->save()) {
                    return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'The sequence could not be updated.'));
                }

                return Result::success(new DataRecord($existing->attributesToArray()));
            }, 3);
        } catch (InvalidArgumentException $exception) {
            return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, $exception->getMessage()));
        } catch (UniqueConstraintViolationException) {
            return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'This sequence scope is already reserved.'));
        }
    }
}
