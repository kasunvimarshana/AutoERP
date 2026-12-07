<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services\Invoice;

use Modules\Invoice\Contracts\InvoiceDefaultPrintLayoutProviderInterface;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceLayoutType;
use Modules\Invoice\Enums\InvoiceOrientation;
use Modules\Invoice\Enums\InvoicePaperSize;
use Modules\Invoice\Enums\InvoicePartyType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceLayout;
use Modules\VehicleRental\Enums\BaseChargeSource;
use Modules\VehicleRental\Enums\UsageChargeSource;
use Modules\VehicleRental\Services\OwnerSettlementBillingService;
use Modules\VehicleRental\Services\RentalInvoiceQuery;

final class RentalInvoicePrintLayoutProvider implements InvoiceDefaultPrintLayoutProviderInterface
{
    private const SHARED_SOURCES = [
        'vehicle_rental_billing_cycle',
        'vehicle_rental_billing_cycle_supplementary',
        'vehicle_rental_billing_cycle_consolidated',
        'vehicle_rental_billing_cycle_credit_note',
        'vehicle_rental_agreement_adjustment',
    ];

    public function layoutFor(Invoice $invoice): ?InvoiceLayout
    {
        $customer = $invoice->direction === InvoiceDirection::Outbound
            && $invoice->party_type === InvoicePartyType::Customer->value;
        $owner = $invoice->direction === InvoiceDirection::Inbound
            && $invoice->party_type === InvoicePartyType::Supplier->value;
        if (! $invoice->exists || (! $customer && ! $owner)) {
            return null;
        }

        $sideSources = $customer
            ? [BaseChargeSource::Customer->value, UsageChargeSource::Customer->value, 'vehicle_rental_customer_recovery']
            : [BaseChargeSource::Owner->value, UsageChargeSource::Owner->value, OwnerSettlementBillingService::SOURCE_TYPE];
        $primarySources = [...self::SHARED_SOURCES, ...$sideSources];
        $supportingSources = $customer
            ? [RentalInvoiceQuery::CUSTOMER_CYCLE_CHART]
            : [OwnerSettlementBillingService::CHART_SOURCE_TYPE, RentalInvoiceQuery::OWNER_CYCLE_CHART];
        $invoice->loadMissing('sources');
        $sources = $invoice->sources->pluck('source_type');
        if ($sources->intersect($primarySources)->isEmpty()
            || $sources->diff([...$primarySources, ...$supportingSources])->isNotEmpty()) {
            return null;
        }

        return new InvoiceLayout([
            'tenant_id' => $invoice->tenant_id,
            'code' => $customer ? 'rental_customer_invoice' : 'rental_owner_bill',
            'name' => $customer ? 'Customer Rental Invoice' : 'Vehicle Owner Bill',
            'template_type' => InvoiceLayoutType::Preset->value,
            'view_template' => $customer ? 'invoice.layouts.rental-customer' : 'invoice.layouts.rental-owner',
            'paper_size' => InvoicePaperSize::A4->value,
            'orientation' => InvoiceOrientation::Portrait->value,
            'settings' => [
                'show_financial_detail' => true,
                'reference_labels' => [
                    'Agreement Reference', 'Cycle Number', 'Invoice Mode', 'Vehicle Registration',
                    'Assigned Vehicle(s)', 'Assigned Driver(s)', 'Credit Reason', 'Provisional document', 'Replaces provisional document',
                    'Adjusted invoice', 'Replacement invoice', 'Base rent invoice',
                ],
            ],
        ]);
    }
}
