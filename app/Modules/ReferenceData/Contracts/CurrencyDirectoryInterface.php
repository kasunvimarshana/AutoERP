<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\ReferenceData\Contracts;

interface CurrencyDirectoryInterface
{
    /** @return array{id:int,code:string,name:string,symbol:?string,decimal_places:int,is_active:bool}|null */
    public function find(?int $currencyId, bool $lockForUpdate = false): ?array;

    /** @return array{id:int,code:string,name:string,symbol:?string,decimal_places:int,is_active:bool}|null */
    public function findByCode(?string $code, bool $lockForUpdate = false): ?array;

    public function getDecimalPlaces(?int $currencyId = null, ?string $code = null): int;

    public function isActive(?int $currencyId, bool $lockForUpdate = false): bool;

    /** @return list<array{id:int,code:string,name:string,symbol:?string,decimal_places:int,is_active:bool}> */
    public function allActive(): array;

    public function clearCache(): void;
}
