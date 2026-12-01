<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Contracts;

use Modules\Invoice\DTOs\BalanceResultData;
use Modules\Invoice\DTOs\InvoiceBalanceResult;

interface InvoiceBalanceProviderInterface
{
    /**
     * @param  list<int>  $invoiceIds
     * @return array<int, array{
     *     id: int,
     *     invoice_number: string|null,
     *     invoice_date: string|null,
     *     currency_code: string|null,
     *     exchange_rate: string,
     *     name: string
     * }>
     */
    public function getInvoiceReferences(array $invoiceIds): array;

    /**
     * @param  list<int>  $invoiceIds
     * @return array<int, array{
     *     invoice_number: string|null,
     *     invoice_date: string|null,
     *     sources: list<array{type: string, number: string}>
     * }>
     */
    public function getInvoiceReceiptReferences(array $invoiceIds, ?int $organizationUnitId): array;

    public function getInvoiceBalance(int $invoiceId): InvoiceBalanceResult;

    public function getBalance(int $invoiceId): BalanceResultData;

    public function getInvoiceStatus(int $invoiceId): string;

    /**
     * @param  list<int>  $partyIds
     * @return array<int, list<array{amount: string, currency_code: string|null, base_amount?: string}>>
     */
    public function getOutstandingTotalsForParties(
        int $tenantId,
        ?int $organizationUnitId,
        string $partyType,
        array $partyIds,
    ): array;

    /**
     * @return array{
     *     currency_code: string|null,
     *     currency_id: int|null,
     *     total_exposure: string,
     *     total_base_exposure: string,
     *     unconverted_currencies: list<string>,
     * }
     */
    public function getPartyExposureInCurrency(
        int $tenantId,
        ?int $organizationUnitId,
        string $partyType,
        int $partyId,
        ?int $targetCurrencyId = null,
        ?string $targetCurrencyCode = null,
        ?string $targetExchangeRate = null,
    ): array;

    /**
     * @return list<BalanceResultData>
     */
    public function getPayableBalancesForParty(
        int $tenantId,
        ?int $organizationUnitId,
        string $partyType,
        int $partyId,
        ?int $currencyId,
    ): array;

    /** Set $inferCurrency when a new payment can inherit the invoice currency. */
    public function validatePayableState(
        int $invoiceId,
        int $tenantId,
        ?int $organizationUnitId,
        string $partyType,
        int $partyId,
        ?int $currencyId = null,
        bool $inferCurrency = false,
    ): BalanceResultData;
}
