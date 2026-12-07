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

use Modules\Invoice\Enums\InvoiceDirection;

interface InvoicePaymentMethodProviderInterface
{
    /** @return list<string> */
    public function namesForInvoice(
        int $invoiceId,
        int $tenantId,
        ?int $organizationUnitId,
    ): array;

    /** @return list<array{number: string, date: ?string, method: string, amount: string, description?: ?string}> */
    public function settledAllocationsForInvoice(
        int $invoiceId,
        int $tenantId,
        ?int $organizationUnitId,
        InvoiceDirection $invoiceDirection,
        string $partyType,
        int $partyId,
    ): array;
}
