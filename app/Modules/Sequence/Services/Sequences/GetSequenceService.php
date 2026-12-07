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

use Modules\Core\Results\Error;
use Modules\Core\Results\Result;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;

final class GetSequenceService
{
    public function __construct(private readonly SequenceRepositoryInterface $sequences) {}

    public function execute(int|string $id, int $tenantId, ?int $organizationUnitId): Result
    {
        $record = $this->sequences->findByIdInScope($id, $tenantId, $organizationUnitId);

        return $record === null
            ? Result::failure(new Error(SequenceErrorCode::NOT_FOUND, 'Sequence not found.'))
            : Result::success($record);
    }
}
