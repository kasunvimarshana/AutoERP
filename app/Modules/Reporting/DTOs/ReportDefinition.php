<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Reporting\DTOs;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final readonly class ReportDefinition
{
    /**
     * @param  class-string<Model>  $model
     * @param  array<int, ReportColumn>  $columns
     * @param  array<int, string>  $search
     * @param  array<int, string>  $relations
     * @param  array<int, ReportFilter>  $filters
     * @param  array<string, mixed>  $constraints
     * @param  array<int, string>  $excludedFilterKeys
     * @param  Closure(Builder): Builder|null  $scope
     * @param  Closure(array<int, Model>): void|null  $prepareRows
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $group,
        public string $model,
        public array $columns,
        public array $search = [],
        public array $relations = [],
        public array $filters = [],
        public ?string $dateColumn = null,
        public string $defaultSort = 'id',
        public string $defaultDirection = 'desc',
        public bool $includeGlobalOrganization = false,
        public array $constraints = [],
        public ?Closure $scope = null,
        public string $description = '',
        public ?string $orientation = null,
        public string $searchLabel = 'Search',
        public ?string $dateFilterHint = null,
        public ?Closure $prepareRows = null,
        public array $excludedFilterKeys = [],
        public bool $workspaceTimestamps = false,
    ) {}

    public function column(string $key): ?ReportColumn
    {
        foreach ($this->columns as $column) {
            if ($column->key === $key) {
                return $column;
            }
        }

        return null;
    }

    public function filter(string $key): ?ReportFilter
    {
        foreach ($this->filters as $filter) {
            if ($filter->key === $key) {
                return $filter;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'title' => $this->title,
            'group' => $this->group,
            'description' => $this->description,
            'search_label' => $this->searchLabel,
            'date_filter_hint' => $this->dateFilterHint,
            'columns' => array_map(fn (ReportColumn $column): array => $column->toArray(), $this->columns),
            'filters' => array_map(fn (ReportFilter $filter): array => $filter->toArray(), $this->filters),
            'supports_date_range' => $this->dateColumn !== null,
            'default_sort' => $this->defaultSort,
            'default_direction' => $this->defaultDirection,
            'orientation' => $this->orientation ?? (count($this->columns) > 7 ? 'landscape' : 'portrait'),
            'formats' => ['html', 'print', 'pdf', 'xlsx', 'csv'],
        ];
    }
}
