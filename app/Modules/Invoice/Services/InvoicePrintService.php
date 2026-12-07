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

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Configuration\Contracts\ConfigurationResolverInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Contracts\InvoiceLayoutResolverInterface;
use Modules\Invoice\Contracts\InvoicePaymentMethodProviderInterface;
use Modules\Invoice\Data\InvoicePrintContext;
use Modules\Invoice\Enums\AdjustmentEffect;
use Modules\Invoice\Enums\AdjustmentType;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceDocumentKind;
use Modules\Invoice\Enums\InvoicePaperSize;
use Modules\Invoice\Enums\InvoicePrintLayout;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceAdjustment;
use Modules\Invoice\Models\InvoiceDocumentSnapshot;
use Modules\Invoice\Models\InvoiceLayout;
use Modules\Invoice\Models\InvoiceLine;
use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;

final class InvoicePrintService
{
    private const DEFAULT_TAX_LABEL = 'Tax';

    private const TIMEZONE_CONFIGURATION_KEY = 'localization.timezone';

    public const SIGNED_URL_TTL_MINUTES = 15;

    private const MONEY_SCALE = 2;

    private const QUANTITY_SCALE = 2;

    private const ZERO_AMOUNT = '0.000000';

    public function __construct(
        private readonly InvoiceAmountInWordsFormatter $amountInWords,
        private readonly DecimalMath $math,
        private readonly ConfigurationResolverInterface $configuration,
        private readonly TenantExecutionContextInterface $executionContext,
        private readonly InvoicePaymentMethodProviderInterface $paymentMethods,
        private readonly InvoiceLayoutResolverInterface $layoutResolver,
        private readonly InvoiceFinancialPresentation $financialPresentation,
        private readonly ?TimezoneResolverInterface $timezoneResolver = null,
        private readonly ?InvoiceCustomBladeRenderer $customBladeRenderer = null,
        private readonly ?CurrencyDirectoryInterface $currencies = null,
    ) {}

    /** @return Builder<Invoice> */
    public function scopedQuery(int $tenantId, ?int $organizationUnitId): Builder
    {
        $query = Invoice::query()
            ->with([
                'tenant',
                'organizationUnit',
                'currency',
                'documentSnapshot',
                'adjustments',
                'lines' => static fn ($query) => $query->orderBy('line_number'),
            ])
            ->where('tenant_id', $tenantId);

        return $organizationUnitId === null
            ? $query->whereNull('organization_unit_id')
            : $query->where('organization_unit_id', $organizationUnitId);
    }

    public function findScoped(int $invoiceId, int $tenantId, ?int $organizationUnitId): ?Invoice
    {
        return $this->scopedQuery($tenantId, $organizationUnitId)->find($invoiceId);
    }

    /** @return array<string, mixed> */
    public function viewData(
        Invoice $invoice,
        ?string $pdfUrl = null,
        string $mode = 'print',
        ?InvoicePrintContext $printContext = null,
        ?InvoiceLayout $requestedLayout = null,
        ?string $printer = null,
    ): array {
        $this->executionContext->runForTenant((int) $invoice->tenant_id, static fn () => $invoice->loadMissing([
            'tenant',
            'organizationUnit',
            'documentSnapshot',
            'adjustments',
            'lines' => static fn ($query) => $query->orderBy('line_number'),
        ]));

        $currency = $this->currency($invoice);
        $snapshot = $invoice->documentSnapshot;
        $kind = $snapshot instanceof InvoiceDocumentSnapshot
            ? $this->documentKind($snapshot->document_kind)
            : $this->legacyDocumentKind($invoice);
        $supplier = $snapshot instanceof InvoiceDocumentSnapshot
            ? $this->snapshotParty($snapshot, 'seller')
            : $this->supplier($invoice);
        $purchaser = $snapshot instanceof InvoiceDocumentSnapshot
            ? $this->snapshotParty($snapshot, 'buyer')
            : $this->purchaser($invoice);
        $taxLabel = $this->taxLabel($invoice->lines);
        $resolvedLayout = $requestedLayout ?? $this->resolveLayout($invoice, printer: $printer);
        $showsFinancialDetail = ! $resolvedLayout->exists && ($resolvedLayout->settings['show_financial_detail'] ?? false);
        $layout = $resolvedLayout->toLegacyPrintLayout();
        $isThermal = $resolvedLayout->paper_size === InvoicePaperSize::Thermal80mm->value;
        $usesFocusedPrint = $this->usesFocusedPrint($invoice);
        $usesOutboundLayout = $this->isOutbound($invoice)
            && in_array($this->enumValue($invoice->invoice_type), [
                InvoiceType::Service->value,
                InvoiceType::Sales->value,
            ], true);
        $isOutboundA4 = ! $isThermal && ! $showsFinancialDetail && $usesOutboundLayout && $layout === InvoicePrintLayout::StandardA4;
        $isOutboundContinuous = $usesOutboundLayout && $layout === InvoicePrintLayout::Continuous85By55;
        $lines = $this->lines($invoice->lines, $currency, $showsFinancialDetail);

        $templateType = $resolvedLayout->template_type instanceof BackedEnum
            ? (string) $resolvedLayout->template_type->value
            : (string) ($resolvedLayout->template_type ?? 'preset');

        $result = [
            'mode' => $mode,
            'pdf_url' => $pdfUrl,
            'layout_model' => $resolvedLayout,
            'layout' => [
                'code' => $resolvedLayout->code,
                'name' => $resolvedLayout->name,
                'paper_size' => $resolvedLayout->paper_size,
                'orientation' => $resolvedLayout->orientation,
                'template_type' => $templateType,
                'view_template' => $resolvedLayout->view_template,
                'blade_content' => $resolvedLayout->blade_content,
                'is_compact' => $resolvedLayout->isCompact(),
                'custom_css' => $resolvedLayout->custom_css,
                'header_content' => $resolvedLayout->header_content,
                'footer_content' => $resolvedLayout->footer_content,
                'settings' => $resolvedLayout->settings ?? [],
            ],
            'print_layout' => [
                'value' => $layout->value,
                'css_class' => $isThermal ? $resolvedLayout->cssClass() : $layout->cssClass(),
                'paper_size' => $isThermal ? $resolvedLayout->paper_size : $layout->paperSize(),
                'orientation' => $isThermal ? $resolvedLayout->orientation : $layout->orientation(),
                'css_page_size' => $isThermal ? $resolvedLayout->cssPageSize() : $layout->cssPageSize(),
                'css_page_margin' => $isThermal
                    ? $resolvedLayout->cssPageMargin()
                    : ($isOutboundContinuous
                    ? $layout->serviceContinuousCssPageMargin()
                    : $layout->cssPageMargin()),
                'continuous_width' => $layout->continuousCssWidth(),
                'continuous_height' => $layout->continuousCssHeight(),
                'continuous_horizontal_margin' => $layout->continuousCssHorizontalMargin(),
                'continuous_vertical_margin' => $layout->continuousCssVerticalMargin(),
                'is_compact' => $layout->isCompact(),
                'is_outbound_a4' => $isOutboundA4,
                'is_outbound_continuous' => $isOutboundContinuous,
                'service_content_min_height' => $layout->serviceContinuousContentMinHeight(),
            ],
            'print_context' => $this->printContext($invoice, $printContext),
            'document' => [
                'title' => $kind->title(),
                'number_label' => $kind->numberLabel(),
                'invoice_number' => $this->nullableString($invoice->invoice_number) ?? 'Unnumbered invoice',
                'invoice_date' => $this->dateString($invoice->invoice_date),
                'invoice_date_display' => $invoice->invoice_date instanceof DateTimeInterface
                    ? $invoice->invoice_date->format('d M Y')
                    : $this->dateString($invoice->invoice_date),
                'due_date' => $this->dateString($invoice->due_date),
                'invoice_type' => $this->label($this->enumValue($invoice->invoice_type)),
                'direction' => $this->label($this->enumValue($invoice->direction)),
                'status' => $this->label($this->enumValue($invoice->status)),
                'status_value' => $this->enumValue($invoice->status),
                'kind' => $kind->value,
                'tax_label' => $taxLabel,
                'currency' => $currency,
                'supplier' => $supplier,
                'purchaser' => $purchaser,
                'purchaser_reference_fields' => $snapshot instanceof InvoiceDocumentSnapshot
                    ? ($snapshot->purchaser_reference_fields ?? [])
                    : [],
                'supply_date' => $snapshot instanceof InvoiceDocumentSnapshot ? $this->dateString($snapshot->supply_date) : null,
                'supply_period_start' => $snapshot instanceof InvoiceDocumentSnapshot ? $this->dateString($snapshot->supply_period_start) : null,
                'supply_period_end' => $snapshot instanceof InvoiceDocumentSnapshot ? $this->dateString($snapshot->supply_period_end) : null,
                'place_of_supply' => $snapshot instanceof InvoiceDocumentSnapshot ? $this->nullableString($snapshot->place_of_supply) : null,
                'payment_mode' => $snapshot instanceof InvoiceDocumentSnapshot ? $this->nullableString($snapshot->payment_mode) : null,
                'resolved_payment_mode' => $this->resolvedPaymentMode($invoice, $snapshot),
                'payment_terms' => $snapshot instanceof InvoiceDocumentSnapshot ? $this->nullableString($snapshot->payment_terms) : null,
                'amount_in_words' => $this->amountInWords->format($invoice->grand_total, $currency['code']),
                'notes' => $this->nullableString($invoice->notes),
                'warnings' => [],
                'uses_focused_print' => $usesFocusedPrint,
                'capitalizes_company_header' => $this->isOutbound($invoice),
                'shows_service_discount_breakdown' => $this->enumValue($invoice->invoice_type) === InvoiceType::Service->value,
                'lines' => $lines,
                'amounts' => $this->amounts($invoice, $currency, $taxLabel, $usesFocusedPrint, $showsFinancialDetail),
            ],
        ];

        if ($showsFinancialDetail) {
            $result['financial_detail'] = $this->executionContext->runForTenant(
                (int) $invoice->tenant_id,
                fn (): array => $this->financialDetail($invoice, $currency, $result['document']['purchaser_reference_fields'], $resolvedLayout),
            );
        }

        if ($resolvedLayout->isBlade() && ! empty($resolvedLayout->blade_content) && $this->customBladeRenderer !== null) {
            $result['custom_blade_html'] = $this->customBladeRenderer->render(
                $resolvedLayout->blade_content,
                $result,
                isSafeMode: ($mode === 'preview'),
            );
        }

        return $result;
    }

    public function layout(Invoice $invoice, ?string $explicitCode = null, ?string $printer = null): InvoicePrintLayout
    {
        return $this->resolveLayout($invoice, $explicitCode, $printer)->toLegacyPrintLayout();
    }

    public function resolveLayout(Invoice $invoice, ?string $explicitCode = null, ?string $printer = null): InvoiceLayout
    {
        return $this->layoutResolver->resolve($invoice, $explicitCode, $printer);
    }

    public function filename(Invoice $invoice): string
    {
        $number = $this->nullableString($invoice->invoice_number) ?? (string) $invoice->getKey();
        $safeNumber = preg_replace('/[^A-Za-z0-9._-]+/', '-', $number);
        $safeNumber = trim((string) $safeNumber, '-');

        return 'invoice-'.($safeNumber === '' ? (string) $invoice->getKey() : $safeNumber).'.pdf';
    }

    /** @param Collection<int, InvoiceLine> $lines @return list<array<string, mixed>> */
    private function lines(Collection $lines, array $currency, bool $showsFinancialDetail): array
    {
        return $lines
            ->sortBy('line_number')
            ->values()
            ->map(fn (InvoiceLine $line): array => [
                'line_number' => (int) $line->line_number,
                'reference' => $this->lineReference($line),
                'item_code' => $this->nullableString($line->item_code_snapshot),
                'item' => $this->lineItemLabel($line),
                'display_name' => $this->lineDisplayName($line),
                'description' => (string) $line->description,
                'formula' => $this->nullableString($line->metadata['rental_formula'] ?? null),
                'override_reason' => $this->nullableString($line->metadata['rental_override_reason'] ?? null),
                'original_amount' => isset($line->metadata['rental_original_amount'])
                    ? $this->money($line->metadata['rental_original_amount'], $currency, $showsFinancialDetail) : null,
                'line_deductions' => array_map(fn (array $deduction): array => [
                    'label' => $deduction['label'],
                    'amount' => $this->money($deduction['amount'], $currency, $showsFinancialDetail),
                ], $line->metadata['rental_line_deductions'] ?? []),
                'quantity' => [
                    'raw' => (string) $line->quantity,
                    'display' => $this->formatDecimal($line->quantity, self::QUANTITY_SCALE),
                    'exact_display' => rtrim(rtrim($this->formatDecimal($line->quantity, DecimalMath::SCALE), '0'), '.'),
                ],
                'uom' => $this->nullableString($line->uom_code_snapshot)
                    ?? $this->nullableString($line->uom_name_snapshot)
                    ?? ($showsFinancialDetail ? $this->nullableString($line->metadata['rental_unit'] ?? null) : null),
                'unit_price' => $this->money($line->unit_price, $currency, $showsFinancialDetail),
                'discount_amount' => $this->money($line->discount_amount, $currency, $showsFinancialDetail),
                'tax_amount' => $this->money($showsFinancialDetail ? $this->financialPresentation->ordinaryTaxForLine($line) : $line->tax_amount, $currency, $showsFinancialDetail),
                'included_tax' => $showsFinancialDetail ? $this->money($this->financialPresentation->inclusiveTaxForLine($line), $currency, true) : null,
                'tax_components' => $showsFinancialDetail ? array_map(fn (array $tax): array => [
                    ...$tax,
                    'rate' => rtrim(rtrim($this->formatDecimal($tax['rate'], DecimalMath::SCALE), '0'), '.'),
                    'amount' => $this->money($tax['amount'], $currency, true),
                ], $this->financialPresentation->ordinaryTaxComponents($line)) : [],
                'charge_amount' => $this->money($line->charge_amount, $currency, $showsFinancialDetail),
                'line_total' => $this->money($line->line_total, $currency, $showsFinancialDetail),
            ])
            ->all();
    }

    /** @return array<string, array{label:string, raw:string, display:string}> */
    private function amounts(Invoice $invoice, array $currency, string $taxLabel, bool $usesFocusedPrint, bool $preservePrecision): array
    {
        $lineDiscountTotal = $invoice->lines->reduce(
            fn (string $total, InvoiceLine $line): string => $this->math->add($total, (string) $line->discount_amount),
            self::ZERO_AMOUNT,
        );
        $billDiscountTotal = $invoice->adjustments
            ->filter(static fn (InvoiceAdjustment $adjustment): bool => $adjustment->adjustment_type === AdjustmentType::Discount
                && $adjustment->effect === AdjustmentEffect::Decrease)
            ->reduce(
                fn (string $total, InvoiceAdjustment $adjustment): string => $this->math->add($total, (string) $adjustment->amount),
                self::ZERO_AMOUNT,
            );

        return [
            'subtotal' => $this->labeledMoney('Total Value of Supply', $invoice->subtotal, $currency),
            'line_discount_total' => $this->labeledMoney('Line discount', $lineDiscountTotal, $currency),
            'bill_discount_total' => $this->labeledMoney('Bill discount', $billDiscountTotal, $currency),
            'discount_total' => $this->labeledMoney('Discounts', $invoice->discount_total, $currency),
            'tax_total' => $this->labeledMoney($taxLabel.' Amount', $invoice->tax_total, $currency),
            'charge_total' => $this->labeledMoney('Charges', $invoice->charge_total, $currency),
            'adjustment_total' => $this->labeledMoney('Other adjustments', $invoice->adjustment_total, $currency),
            'grand_total' => $this->labeledMoney('Total Amount including '.$taxLabel, $invoice->grand_total, $currency, $preservePrecision),
            'paid_total' => $this->labeledMoney('Paid', $invoice->paid_total, $currency, $preservePrecision),
            'credit_total' => $this->labeledMoney($usesFocusedPrint ? 'Credit' : 'Credits', $invoice->credit_total, $currency, $preservePrecision),
            'balance_due' => $this->labeledMoney('Balance due', $invoice->balance_due, $currency, $preservePrecision),
        ];
    }

    private function financialDetail(Invoice $invoice, array $currency, array $references, InvoiceLayout $layout): array
    {
        $invoice->loadMissing('sources');
        $referenceLabels = $layout->settings['reference_labels'] ?? [];
        $references = collect($references)->filter(fn (array $reference): bool => in_array($reference['label'], $referenceLabels, true));
        $sourceNumbers = $invoice->sources->pluck('source_document_number')->filter()->unique()->diff($references->pluck('value'))->values();

        $payments = $invoice->party_id === null ? [] : $this->paymentMethods->settledAllocationsForInvoice(
            (int) $invoice->id,
            (int) $invoice->tenant_id,
            $invoice->organization_unit_id,
            $invoice->direction,
            $invoice->party_type,
            (int) $invoice->party_id,
        );

        return [
            'references' => $references->all(),
            'source_numbers' => $sourceNumbers->all(),
            'totals' => array_map(fn (string $amount): array => $this->money($amount, $currency, true), $this->financialPresentation->totals($invoice)),
            'adjustments' => $invoice->adjustments->sortBy('id')->map(fn (InvoiceAdjustment $adjustment): array => [
                'label' => $adjustment->name,
                'type' => $this->label($adjustment->adjustment_type->value),
                'description' => $adjustment->description,
                'amount' => $this->money($adjustment->effect === AdjustmentEffect::Decrease
                    ? $this->math->sub('0', (string) $adjustment->amount)
                    : $adjustment->amount, $currency, true),
            ])->values()->all(),
            'payments' => array_map(fn (array $payment): array => [
                ...$payment,
                'amount' => $this->money($payment['amount'], $currency, true),
            ], $payments),
            'credits' => array_map(fn (array $credit): array => [
                'label' => $credit['label'],
                'amount' => $this->money($credit['amount'], $currency, true),
            ], $this->financialPresentation->credits($invoice)),
            'is_unposted' => in_array($invoice->status, [InvoiceStatus::Draft, InvoiceStatus::Approved], true),
            'is_inactive' => in_array($invoice->status, [InvoiceStatus::Cancelled, InvoiceStatus::Void, InvoiceStatus::Reversed], true),
        ];
    }

    private function resolvedPaymentMode(Invoice $invoice, mixed $snapshot): ?string
    {
        $methodNames = $this->paymentMethods->namesForInvoice(
            (int) $invoice->getKey(),
            (int) $invoice->tenant_id,
            $invoice->organization_unit_id === null ? null : (int) $invoice->organization_unit_id,
        );
        if ($methodNames !== []) {
            return implode(', ', $methodNames);
        }

        $snapshotMode = $snapshot instanceof InvoiceDocumentSnapshot
            ? $this->nullableString($snapshot->payment_mode)
            : null;
        if ($snapshotMode !== null) {
            return $snapshotMode;
        }

        return $this->usesFocusedPrint($invoice)
            && $this->math->isPositive((string) $invoice->balance_due)
                ? 'Credit'
                : null;
    }

    private function usesFocusedPrint(Invoice $invoice): bool
    {
        return in_array($this->enumValue($invoice->invoice_type), [
            InvoiceType::Service->value,
            InvoiceType::Purchase->value,
            InvoiceType::Sales->value,
        ], true);
    }

    /** @param Collection<int, InvoiceLine> $lines */
    private function taxLabel(Collection $lines): string
    {
        $taxNames = [];
        foreach ($lines as $line) {
            if (! is_array($line->tax_snapshot)) {
                continue;
            }

            foreach ($line->tax_snapshot as $tax) {
                if (! is_array($tax) || (bool) ($tax['is_withholding'] ?? false)) {
                    continue;
                }

                $name = $this->nullableString($tax['tax_code'] ?? null)
                    ?? $this->nullableString($tax['tax_name'] ?? null)
                    ?? $this->nullableString($tax['tax_type'] ?? null);
                if ($name !== null) {
                    $taxNames[] = mb_strtolower($name);
                }
            }
        }

        if ($taxNames !== [] && collect($taxNames)->every(static fn (string $name): bool => str_contains($name, 'vat'))) {
            return 'VAT';
        }

        return self::DEFAULT_TAX_LABEL;
    }

    /** @return array{label:string, raw:string, display:string} */
    private function labeledMoney(string $label, mixed $value, array $currency, bool $preservePrecision = false): array
    {
        return [
            'label' => $label,
            ...$this->money($value, $currency, $preservePrecision),
        ];
    }

    /** @return array{raw:string, display:string} */
    private function money(mixed $value, array $currency, bool $preservePrecision = false): array
    {
        $raw = $this->decimalString($value);
        $scale = (int) ($currency['scale'] ?? self::MONEY_SCALE);
        if ($preservePrecision) {
            $fraction = explode('.', $raw, 2)[1] ?? '';
            $scale = max($scale, strlen(rtrim($fraction, '0')));
        }

        return [
            'raw' => $raw,
            'display' => trim(($currency['prefix'] ?? '').' '.$this->formatDecimal($raw, $scale)),
        ];
    }

    /** @return array{code:?string, symbol:?string, prefix:string, scale:int} */
    private function currency(Invoice $invoice): array
    {
        $symbol = $this->nullableString($invoice->currency_symbol_snapshot);
        $code = $this->nullableString($invoice->currency_code_snapshot);
        $scale = (int) ($invoice->currency?->decimal_places
            ?? ($code !== null && $this->currencies !== null ? $this->currencies->getDecimalPlaces(currencyId: $invoice->currency_id, code: $code) : null)
            ?? match ($code) {
                'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' => 0,
                'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
                'CLF', 'UYW' => 4,
                default => self::MONEY_SCALE,
            });

        return [
            'code' => $code,
            'symbol' => $symbol,
            'prefix' => $symbol ?? $code ?? '',
            'scale' => $scale,
        ];
    }

    /** @return array{name:string,tin:?string,vat_registration_number:?string,svat_registration_number:?string,address:?string,phone:?string,email:?string} */
    private function snapshotParty(InvoiceDocumentSnapshot $snapshot, string $prefix): array
    {
        return [
            'name' => (string) $snapshot->getAttribute($prefix.'_legal_name'),
            'tin' => $this->nullableString($snapshot->getAttribute($prefix.'_tin')),
            'vat_registration_number' => $this->nullableString($snapshot->getAttribute($prefix.'_vat_registration_number')),
            'svat_registration_number' => $this->nullableString($snapshot->getAttribute($prefix.'_svat_registration_number')),
            'address' => $this->nullableString($snapshot->getAttribute($prefix.'_address')),
            'phone' => $this->nullableString($snapshot->getAttribute($prefix.'_phone')),
            'email' => $this->nullableString($snapshot->getAttribute($prefix.'_email')),
        ];
    }

    private function supplier(Invoice $invoice): array
    {
        return $this->isOutbound($invoice)
            ? $this->organizationParty($invoice)
            : $this->counterparty($invoice, 'Supplier');
    }

    private function purchaser(Invoice $invoice): array
    {
        return $this->isOutbound($invoice)
            ? $this->counterparty($invoice, 'Purchaser')
            : $this->organizationParty($invoice);
    }

    private function organizationParty(Invoice $invoice): array
    {
        $organization = $invoice->organizationUnit;
        $tenant = $invoice->tenant;
        $name = $this->nullableString($organization?->name)
            ?? $this->nullableString($tenant?->name)
            ?? 'Organization';

        return [
            'name' => $name,
            'tin' => null,
            'vat_registration_number' => null,
            'svat_registration_number' => null,
            'address' => null,
            'phone' => null,
            'email' => null,
        ];
    }

    private function counterparty(Invoice $invoice, string $fallbackName): array
    {
        $name = $this->nullableString($invoice->party_legal_name_snapshot)
            ?? $this->nullableString($invoice->party_name_snapshot)
            ?? $this->nullableString($invoice->party_code_snapshot)
            ?? $fallbackName;

        return [
            'name' => $name,
            'tin' => $this->nullableString($invoice->party_tax_registration_snapshot),
            'vat_registration_number' => null,
            'svat_registration_number' => null,
            'address' => null,
            'phone' => $this->nullableString($invoice->party_phone_snapshot),
            'email' => $this->nullableString($invoice->party_email_snapshot),
        ];
    }

    private function documentKind(mixed $value): InvoiceDocumentKind
    {
        return $value instanceof InvoiceDocumentKind
            ? $value
            : InvoiceDocumentKind::from((string) $value);
    }

    private function legacyDocumentKind(Invoice $invoice): InvoiceDocumentKind
    {
        $type = $this->enumValue($invoice->invoice_type);
        $direction = $this->enumValue($invoice->direction);
        if ($type === InvoiceType::Credit->value) {
            return InvoiceDocumentKind::CreditNote;
        }
        if ($type === InvoiceType::Debit->value) {
            return InvoiceDocumentKind::DebitNote;
        }
        if ($type === InvoiceType::Rental->value && $direction === InvoiceDirection::Inbound->value) {
            return InvoiceDocumentKind::OwnerPayableVoucher;
        }
        if ($direction === InvoiceDirection::Inbound->value) {
            return InvoiceDocumentKind::PurchaseInvoice;
        }

        return $invoice->lines->contains(static function (InvoiceLine $line): bool {
            if (! is_array($line->tax_snapshot)) {
                return false;
            }
            foreach ($line->tax_snapshot as $tax) {
                if (is_array($tax) && ! (bool) ($tax['is_withholding'] ?? false)) {
                    return true;
                }
            }

            return false;
        }) ? InvoiceDocumentKind::TaxInvoice : InvoiceDocumentKind::Invoice;
    }

    private function lineItemLabel(InvoiceLine $line): ?string
    {
        $name = $this->nullableString($line->item_name_snapshot);
        $code = $this->nullableString($line->item_code_snapshot);

        return $name !== null && $code !== null ? $code.' - '.$name : $name ?? $code;
    }

    private function lineDisplayName(InvoiceLine $line): string
    {
        return $this->nullableString($line->item_name_snapshot)
            ?? $this->nullableString($line->description)
            ?? $this->nullableString($line->item_code_snapshot)
            ?? 'Item '.(int) $line->line_number;
    }

    private function lineReference(InvoiceLine $line): string
    {
        return $this->nullableString($line->item_code_snapshot)
            ?? $this->nullableString($line->item_name_snapshot)
            ?? (string) $line->line_number;
    }

    private function isOutbound(Invoice $invoice): bool
    {
        return $this->enumValue($invoice->direction) === InvoiceDirection::Outbound->value;
    }

    private function enumValue(mixed $value): ?string
    {
        return $value instanceof BackedEnum ? (string) $value->value : $this->nullableString($value);
    }

    private function label(?string $value): string
    {
        $value = $this->nullableString($value);

        return $value === null ? 'Not set' : ucwords(str_replace('_', ' ', $value));
    }

    private function dateString(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $this->nullableString($value);
    }

    private function decimalString(mixed $value): string
    {
        $value = $this->nullableString($value);

        return $value === null ? '0.000000' : $value;
    }

    private function formatDecimal(mixed $value, int $scale): string
    {
        $decimal = $this->decimalString($value);
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $decimal) !== 1) {
            return number_format((float) $decimal, $scale);
        }

        $rounded = $this->math->round($decimal, $scale);
        $negative = $this->math->isNegative($rounded);
        $absolute = $negative ? substr($rounded, 1) : $rounded;
        [$whole, $fraction] = array_pad(explode('.', $absolute, 2), 2, '');
        $whole = $whole === '' ? '0' : $whole;
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole) ?? $whole;

        return ($negative ? '-' : '').$whole.($scale > 0 ? '.'.str_pad($fraction, $scale, '0') : '');
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @return array{printed_at:string,printed_at_short:string,printed_by:string,copy_type:?string}|null */
    private function printContext(Invoice $invoice, ?InvoicePrintContext $context): ?array
    {
        if ($context === null) {
            return null;
        }

        $timezone = $this->timezoneResolver !== null
            ? $this->timezoneResolver->resolve((int) $invoice->tenant_id, $invoice->organization_unit_id === null ? null : (int) $invoice->organization_unit_id)
            : (string) $this->configurationValue($invoice, self::TIMEZONE_CONFIGURATION_KEY);
        if ($timezone === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            $timezone = (string) config('app.timezone', 'UTC');
        }
        $printedAt = DateTimeImmutable::createFromInterface($context->printedAt)
            ->setTimezone(new DateTimeZone($timezone));

        return [
            'printed_at' => $printedAt->format('d M Y h:i A'),
            'printed_at_short' => $printedAt->format('d/m/y H:i'),
            'printed_by' => $context->printedBy,
            'copy_type' => $context->copyType?->label(),
        ];
    }

    private function configurationValue(Invoice $invoice, string $key): mixed
    {
        $tenantId = (int) $invoice->tenant_id;
        $organizationUnitId = $invoice->organization_unit_id === null
            ? null
            : (int) $invoice->organization_unit_id;

        return $this->executionContext->runForTenant(
            $tenantId,
            fn (): mixed => $this->configuration->value($key, $tenantId, $organizationUnitId),
        );
    }
}
