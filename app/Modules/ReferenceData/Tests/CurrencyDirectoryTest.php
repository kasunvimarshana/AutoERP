<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\ReferenceData\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;
use Modules\ReferenceData\Models\CurrencyModel;
use Modules\ReferenceData\Services\CurrencyCatalogService;
use Tests\Support\CurrencyFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class CurrencyDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_find_returns_decimal_places_and_metadata(): void
    {
        $currencyId = CurrencyFixture::create([
            'code' => 'KWD',
            'name' => 'Kuwaiti Dinar',
            'symbol' => 'KD',
            'decimal_places' => 3,
            'is_active' => true,
        ]);

        $directory = app(CurrencyDirectoryInterface::class);
        $currency = $directory->find($currencyId);

        self::assertNotNull($currency);
        self::assertSame($currencyId, $currency['id']);
        self::assertSame('KWD', $currency['code']);
        self::assertSame('Kuwaiti Dinar', $currency['name']);
        self::assertSame('KD', $currency['symbol']);
        self::assertSame(3, $currency['decimal_places']);
        self::assertTrue($currency['is_active']);
    }

    public function test_find_by_code_resolves_correctly_and_uses_cache(): void
    {
        $currencyId = CurrencyFixture::create([
            'code' => 'JPY',
            'name' => 'Japanese Yen',
            'symbol' => '¥',
            'decimal_places' => 0,
            'is_active' => true,
        ]);

        $directory = app(CurrencyDirectoryInterface::class);
        $currency = $directory->findByCode('JPY');

        self::assertNotNull($currency);
        self::assertSame($currencyId, $currency['id']);
        self::assertSame(0, $currency['decimal_places']);

        // Case insensitivity
        $lower = $directory->findByCode('jpy');
        self::assertSame($currency, $lower);
    }

    public function test_get_decimal_places_precedence(): void
    {
        $jpyId = CurrencyFixture::create([
            'code' => 'JPY',
            'name' => 'Japanese Yen',
            'decimal_places' => 0,
        ]);
        $kwdId = CurrencyFixture::create([
            'code' => 'KWD',
            'name' => 'Kuwaiti Dinar',
            'decimal_places' => 3,
        ]);

        $directory = app(CurrencyDirectoryInterface::class);

        // 1. By ID
        self::assertSame(0, $directory->getDecimalPlaces(currencyId: $jpyId));
        self::assertSame(3, $directory->getDecimalPlaces(currencyId: $kwdId));

        // 2. By Code from Database
        self::assertSame(0, $directory->getDecimalPlaces(code: 'JPY'));
        self::assertSame(3, $directory->getDecimalPlaces(code: 'KWD'));

        // 3. By Code from ISO 4217 standard table when absent from database
        self::assertSame(3, $directory->getDecimalPlaces(code: 'BHD'));
        self::assertSame(3, $directory->getDecimalPlaces(code: 'OMR'));
        self::assertSame(0, $directory->getDecimalPlaces(code: 'KRW'));
        self::assertSame(0, $directory->getDecimalPlaces(code: 'VND'));

        // 4. Default fallback for unknown currency
        self::assertSame(2, $directory->getDecimalPlaces(code: 'XYZ'));
        self::assertSame(2, $directory->getDecimalPlaces());
    }

    public function test_all_active_returns_all_active_currencies(): void
    {
        CurrencyFixture::create(['code' => 'USD', 'decimal_places' => 2, 'is_active' => true]);
        CurrencyFixture::create(['code' => 'EUR', 'decimal_places' => 2, 'is_active' => true]);
        CurrencyFixture::create(['code' => 'OLD', 'decimal_places' => 2, 'is_active' => false]);

        $directory = app(CurrencyDirectoryInterface::class);
        $active = $directory->allActive();

        $codes = array_column($active, 'code');
        self::assertContains('USD', $codes);
        self::assertContains('EUR', $codes);
        self::assertNotContains('OLD', $codes);
    }

    public function test_updating_currency_decimal_places_via_catalog(): void
    {
        $currencyId = CurrencyFixture::create([
            'code' => 'CUS',
            'name' => 'Custom Currency',
            'decimal_places' => 2,
        ]);

        $suffix = Str::upper(Str::random(5));
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-'.$suffix,
            'name' => 'Tenant '.$suffix,
            'slug' => 'tenant-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $userId = TenantUserFixture::create(['tenant_id' => $tenantId, 'email' => 'curr-test@example.com']);

        $currency = CurrencyModel::query()->findOrFail($currencyId);
        $directory = app(CurrencyDirectoryInterface::class);

        // Pre-warm cache
        $cached = $directory->find($currencyId);
        self::assertNotNull($cached);
        self::assertSame(2, $cached['decimal_places']);
        self::assertSame(2, $directory->findByCode('CUS')['decimal_places']);

        $service = app(CurrencyCatalogService::class);

        $updated = $this->withTenantRequestContext(
            $tenantId,
            $userId,
            fn () => $service->update($currencyId, (int) $currency->row_version, [
                'decimal_places' => 4,
            ]),
        );

        self::assertSame(4, (int) $updated->getAttribute('decimal_places'));

        // Cache must be invalidated automatically by the catalog mutation
        $fresh = $directory->find($currencyId);
        self::assertNotNull($fresh);
        self::assertSame(4, $fresh['decimal_places']);
        self::assertSame(4, $directory->findByCode('CUS')['decimal_places']);
        self::assertSame(4, $directory->getDecimalPlaces(currencyId: $currencyId));
        self::assertSame(4, $directory->getDecimalPlaces(code: 'CUS'));
    }
}
