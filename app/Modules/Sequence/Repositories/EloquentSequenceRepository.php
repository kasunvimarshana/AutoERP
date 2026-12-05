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

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Modules\Core\DTOs\DataRecord;
use Modules\Core\DTOs\PagedResult;
use Modules\Core\Repositories\EloquentRepository;
use Modules\Sequence\Models\SequenceModel;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class EloquentSequenceRepository extends EloquentRepository implements SequenceRepositoryInterface
{
    public function __construct(SequenceModel $model, private readonly SequenceDomainServiceInterface $domain)
    {
        parent::__construct($model);
    }

    public function findByIdInScope(int|string $id, int $tenantId, ?int $organizationUnitId, bool $lock = false): ?DataRecord
    {
        $model = $this->query()
            ->forTenant($tenantId)
            ->where('organization_unit_id', $organizationUnitId)
            ->whereKey($id)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->first();

        return $model === null ? null : $this->toRecord($model);
    }

    public function findByScope(int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): ?DataRecord
    {
        $model = $this->scopeQuery($tenantId, $organizationUnitId, $documentType, $periodValue)->withTrashed()->first();

        return $model === null ? null : $this->toRecord($model);
    }

    public function findByScopeForUpdate(int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): ?DataRecord
    {
        $model = $this->scopeQuery($tenantId, $organizationUnitId, $documentType, $periodValue)->lockForUpdate()->first();

        return $model === null ? null : $this->toRecord($model);
    }

    public function insertIfMissing(array $attributes): bool
    {
        $query = $this->query();
        try {
            $query->withSavepointIfNeeded(fn () => $query->create($attributes));

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    public function organizationUnitHighWaterMark(int $tenantId, string $documentType, ?string $periodValue): int
    {
        // Include retained counters from every unit when adopting a tenant-wide series.
        return (int) $this->query()->withTrashed()
            ->forTenant($tenantId)
            ->where('document_type', $documentType)
            ->where('period_value', $periodValue)
            ->whereNotNull('organization_unit_id')
            ->max('next_number');
    }

    public function pageByFilters(
        int $tenantId,
        ?int $organizationUnitId,
        ?string $documentType,
        ?string $periodType,
        ?string $periodValue,
        int $perPage,
        int $page,
    ): PagedResult {
        $paginator = $this->query()
            ->forTenant($tenantId)
            ->where('organization_unit_id', $organizationUnitId)
            ->when($documentType !== null, fn (Builder $query) => $query->where('document_type', $documentType))
            ->when($periodType !== null, fn (Builder $query) => $query->where('period_type', $periodType))
            ->when($periodValue !== null, fn (Builder $query) => $query->where('period_value', $periodValue))
            ->orderBy('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return new PagedResult(
            $paginator->getCollection()->map(fn (SequenceModel $sequence) => $this->toRecord($sequence))->all(),
            $paginator->total(),
            $paginator->currentPage(),
            $paginator->perPage(),
        );
    }

    public function updateNextNumberWithVersion(int|string $id, int $expectedRowVersion, int $nextNumber): ?DataRecord
    {
        if ($expectedRowVersion === PHP_INT_MAX) {
            return null;
        }

        $updatedRows = $this->query()
            ->whereKey($id)
            ->where('row_version', $expectedRowVersion)
            ->where('next_number', '<', $nextNumber)
            ->update([
                'next_number' => $nextNumber,
                'row_version' => $expectedRowVersion + 1,
            ]);

        return $updatedRows === 1 ? $this->findById($id) : null;
    }

    public function delete(int|string $id): bool
    {
        // A draft may be removed permanently so its unique scope can be configured again.
        $draft = $this->query()->whereKey($id)->where('next_number', 1)->first();

        return $draft !== null && (bool) $draft->forceDelete();
    }

    private function scopeQuery(int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): Builder
    {
        return $this->query()
            ->forTenant($tenantId)
            ->where('document_type', $documentType)
            ->where('scope_key', $this->domain->scopeKey($organizationUnitId, $periodValue))
            ->where('organization_unit_id', $organizationUnitId)
            ->where('period_value', $periodValue);
    }
}
