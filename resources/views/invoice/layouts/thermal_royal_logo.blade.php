{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
@php
    $thermalLogoPath = public_path('images/invoice/royal-car-care-thermal-logo.jpg');
    $thermalLogoContents = is_readable($thermalLogoPath) ? file_get_contents($thermalLogoPath) : false;
    $thermalLogoData = $thermalLogoContents !== false ? base64_encode($thermalLogoContents) : null;
@endphp
<div class="thermal-receipt" style="width: 72mm; margin: 0; font-family: Arial, Helvetica, sans-serif; font-size: 13px; line-height: 1.3; color: #000;">
    <!-- Store Header -->
    <div style="text-align: center; margin-bottom: 2mm;">
        @if ($thermalLogoData !== null)
            <img src="data:image/jpeg;base64,{{ $thermalLogoData }}" alt="{{ $document['supplier']['name'] }}" style="display: block; width: 48mm; max-width: 100%; height: auto; margin: 0 auto 1mm;">
        @else
            <div style="font-family: Arial, Helvetica, sans-serif; font-size: 21px; font-weight: 800; text-transform: uppercase; line-height: 1.15; overflow-wrap: anywhere;">{{ $document['supplier']['name'] }}</div>
        @endif
        @if (! empty($document['supplier']['address']))
            <div style="font-size: 12px; font-weight: bold; margin-top: 1px;">{{ $document['supplier']['address'] }}</div>
        @endif
        @if (! empty($document['supplier']['phone']))
            <div style="font-size: 12px; font-weight: bold;">Tel: {{ $document['supplier']['phone'] }}</div>
        @endif
        @if (! empty($document['supplier']['tin']) || ! empty($document['supplier']['vat_registration_number']))
            <div style="font-size: 9px; margin-top: 1px;">
                @if (! empty($document['supplier']['tin']))TIN: {{ $document['supplier']['tin'] }}@endif
                @if (! empty($document['supplier']['vat_registration_number'])) | VAT: {{ $document['supplier']['vat_registration_number'] }}@endif
            </div>
        @endif
        @if (! empty($layout['header_content']))
            <div style="font-size: 9px; font-style: italic; margin-top: 2px;">{{ $layout['header_content'] }}</div>
        @endif
    </div>

    <!-- Divider -->
    <div style="border-top: 1px dashed #000; margin: 2mm 0;"></div>

    <!-- Receipt Meta -->
    <div style="font-size: 13px; margin-bottom: 2mm;">
        <div style="display: flex; justify-content: space-between;">
            <span>{{ $document['number_label'] }}:</span>
            <span style="font-weight: bold; min-width: 0; text-align: right; overflow-wrap: anywhere;">{{ $document['invoice_number'] }}</span>
        </div>
        <div style="display: flex; justify-content: space-between;">
            <span>Date:</span>
            <span style="min-width: 0; text-align: right;">{{ $document['invoice_date_display'] ?? $document['invoice_date'] }}</span>
        </div>
        @if (! empty($document['purchaser']['name']))
            <div style="margin-top: 1px;">
                <span>Customer: {{ $document['purchaser']['name'] }}</span>
            </div>
        @endif
        @if (! empty($document['purchaser_reference_fields']))
            <div style="margin-top: 2px; border-top: 1px dotted #ccc; padding-top: 2px;">
                @foreach ($document['purchaser_reference_fields'] as $ref)
                    <div style="display: flex; justify-content: space-between; font-size: 13px; color: #111; font-weight: {{ str_contains(mb_strtolower((string) ($ref['label'] ?? '')), 'vehicle') ? 'bold' : 'normal' }};">
                        <span>{{ $ref['label'] }}:</span>
                        <span style="min-width: 0; text-align: right; overflow-wrap: anywhere;">{{ $ref['value'] }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>

    <!-- Divider -->
    <div style="border-top: 1px dashed #000; margin: 2mm 0;"></div>

    <!-- Items -->
    <table style="width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 13px;">
        <thead>
            <tr style="border-bottom: 1px solid #000;">
                <th style="text-align: left; width: 27%; padding: 2px 0; font-size: 13px;">Item</th>
                <th style="text-align: center; width: 14%; padding: 2px 0; font-size: 13px;">Qty</th>
                <th style="text-align: right; width: 28%; padding: 2px 0; font-size: 13px;">Price</th>
                <th style="text-align: right; width: 31%; padding: 2px 0; font-size: 13px;">Total</th>
            </tr>
        </thead>
        <tbody>
            @foreach (($document['lines'] ?? []) as $line)
                <tr>
                    <td colspan="4" style="padding-top: 2px; font-weight: bold;">
                        {{ $line['display_name'] ?? $line['description'] }}
                    </td>
                </tr>
                <tr style="border-bottom: 1px dotted #ccc;">
                    <td></td>
                    <td style="text-align: center; font-size: 13px;">{{ $line['quantity']['display'] }}</td>
                    <td style="text-align: right; font-size: 13px;">{{ $line['unit_price']['display'] }}</td>
                    <td style="text-align: right; font-weight: bold; font-size: 13px;">{{ $line['line_total']['display'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <!-- Divider -->
    <div style="border-top: 1px dashed #000; margin: 2mm 0;"></div>

    <!-- Totals -->
    <table style="width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 14px;">
        <tr>
            <td style="padding: 1px 0;">Subtotal:</td>
            <td style="text-align: right; padding: 1px 0;">{{ $document['amounts']['subtotal']['display'] }}</td>
        </tr>
        @if (bccomp((string) ($document['amounts']['discount_total']['raw'] ?? '0.000000'), '0', 6) !== 0)
            <tr>
                <td style="padding: 1px 0;">Discount:</td>
                <td style="text-align: right; padding: 1px 0;">-{{ $document['amounts']['discount_total']['display'] }}</td>
            </tr>
        @endif
        @if (($layout['settings']['show_tax_summary'] ?? $layout['settings']['show_tax_breakdown'] ?? true) && bccomp((string) ($document['amounts']['tax_total']['raw'] ?? '0.000000'), '0', 6) !== 0)
            <tr>
                <td style="padding: 1px 0;">{{ $document['amounts']['tax_total']['label'] }}:</td>
                <td style="text-align: right; padding: 1px 0;">{{ $document['amounts']['tax_total']['display'] }}</td>
            </tr>
        @endif
        <tr style="font-size: 16px; font-weight: bold; border-top: 1px solid #000;">
            <td style="padding: 2px 0;">TOTAL:</td>
            <td style="text-align: right; padding: 2px 0;">{{ $document['amounts']['grand_total']['display'] }}</td>
        </tr>
        @if (bccomp((string) ($document['amounts']['paid_total']['raw'] ?? '0.000000'), '0', 6) !== 0)
            <tr>
                <td style="padding: 1px 0;">Paid:</td>
                <td style="text-align: right; padding: 1px 0;">{{ $document['amounts']['paid_total']['display'] }}</td>
            </tr>
        @endif
        @if (bccomp((string) ($document['amounts']['balance_due']['raw'] ?? '0.000000'), '0', 6) !== 0)
            <tr style="font-weight: bold; color: #b91c1c;">
                <td style="padding: 1px 0;">Balance Due:</td>
                <td style="text-align: right; padding: 1px 0;">{{ $document['amounts']['balance_due']['display'] }}</td>
            </tr>
        @endif
    </table>

    @if ($layout['settings']['show_payment_details'] ?? $layout['settings']['show_payment_stub'] ?? true)
        <!-- Divider -->
        <div style="border-top: 1px dashed #000; margin: 2mm 0;"></div>

        <div style="font-size: 12px;">
            <div>Payment: {{ $document['resolved_payment_mode'] ?? 'Cash' }}</div>
            @if (! empty($layout['settings']['terms']) || ! empty($document['payment_terms']))
                <div>Terms: {{ ! empty($layout['settings']['terms']) ? $layout['settings']['terms'] : $document['payment_terms'] }}</div>
            @endif
        </div>
    @endif

    @if (($layout['settings']['show_notes'] ?? true) && (! empty($layout['settings']['notes']) || ! empty($document['notes'])))
        <div style="margin-top: 2mm; font-size: 9px; text-align: center; color: #333;">
            {{ ! empty($layout['settings']['notes']) ? $layout['settings']['notes'] : $document['notes'] }}
        </div>
    @endif

    <!-- Footer Policy -->
    <div style="text-align: center; margin-top: 3mm; font-size: 10px; line-height: 1.3;">
        @if (! empty($layout['footer_content']))
            <div>{{ $layout['footer_content'] }}</div>
        @else
            <div style="font-size: 12px; font-weight: bold; letter-spacing: 0.5px;">Thank you for your business!</div>
        @endif
    </div>

    @if ($layout['settings']['show_signatures'] ?? false)
        <div style="margin-top: 6mm; text-align: center; font-size: 9px;">
            <div style="border-top: 1px dotted #000; width: 60%; margin: 0 auto; padding-top: 1mm;">
                Customer Signature
            </div>
        </div>
    @endif

    <div style="text-align: center; margin-top: 3mm; font-size: 11px; font-weight: bold; color: #000; line-height: 1.4; overflow-wrap: anywhere;">
        <div>Printed: {{ $print_context['printed_at_short'] ?? now()->format('d/m/y H:i') }}</div>
        @if (! empty($print_context['printed_by']))
            <div>
                By: {{ $print_context['printed_by'] }}
                @if (! empty($print_context['copy_type']))
                    | {{ $print_context['copy_type'] }}
                @endif
            </div>
        @endif
        @if (empty($print_context['printed_by']) && ! empty($print_context['copy_type']))
            <div>{{ $print_context['copy_type'] }}</div>
        @endif
    </div>
</div>
