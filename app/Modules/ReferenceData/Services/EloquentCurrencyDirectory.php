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

use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;
use Modules\ReferenceData\Models\CurrencyModel;

final class EloquentCurrencyDirectory implements CurrencyDirectoryInterface
{
    /**
     * Canonical ISO 4217 standard minor units for fallback resolution.
     *
     * @var array<string, int>
     */
    public const ISO_4217_DECIMAL_PLACES = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0,
        'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0, 'RWF' => 0,
        'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3,
        'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /** @var array<int, array{id:int,code:string,name:string,symbol:?string,decimal_places:int,is_active:bool}> */
    private array $cacheById = [];

    /** @var array<string, array{id:int,code:string,name:string,symbol:?string,decimal_places:int,is_active:bool}> */
    private array $cacheByCode = [];

    public function __construct(private readonly CurrencyModel $currencies) {}

    public function find(?int $currencyId, bool $lockForUpdate = false): ?array
    {
        if ($currencyId === null || $currencyId < 1) {
            return null;
        }

        if (! $lockForUpdate && isset($this->cacheById[$currencyId])) {
            return $this->cacheById[$currencyId];
        }

        $query = $this->currencies->newQuery()
            ->select(['id', 'code', 'name', 'symbol', 'decimal_places', 'is_active'])
            ->whereKey($currencyId);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $currency = $query->first();
        if (! $currency instanceof CurrencyModel) {
            return null;
        }

        $record = [
            'id' => (int) $currency->getKey(),
            'code' => (string) $currency->getAttribute('code'),
            'name' => (string) $currency->getAttribute('name'),
            'symbol' => $currency->getAttribute('symbol') === null ? null : (string) $currency->getAttribute('symbol'),
            'decimal_places' => (int) ($currency->getAttribute('decimal_places') ?? 2),
            'is_active' => (bool) $currency->getAttribute('is_active'),
        ];

        if (! $lockForUpdate) {
            $this->cacheById[$currencyId] = $record;
            $this->cacheByCode[strtoupper($record['code'])] = $record;
        }

        return $record;
    }

    public function findByCode(?string $code, bool $lockForUpdate = false): ?array
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '') {
            return null;
        }

        if (! $lockForUpdate && isset($this->cacheByCode[$code])) {
            return $this->cacheByCode[$code];
        }

        $query = $this->currencies->newQuery()
            ->select(['id', 'code', 'name', 'symbol', 'decimal_places', 'is_active'])
            ->where('code', $code);
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $currency = $query->first();
        if (! $currency instanceof CurrencyModel) {
            return null;
        }

        $record = [
            'id' => (int) $currency->getKey(),
            'code' => (string) $currency->getAttribute('code'),
            'name' => (string) $currency->getAttribute('name'),
            'symbol' => $currency->getAttribute('symbol') === null ? null : (string) $currency->getAttribute('symbol'),
            'decimal_places' => (int) ($currency->getAttribute('decimal_places') ?? 2),
            'is_active' => (bool) $currency->getAttribute('is_active'),
        ];

        if (! $lockForUpdate) {
            $this->cacheById[$record['id']] = $record;
            $this->cacheByCode[$code] = $record;
        }

        return $record;
    }

    public function getDecimalPlaces(?int $currencyId = null, ?string $code = null): int
    {
        if ($currencyId !== null && $currencyId > 0) {
            $currency = $this->find($currencyId);
            if ($currency !== null) {
                return $currency['decimal_places'];
            }
        }

        if ($code !== null && trim($code) !== '') {
            $currency = $this->findByCode($code);
            if ($currency !== null) {
                return $currency['decimal_places'];
            }

            $upper = strtoupper(trim($code));
            if (isset(self::ISO_4217_DECIMAL_PLACES[$upper])) {
                return self::ISO_4217_DECIMAL_PLACES[$upper];
            }
        }

        return (int) (
            config('configuration.definitions.localization.currency_decimal_places.default')
            ?? config('configuration.default_currency_decimal_places')
            ?? 2
        );
    }

    public function clearCache(): void
    {
        $this->cacheById = [];
        $this->cacheByCode = [];
    }

    public function isActive(?int $currencyId, bool $lockForUpdate = false): bool
    {
        return (bool) ($this->find($currencyId, $lockForUpdate)['is_active'] ?? false);
    }

    public function allActive(): array
    {
        return $this->currencies->newQuery()
            ->select(['id', 'code', 'name', 'symbol', 'decimal_places', 'is_active'])
            ->where('is_active', true)
            ->orderBy('code')
            ->get()
            ->map(static fn (CurrencyModel $c): array => [
                'id' => (int) $c->getKey(),
                'code' => (string) $c->getAttribute('code'),
                'name' => (string) $c->getAttribute('name'),
                'symbol' => $c->getAttribute('symbol') === null ? null : (string) $c->getAttribute('symbol'),
                'decimal_places' => (int) ($c->getAttribute('decimal_places') ?? 2),
                'is_active' => true,
            ])
            ->all();
    }
}
