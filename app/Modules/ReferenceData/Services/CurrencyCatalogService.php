<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\ReferenceData\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Audit\Contracts\AuditRecorderInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;
use Modules\ReferenceData\Models\CurrencyModel;

final class CurrencyCatalogService extends AbstractCatalogService
{
    public function __construct(
        AuditRecorderInterface $audit,
        private readonly TenantExecutionContextInterface $executionContext,
        private readonly ?CurrencyDirectoryInterface $currencies = null,
    ) {
        parent::__construct($audit);
    }

    public function create(array $data): Model
    {
        $model = parent::create($data);
        $this->currencies?->clearCache();

        return $model;
    }

    public function update(int $id, int $expectedVersion, array $data): Model
    {
        $model = parent::update($id, $expectedVersion, $data);
        $this->currencies?->clearCache();

        return $model;
    }

    public function setActive(int $id, int $expectedVersion, bool $isActive): Model
    {
        $model = parent::setActive($id, $expectedVersion, $isActive);
        $this->currencies?->clearCache();

        return $model;
    }

    protected function modelClass(): string
    {
        return CurrencyModel::class;
    }

    protected function resourceName(): string
    {
        return 'currency';
    }

    protected function normalizeCreate(array $data): array
    {
        $code = strtoupper(trim((string) $data['code']));
        $defaultDecimals = EloquentCurrencyDirectory::ISO_4217_DECIMAL_PLACES[$code] ?? 2;

        return [
            'code' => $code,
            'name' => trim((string) $data['name']),
            'symbol' => $this->nullableString($data['symbol'] ?? null),
            'decimal_places' => isset($data['decimal_places'])
                ? (int) $data['decimal_places']
                : $defaultDecimals,
            'is_active' => (bool) ($data['is_active'] ?? true),
        ];
    }

    protected function normalizeUpdate(array $data): array
    {
        $attributes = [];

        if (array_key_exists('name', $data)) {
            $attributes['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('symbol', $data)) {
            $attributes['symbol'] = $this->nullableString($data['symbol']);
        }
        if (array_key_exists('decimal_places', $data)) {
            $attributes['decimal_places'] = (int) $data['decimal_places'];
        }

        return $attributes;
    }

    protected function assertStatusChangeAllowed(Model $model, bool $isActive): void
    {
        if ($isActive) {
            return;
        }

        $currentTenantId = $this->executionContext->tenantId();

        if ($currentTenantId !== null) {
            $isTenantBaseCurrency = DB::table('tenants')
                ->where('id', $currentTenantId)
                ->where('base_currency_id', $model->getKey())
                ->where('status', '!=', 'archived')
                ->exists();

            if ($isTenantBaseCurrency) {
                throw ValidationException::withMessages([
                    'is_active' => [
                        'This currency is the base currency of an active tenant and cannot be deactivated.',
                    ],
                ]);
            }

            $hasOpenInvoices = DB::table('invoices')
                ->where('tenant_id', $currentTenantId)
                ->where('currency_id', $model->getKey())
                ->where('balance_due', '>', 0)
                ->whereNotIn('status', ['draft', 'reversed', 'cancelled', 'void'])
                ->exists();

            if ($hasOpenInvoices) {
                throw ValidationException::withMessages([
                    'is_active' => [
                        'This currency is used by open unpaid invoices and cannot be deactivated.',
                    ],
                ]);
            }

            $isCustomerDefaultCurrency = DB::table('customers')
                ->where('tenant_id', $currentTenantId)
                ->where('default_currency_id', $model->getKey())
                ->where('status', 'active')
                ->exists();

            if ($isCustomerDefaultCurrency) {
                throw ValidationException::withMessages([
                    'is_active' => [
                        'This currency is assigned as default currency for active customers and cannot be deactivated.',
                    ],
                ]);
            }

            $isSupplierDefaultCurrency = DB::table('suppliers')
                ->where('tenant_id', $currentTenantId)
                ->where('default_currency_id', $model->getKey())
                ->where('status', 'active')
                ->exists();

            if ($isSupplierDefaultCurrency) {
                throw ValidationException::withMessages([
                    'is_active' => [
                        'This currency is assigned as default currency for active suppliers and cannot be deactivated.',
                    ],
                ]);
            }
        } else {
            $this->executionContext->runAsControlPlane(function () use ($model): void {
                $isTenantBaseCurrency = DB::table('tenants')
                    ->where('base_currency_id', $model->getKey())
                    ->where('status', '!=', 'archived')
                    ->exists();

                if ($isTenantBaseCurrency) {
                    throw ValidationException::withMessages([
                        'is_active' => [
                            'This currency is the base currency of an active tenant and cannot be deactivated.',
                        ],
                    ]);
                }

                $hasOpenInvoices = DB::table('invoices')
                    ->where('currency_id', $model->getKey())
                    ->where('balance_due', '>', 0)
                    ->whereNotIn('status', ['draft', 'reversed', 'cancelled', 'void'])
                    ->exists();

                if ($hasOpenInvoices) {
                    throw ValidationException::withMessages([
                        'is_active' => [
                            'This currency is used by open unpaid invoices and cannot be deactivated.',
                        ],
                    ]);
                }

                $isCustomerDefaultCurrency = DB::table('customers')
                    ->where('default_currency_id', $model->getKey())
                    ->where('status', 'active')
                    ->exists();

                if ($isCustomerDefaultCurrency) {
                    throw ValidationException::withMessages([
                        'is_active' => [
                            'This currency is assigned as default currency for active customers and cannot be deactivated.',
                        ],
                    ]);
                }

                $isSupplierDefaultCurrency = DB::table('suppliers')
                    ->where('default_currency_id', $model->getKey())
                    ->where('status', 'active')
                    ->exists();

                if ($isSupplierDefaultCurrency) {
                    throw ValidationException::withMessages([
                        'is_active' => [
                            'This currency is assigned as default currency for active suppliers and cannot be deactivated.',
                        ],
                    ]);
                }
            });
        }
    }

    private function nullableString(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }
}
