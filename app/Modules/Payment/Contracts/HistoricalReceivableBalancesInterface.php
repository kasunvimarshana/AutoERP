<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Contracts;

use Closure;
use Illuminate\Database\Query\Builder;

interface HistoricalReceivableBalancesInterface
{
    public function balances(int $tenantId, string $asOfDate): Builder;

    public function invoiceReversalDates(int $tenantId): Builder;

    /** @param Closure(Builder): mixed $scopeInvoices */
    public function assertCoverage(int $tenantId, string $asOfDate, Closure $scopeInvoices, ?Builder $coveredCreditIds = null): void;
}
