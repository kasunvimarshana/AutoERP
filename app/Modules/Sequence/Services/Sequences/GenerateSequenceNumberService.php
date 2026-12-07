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

use Illuminate\Database\DeadlockException;
use InvalidArgumentException;
use Modules\Core\Contracts\TransactionManagerInterface;
use Modules\Core\DTOs\DataRecord;
use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Idempotency\Enums\IdempotencyStatus;
use Modules\Idempotency\Services\IdempotencyService;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;
use Throwable;

final class GenerateSequenceNumberService
{
    public function __construct(
        private readonly SequenceRepositoryInterface $sequences,
        private readonly SequenceDomainServiceInterface $domain,
        private readonly TransactionManagerInterface $transactions,
        private readonly IdempotencyService $idempotency,
    ) {}

    /**
     * A document owner can supply an availability check for legacy/manual references.
     *
     * @param  (callable(string): bool)|null  $numberExists
     */
    public function execute(
        array $payload,
        ?callable $numberExists = null,
        bool $continueFromOrganizationUnits = false,
        ?int $maxLength = null,
        ?string $idempotencyKey = null,
        ?int $actorId = null,
    ): Result {
        try {
            $tenantId = $this->domain->normalizeNextNumber($payload['tenant_id'] ?? null);
            $sourceOrganizationUnitId = isset($payload['organization_unit_id'])
                ? $this->domain->normalizeNextNumber($payload['organization_unit_id'])
                : null;
            $organizationUnitId = $continueFromOrganizationUnits ? null : $sourceOrganizationUnitId;
            $documentType = $this->domain->normalizeDocumentType($payload['document_type'] ?? '');
            $periodType = $this->domain->normalizePeriodType($payload['period_type'] ?? null);
            $periodValue = $this->domain->resolvePeriodValue($periodType, $payload['period_value'] ?? null, $payload['at_date'] ?? null, $tenantId, $sourceOrganizationUnitId);
            $tokens = $this->domain->formattingTokens($payload, $tenantId, $sourceOrganizationUnitId, $documentType, $periodValue);

            return $this->transactions->runInTransaction(function () use (
                $tenantId, $organizationUnitId, $documentType, $periodType, $periodValue,
                $payload, $tokens, $numberExists, $continueFromOrganizationUnits, $sourceOrganizationUnitId, $maxLength, $idempotencyKey, $actorId,
            ): Result {
                $reservation = null;
                if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
                    try {
                        $reservation = $this->idempotency->acquire(
                            $tenantId,
                            $organizationUnitId,
                            'sequence.generate',
                            hash('sha256', trim($idempotencyKey)),
                            hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)),
                            createdBy: $actorId,
                        );
                    } catch (InvalidArgumentException $exception) {
                        throw new SequenceAllocationConflict($exception->getMessage(), previous: $exception);
                    }

                    if ($reservation->status === IdempotencyStatus::Completed) {
                        return Result::success($reservation->result);
                    }
                }

                $legacyFloor = $continueFromOrganizationUnits
                    ? $this->sequences->organizationUnitHighWaterMark($tenantId, $documentType, $periodValue)
                    : 1;
                $existing = $this->sequences->findByScope($tenantId, $organizationUnitId, $documentType, $periodValue);
                if ($existing === null) {
                    $settings = $this->domain->numberSettings($payload);
                    $settings['next_number'] = max($settings['next_number'], $legacyFloor);

                    // Avoid locking an absent row before inserting it on InnoDB.
                    $this->sequences->insertIfMissing($settings + [
                        'tenant_id' => $tenantId,
                        'organization_unit_id' => $organizationUnitId,
                        'document_type' => $documentType,
                        'period_type' => $periodType,
                        'period_value' => $periodValue,
                        'scope_key' => $this->domain->scopeKey($organizationUnitId, $periodValue),
                        'metadata' => $payload['metadata'] ?? [],
                        'row_version' => 1,
                    ]);
                }

                $sequence = $this->sequences->findByScopeForUpdate($tenantId, $organizationUnitId, $documentType, $periodValue);
                if ($sequence === null || $sequence->get('deleted_at') !== null || $sequence->require('period_type') !== $periodType) {
                    throw new SequenceAllocationConflict('The sequence scope is unavailable for this period type.');
                }

                $settings = $this->domain->numberSettings([], $sequence->toArray());
                if ($continueFromOrganizationUnits && $sourceOrganizationUnitId !== null) {
                    $branch = $this->sequences->findByScope($tenantId, $sourceOrganizationUnitId, $documentType, $periodValue);
                    if ($branch !== null && $branch->get('deleted_at') === null && $branch->get('period_type') === $periodType) {
                        $settings = $this->domain->numberSettings([], [
                            'prefix' => $branch->require('prefix'),
                            'suffix' => $branch->require('suffix'),
                            'padding' => $branch->require('padding'),
                            'next_number' => $settings['next_number'],
                        ]);
                    }
                }

                $rowVersion = (int) $sequence->require('row_version');
                if ($rowVersion === PHP_INT_MAX) {
                    throw new SequenceAllocationConflict('The sequence has exhausted its supported version range.');
                }

                $number = max($settings['next_number'], $legacyFloor);
                do {
                    if ($number === PHP_INT_MAX) {
                        throw new SequenceAllocationConflict('The sequence has exhausted its supported number range.');
                    }
                    $generated = $this->domain->formatSequenceNumber($settings['prefix'], $settings['suffix'], $settings['padding'], $number, $tokens);
                    if ($maxLength !== null && mb_strlen($generated) > $maxLength) {
                        throw new InvalidArgumentException('The generated number exceeds the document number length limit.');
                    }
                    $nextNumber = $number + 1;
                    if ($numberExists === null || ! $numberExists($generated)) {
                        break;
                    }
                    $number = $nextNumber;
                } while (true);

                $updated = $this->sequences->updateNextNumberWithVersion($sequence->id(), $rowVersion, $nextNumber);
                if (! $updated instanceof DataRecord) {
                    throw new SequenceAllocationConflict('Sequence number generation conflicted with another request.');
                }

                $result = [
                    'sequence_id' => (int) $updated->id(),
                    'tenant_id' => $tenantId,
                    'organization_unit_id' => $organizationUnitId,
                    'document_type' => $documentType,
                    'period_type' => $periodType,
                    'period_value' => $periodValue,
                    'generated_number' => $generated,
                    'consumed_number' => $number,
                    'next_number' => $nextNumber,
                    'row_version' => (int) $updated->require('row_version'),
                ];
                if ($reservation !== null) {
                    $this->idempotency->complete($reservation, $result, ['sequence_id' => $result['sequence_id']]);
                }

                return Result::success($result);
            }, 3);
        } catch (InvalidArgumentException $exception) {
            return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, $exception->getMessage()));
        } catch (SequenceAllocationConflict $exception) {
            return Result::failure(new Error(SequenceErrorCode::CONCURRENCY_CONFLICT, $exception->getMessage()));
        } catch (DeadlockException $exception) {
            // A deadlock aborts the surrounding database transaction and belongs to its retry handler.
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return Result::failure(new Error(SequenceErrorCode::INTERNAL_ERROR, 'Unable to generate sequence number.'));
        }
    }
}
