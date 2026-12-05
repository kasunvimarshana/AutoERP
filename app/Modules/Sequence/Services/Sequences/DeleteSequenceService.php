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

use Modules\Core\Contracts\TransactionManagerInterface;
use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Models\SequenceModel;

final class DeleteSequenceService
{
    public function __construct(
        private readonly TransactionManagerInterface $transactions,
    ) {}

    public function execute(int|string $id, int $tenantId, ?int $organizationUnitId, ?int $expectedVersion): Result
    {
        return $this->transactions->runInTransaction(function () use ($id, $tenantId, $organizationUnitId, $expectedVersion): Result {
            $existing = SequenceModel::query()->forOrganizationScope($tenantId, $organizationUnitId)->lockForUpdate()->find($id);
            if ($existing === null) {
                return Result::failure(new Error(SequenceErrorCode::NOT_FOUND, 'Sequence not found.'));
            }

            if ($expectedVersion === null) {
                return Result::failure(new Error(SequenceErrorCode::INVALID_VALUE, 'Expected version is required.'));
            }

            if ($expectedVersion !== $existing->row_version) {
                return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'Sequence was modified by another transaction. Reload and retry.'));
            }

            if ($existing->next_number !== 1) {
                return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'Sequences that have already generated document numbers cannot be deleted.'));
            }

            // Release the unused scope while retaining any historical soft-deleted rows.
            if (! $existing->forceDelete()) {
                return Result::failure(new Error(SequenceErrorCode::CONFLICT, 'The sequence could not be deleted.'));
            }

            return Result::success();
        }, 3);
    }
}
