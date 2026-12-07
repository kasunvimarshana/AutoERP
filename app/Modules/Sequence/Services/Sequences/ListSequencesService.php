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

use Modules\Core\DTOs\PagedResult;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;

final class ListSequencesService
{
    public function __construct(private readonly SequenceRepositoryInterface $sequences) {}

    public function execute(array $filters): PagedResult
    {
        return $this->sequences->pageByFilters(
            (int) $filters['tenant_id'],
            isset($filters['organization_unit_id']) ? (int) $filters['organization_unit_id'] : null,
            $filters['document_type'] ?? null,
            $filters['period_type'] ?? null,
            $filters['period_value'] ?? null,
            (int) ($filters['per_page'] ?? config('sequence.pagination.default_per_page', 20)),
            (int) ($filters['page'] ?? 1),
        );
    }
}
