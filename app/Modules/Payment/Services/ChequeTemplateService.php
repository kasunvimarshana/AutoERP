<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Payment\Models\ChequeTemplate;
use Modules\Tenant\Models\TenantModel;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class ChequeTemplateService
{
    public function __construct(private readonly ChequeLayout $layout) {}

    public function sample(array $payload): array
    {
        $template = new ChequeTemplate($this->attributes($payload));
        $this->layout->validateTemplate($template);

        return $this->layout->calibrationSample($template);
    }

    /**
     * @return LengthAwarePaginator<ChequeTemplate>
     */
    public function paginate(
        int $tenantId,
        ?int $organizationUnitId,
        ?bool $isActive = null,
        ?string $search = null,
        int $perPage = 20,
    ): LengthAwarePaginator {
        return $this->listing($tenantId, $organizationUnitId, $isActive, $search)
            ->paginate(max(1, min(100, $perPage)));
    }

    private function listing(int $tenantId, ?int $organizationUnitId, ?bool $isActive, ?string $search): Builder
    {
        $query = $this->scope(ChequeTemplate::query(), $tenantId, $organizationUnitId)->withExists('printLogs');
        if ($isActive !== null) {
            $query->where('is_active', $isActive);
        }
        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $query->where(function (Builder $builder) use ($term): void {
                $builder->where('template_name', 'like', $term)
                    ->orWhere('bank_name', 'like', $term);
            });
        }

        return $query->orderByDesc('organization_unit_id')->orderByDesc('is_default')
            ->orderBy('bank_name')
            ->orderBy('template_name')
            ->orderBy('id');
    }

    /** @return Collection<int, ChequeTemplate> */
    public function list(int $tenantId, ?int $organizationUnitId, ?bool $isActive = null, ?string $search = null): Collection
    {
        return $this->listing($tenantId, $organizationUnitId, $isActive, $search)->get();
    }

    public function find(int $id, int $tenantId, ?int $organizationUnitId): ChequeTemplate
    {
        return $this->scope(ChequeTemplate::query(), $tenantId, $organizationUnitId)->findOrFail($id);
    }

    public function findForWrite(int $id, int $tenantId, ?int $organizationUnitId): ChequeTemplate
    {
        $template = $this->find($id, $tenantId, $organizationUnitId);
        if ($template->organization_unit_id !== $organizationUnitId) {
            throw new ConflictHttpException('Shared cheque templates are read-only. Copy the layout into this organization unit.');
        }

        return $template;
    }

    public function create(array $payload, int $tenantId, ?int $organizationUnitId): ChequeTemplate
    {
        if ($payload['confirm_calibration'] ?? false) {
            throw ValidationException::withMessages(['confirm_calibration' => 'Save and test the template before confirming calibration.']);
        }

        return (new ChequeTemplate)->getConnection()->transaction(function () use ($payload, $tenantId, $organizationUnitId): ChequeTemplate {
            TenantModel::query()->lockForUpdate()->findOrFail($tenantId);
            $attributes = $this->attributes($payload);
            $attributes['tenant_id'] = $tenantId;
            $attributes['organization_unit_id'] = $organizationUnitId;
            $attributes['row_version'] = 1;
            $attributes['is_default'] = (bool) ($attributes['is_default'] ?? false);
            $attributes['is_active'] = (bool) ($attributes['is_active'] ?? true);
            if ($attributes['is_default'] && ! $attributes['is_active']) {
                throw new InvalidArgumentException('Inactive cheque templates cannot be default templates.');
            }
            $attributes['default_scope_key'] = $attributes['is_default'] ? $this->scopeKey($tenantId, $organizationUnitId) : null;
            if ($attributes['is_default']) {
                $this->clearDefault($tenantId, $organizationUnitId);
            }

            $template = new ChequeTemplate($attributes);
            $this->layout->validateTemplate($template);
            $template->save();

            return $template->refresh();
        }, 3);
    }

    public function update(ChequeTemplate $template, array $payload, int $expectedVersion): ChequeTemplate
    {
        return $template->getConnection()->transaction(function () use ($template, $payload, $expectedVersion): ChequeTemplate {
            TenantModel::query()->lockForUpdate()->findOrFail($template->tenant_id);
            $template = ChequeTemplate::query()->lockForUpdate()->findOrFail($template->getKey());

            if ($template->row_version !== $expectedVersion) {
                throw new ConflictHttpException('Cheque template was changed by someone else. Reload before saving.');
            }

            $attributes = $this->attributes($payload);
            if (isset($attributes['metadata'])) {
                $attributes['metadata'] = array_replace($template->metadata ?? [], $attributes['metadata']);
            }
            if (array_key_exists('is_default', $attributes)) {
                $attributes['is_default'] = (bool) $attributes['is_default'];
            }
            if (array_key_exists('is_active', $attributes)) {
                $attributes['is_active'] = (bool) $attributes['is_active'];
            }

            $willBeDefault = array_key_exists('is_default', $attributes) ? (bool) $attributes['is_default'] : (bool) $template->is_default;
            $willBeActive = array_key_exists('is_active', $attributes) ? (bool) $attributes['is_active'] : (bool) $template->is_active;
            if ($willBeDefault && ! $willBeActive) {
                throw new InvalidArgumentException('Inactive cheque templates cannot be default templates.');
            }
            $attributes['default_scope_key'] = $willBeDefault ? $this->scopeKey((int) $template->tenant_id, $template->organization_unit_id) : null;
            if ($willBeDefault) {
                $this->clearDefault((int) $template->tenant_id, $template->organization_unit_id, (int) $template->getKey());
            }

            $attributes['row_version'] = ((int) $template->row_version) + 1;
            $previousLayout = ChequeLayout::fingerprint($template);
            $template->fill($attributes);
            $this->layout->validateTemplate($template, validateLegacyLeafNumber: array_key_exists('cheque_number_x_mm', $attributes)
                || array_key_exists('cheque_number_y_mm', $attributes));
            if ($payload['confirm_calibration'] ?? false) {
                $this->calibrate($template, $previousLayout);
            }
            $template->save();

            return $template->refresh();
        }, 3);
    }

    public function delete(ChequeTemplate $template, int $expectedVersion): void
    {
        $template->getConnection()->transaction(function () use ($template, $expectedVersion): void {
            $locked = ChequeTemplate::query()->lockForUpdate()->findOrFail($template->getKey());
            if ($locked->row_version !== $expectedVersion) {
                throw new ConflictHttpException('Cheque template changed. Reload before deleting.');
            }
            if ($locked->is_default) {
                throw new ConflictHttpException('Clear the default setting before deleting this template.');
            }
            if ($locked->printLogs()->exists()) {
                throw new ConflictHttpException('Cheque templates with print history must be deactivated.');
            }

            $locked->delete();
        }, 3);
    }

    public function resolveActive(int $tenantId, ?int $organizationUnitId, ?int $templateId = null): ChequeTemplate
    {
        $query = $this->scope(ChequeTemplate::query(), $tenantId, $organizationUnitId)->where('is_active', true);
        if ($templateId !== null) {
            return $query->findOrFail($templateId);
        }

        $template = $query->orderByDesc('organization_unit_id')->orderByDesc('is_default')->orderBy('id')->first();
        if (! $template instanceof ChequeTemplate) {
            throw new InvalidArgumentException('An active cheque template is required.');
        }

        return $template;
    }

    private function scope(Builder $query, int $tenantId, ?int $organizationUnitId): Builder
    {
        $query->where('tenant_id', $tenantId);
        if ($organizationUnitId === null) {
            return $query->whereNull('organization_unit_id');
        }

        return $query->where(function (Builder $scope) use ($organizationUnitId): void {
            $scope->whereNull('organization_unit_id')->orWhere('organization_unit_id', $organizationUnitId);
        });
    }

    private function clearDefault(int $tenantId, ?int $organizationUnitId, ?int $exceptId = null): void
    {
        $query = ChequeTemplate::query()->where('tenant_id', $tenantId)->where('is_default', true);
        $organizationUnitId === null ? $query->whereNull('organization_unit_id') : $query->where('organization_unit_id', $organizationUnitId);
        if ($exceptId !== null) {
            $query->whereKeyNot($exceptId);
        }
        $query->increment('row_version', 1, ['is_default' => false, 'default_scope_key' => null]);
    }

    private function scopeKey(int $tenantId, ?int $organizationUnitId): string
    {
        return $organizationUnitId === null ? 'tenant:'.$tenantId : 'org:'.$tenantId.':'.$organizationUnitId;
    }

    private function attributes(array $payload): array
    {
        unset($payload['id'], $payload['tenant_id'], $payload['organization_unit_id'], $payload['expected_version'],
            $payload['confirm_calibration'], $payload['default_scope_key'], $payload['row_version'],
            $payload['metadata'][ChequeLayout::CALIBRATION_KEY]);

        foreach (['amount_prefix', 'amount_suffix'] as $key) {
            if (isset($payload['metadata']) && array_key_exists($key, $payload['metadata'])) {
                $payload['metadata'][$key] ??= '';
            }
        }

        return $payload;
    }

    private function calibrate(ChequeTemplate $template, string $previousLayout): void
    {
        if (! filled($template->bank_name) || ! filled($template->metadata['currency_code'] ?? null)) {
            throw ValidationException::withMessages(['confirm_calibration' => 'Record the issuing bank and stock currency before confirming calibration.']);
        }
        if ($previousLayout !== ChequeLayout::fingerprint($template)) {
            throw ValidationException::withMessages(['confirm_calibration' => 'Save the changes and test the new layout before confirming calibration.']);
        }
        $errors = $this->layout->calibrationSample($template)['errors'];
        if ($errors !== []) {
            throw ValidationException::withMessages(['confirm_calibration' => $errors]);
        }
        $template->metadata = array_replace($template->metadata ?? [], [ChequeLayout::CALIBRATION_KEY => $previousLayout]);
    }
}
