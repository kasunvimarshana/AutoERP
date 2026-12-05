<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Repositories;

use Modules\Core\Contracts\RepositoryPortInterface;
use Modules\Core\DTOs\DataRecord;
use Modules\Core\DTOs\PagedResult;

interface SequenceRepositoryInterface extends RepositoryPortInterface
{
    public function findByIdInScope(int|string $id, int $tenantId, ?int $organizationUnitId, bool $lock = false): ?DataRecord;

    public function findByScope(int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): ?DataRecord;

    public function findByScopeForUpdate(int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): ?DataRecord;

    /** @param array<string, mixed> $attributes */
    public function insertIfMissing(array $attributes): bool;

    public function organizationUnitHighWaterMark(int $tenantId, string $documentType, ?string $periodValue): int;

    public function pageByFilters(
        int $tenantId,
        ?int $organizationUnitId,
        ?string $documentType,
        ?string $periodType,
        ?string $periodValue,
        int $perPage,
        int $page,
    ): PagedResult;

    public function updateNextNumberWithVersion(int|string $id, int $expectedRowVersion, int $nextNumber): ?DataRecord;
}
