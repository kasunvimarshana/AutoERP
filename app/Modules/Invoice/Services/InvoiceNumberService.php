<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Invoice\Services;

use Modules\Invoice\DTOs\CreateInvoiceData;
use Modules\Invoice\Models\Invoice;
use Modules\Sequence\Services\Sequences\GenerateSequenceNumberService;
use RuntimeException;

final class InvoiceNumberService
{
    public function __construct(private readonly GenerateSequenceNumberService $sequences) {}

    public function resolve(CreateInvoiceData $data): string
    {
        if ($data->invoiceNumber !== null && trim($data->invoiceNumber) !== '') {
            return trim($data->invoiceNumber);
        }

        $result = $this->sequences->execute([
            'tenant_id' => $data->tenantId,
            'organization_unit_id' => $data->organizationUnitId,
            'document_type' => 'invoice_'.$data->invoiceType->value,
            'period_type' => 'yearly',
            'at_date' => $data->invoiceDate,
            'prefix' => strtoupper($data->invoiceType->value).'-{PERIOD}-',
            'padding' => 6,
        ],
            numberExists: static fn (string $number): bool => Invoice::query()
                ->withTrashed()
                ->forTenant($data->tenantId)
                ->where('invoice_number', $number)
                ->exists(),
            continueFromOrganizationUnits: true,
            maxLength: 100,
        );

        if ($result->isFailure()) {
            throw new RuntimeException($result->errorOrFail()->message);
        }

        $payload = $result->valueOrFail();

        return (string) $payload['generated_number'];
    }
}
