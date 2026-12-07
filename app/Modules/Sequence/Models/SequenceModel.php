<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;
use Modules\Core\Models\TenantOwnedModel;
use Modules\OrganizationUnit\Models\OrganizationUnitModel;
use Modules\Tenant\Models\TenantModel;

final class SequenceModel extends TenantOwnedModel
{
    use SoftDeletes;

    protected $table = 'sequences';

    protected $fillable = [
        'tenant_id',
        'organization_unit_id',
        'document_type',
        'prefix',
        'suffix',
        'padding',
        'next_number',
        'period_type',
        'period_value',
        'scope_key',
        'metadata',
        'row_version',
    ];

    protected static function booted(): void
    {
        static::updating(static function (self $sequence): void {
            $previous = (int) $sequence->getOriginal('next_number');
            if ($sequence->next_number < $previous
                || ($previous > 1 && $sequence->isDirty(['organization_unit_id', 'document_type', 'period_value', 'scope_key']))) {
                throw new LogicException('An advanced sequence cannot be rewound or moved.');
            }
        });

        static::deleting(static function (self $sequence): void {
            if ($sequence->next_number !== 1) {
                throw new LogicException('An advanced sequence cannot be removed.');
            }
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tenant_id' => 'integer',
            'organization_unit_id' => 'integer',
            'metadata' => 'array',
            'padding' => 'integer',
            'next_number' => 'integer',
            'row_version' => 'integer',
        ]);
    }

    public function scopeForOrganizationScope(Builder $query, int $tenantId, ?int $organizationUnitId): Builder
    {
        return $query->forTenant($tenantId)->where('organization_unit_id', $organizationUnitId);
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(TenantModel::class, 'tenant_id');
    }

    public function organizationUnit(): BelongsTo
    {
        return $this->belongsTo(OrganizationUnitModel::class, 'organization_unit_id');
    }
}
