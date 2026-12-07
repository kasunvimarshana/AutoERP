{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
<article class="rental-document rental-document--{{ $theme }}">
    <table class="rental-heading">
        <tr>
            <td>
                <h1>{{ $documentTitle }}</h1>
                <div class="rental-document-number">{{ $numberLabel }} {{ $document['invoice_number'] }}</div>
                @if ($document['kind'] === 'tax_invoice')<div class="rental-note">Tax invoice</div>@endif
            </td>
            <td class="rental-status">
                <strong>{{ $document['kind'] === 'credit_note' ? match ($document['status_value']) {
                    'paid' => 'Fully applied',
                    'partially_paid' => 'Partially applied',
                    default => $document['status'],
                } : $document['status'] }}</strong>
                <div>{{ $financial_detail['is_unposted'] ? 'Document date' : 'Issued' }} {{ $document['invoice_date_display'] }}</div>
                @if ($document['due_date'])<div>Due {{ $document['due_date_display'] }}</div>@endif
                @if ($document['currency']['code'])<div>Currency {{ $document['currency']['code'] }}</div>@endif
            </td>
        </tr>
    </table>

    @if ($financial_detail['is_unposted'])
        <p class="rental-lifecycle">Awaiting posting. Payment balance is provisional.</p>
    @elseif ($financial_detail['is_inactive'])
        <p class="rental-lifecycle">This document is closed and has no collectible or payable balance.</p>
    @endif

    <table class="rental-parties">
        <tr>
            @foreach ($partyLabels as $role => $partyLabel)
                @php
                    $party = $document[$role];
                @endphp
                <td>
                    <h2>{{ $partyLabel }}</h2>
                    <div><strong>{{ $party['name'] }}</strong></div>
                    @if ($party['address'])<div>{{ $party['address'] }}</div>@endif
                    @if ($party['phone'])<div>{{ $party['phone'] }}</div>@endif
                    @if ($party['email'])<div>{{ $party['email'] }}</div>@endif
                    @if ($party['tin'])<div>TIN {{ $party['tin'] }}</div>@endif
                    @if ($party['vat_registration_number'])<div>VAT registration {{ $party['vat_registration_number'] }}</div>@endif
                    @if ($party['svat_registration_number'])<div>SVAT registration {{ $party['svat_registration_number'] }}</div>@endif
                </td>
            @endforeach
        </tr>
    </table>

    <div class="rental-references rental-context">
        @if ($document['supply_period_start'] || $document['supply_period_end'])
            <div><strong>Rental period</strong> {{ $document['supply_period_start'] }} – {{ $document['supply_period_end'] }}</div>
        @elseif ($document['supply_date'])
            <div><strong>Supply date</strong> {{ $document['supply_date'] }}</div>
        @endif
        @if ($document['place_of_supply'])<div><strong>Place of supply</strong> {{ $document['place_of_supply'] }}</div>@endif
        @foreach ($financial_detail['references'] as $reference)
            <div><strong>{{ $reference['label'] }}</strong> {{ $reference['value'] }}</div>
        @endforeach
        @if ($financial_detail['source_numbers'])
            <div><strong>Source references</strong> {{ implode(', ', $financial_detail['source_numbers']) }}</div>
        @endif
    </div>

    @php
        $showDiscount = collect($document['lines'])->contains(fn ($line) => ! $zeroMoney($line['discount_amount']));
        $hasOffsets = collect($document['lines'])->pluck('line_deductions')->collapse()->contains('offset', true);
        $showCharge = collect($document['lines'])->contains(fn ($line) => ! $zeroMoney($line['charge_amount']));
        $showTax = collect($document['lines'])->contains(fn ($line) => ! $zeroMoney($line['tax_amount']));
        $pricesIncludeTax = ! $zeroMoney($financial_detail['totals']['included_tax']);
    @endphp
    <h2 class="rental-section">{{ $document['kind'] === 'credit_note' ? 'Itemized credits' : $chargeHeading }}</h2>
    @if ($pricesIncludeTax)
        <p class="rental-note">Tax shown as included is already part of the unit rate.</p>
    @endif
    <table class="rental-ledger rental-lines {{ $showTax ? 'rental-lines--tax' : '' }}">
        <thead>
            <tr>
                <th scope="col">Description</th>
                <th scope="col" class="number">Quantity</th>
                <th scope="col" class="number">Unit rate</th>
                @if ($showDiscount)<th scope="col" class="number">{{ $hasOffsets ? 'Offset' : 'Discount' }}</th>@endif
                @if ($showCharge)<th scope="col" class="number">Other charge</th>@endif
                @if ($showTax)<th scope="col" class="number">{{ $document['tax_label'] }}</th>@endif
                <th scope="col" class="number">Line total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($document['lines'] as $line)
                <tr>
                    <td>
                        <span class="rental-line-index">{{ $line['line_number'] }}.</span>{{ $line['description'] }}
                        @if ($line['formula'])<div class="rental-note">{{ $line['formula'] }}</div>@endif
                        @if ($line['original_amount'])
                            <div class="rental-note">Calculated amount before override {{ $line['original_amount']['display'] }}</div>
                        @endif
                        @if ($line['override_reason'])<div class="rental-note">Change reason {{ $line['override_reason'] }}</div>@endif
                        @foreach ($line['line_deductions'] as $deduction)
                            <div class="rental-note">
                                {{ $deduction['offset'] ? 'Offset by charge' : 'Included in line discount' }} · {{ $deduction['label'] }} ({{ $deduction['amount']['display'] }})
                                @if ($deduction['reason']) · {{ $deduction['reason'] }}@endif
                            </div>
                        @endforeach
                    </td>
                    <td class="number">{{ $line['quantity']['exact_display'] }} {{ $line['quantity']['exact_display'] === '1' ? match ($line['uom']) {
                        'days' => 'day',
                        'hours' => 'hour',
                        'minutes' => 'minute',
                        'nights' => 'night',
                        default => $line['uom'],
                    } : $line['uom'] }}</td>
                    <td class="number">{{ $line['unit_price']['display'] }}</td>
                    @if ($showDiscount)<td class="number">{{ $zeroMoney($line['discount_amount']) ? '—' : $line['discount_amount']['display'] }}</td>@endif
                    @if ($showCharge)<td class="number">{{ $zeroMoney($line['charge_amount']) ? '—' : $line['charge_amount']['display'] }}</td>@endif
                    @if ($showTax)
                        <td class="number">
                            {{ $zeroMoney($line['tax_amount']) ? '—' : $line['tax_amount']['display'] }}
                            @unless ($zeroMoney($line['included_tax']))
                                <div class="rental-note">Included {{ $line['included_tax']['display'] }}</div>
                            @endunless
                            @foreach ($line['tax_components'] as $tax)
                                <div class="rental-note">
                                    {{ $tax['label'] }}@unless ($tax['fixed']) {{ $tax['rate'] }}%@endunless
                                    · {{ $tax['amount']['display'] }}{{ $tax['included'] ? ' included' : '' }}
                                </div>
                            @endforeach
                        </td>
                    @endif
                    <td class="number">{{ $line['line_total']['display'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($financial_detail['adjustments'])
        <div @class(['rental-settlement' => count($financial_detail['adjustments']) <= 4])>
        <h2 class="rental-section">{{ $adjustmentHeading }}</h2>
        <table class="rental-ledger">
            <thead><tr><th scope="col">Adjustment</th><th scope="col">Type</th><th scope="col" class="number">Amount</th></tr></thead>
            <tbody>
                @foreach ($financial_detail['adjustments'] as $adjustment)
                    <tr>
                        <td>
                            {{ $adjustment['label'] }}
                            @if ($adjustment['description'])<div class="rental-note">{{ $adjustment['description'] }}</div>@endif
                        </td>
                        <td>{{ $adjustment['type'] }}</td>
                        <td class="number">{{ $adjustment['amount']['display'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @endif

    @if ($financial_detail['payments'])
        <div @class(['rental-settlement' => count($financial_detail['payments']) + count($financial_detail['credits']) <= 4])>
        <h2 class="rental-section">{{ $paymentHeading }}{{ $financial_detail['credits'] ? ' and credits applied' : '' }}</h2>
        <table class="rental-ledger rental-payments">
            <thead><tr><th scope="col">{{ $financial_detail['credits'] ? 'Payment or credit reference' : 'Payment reference' }}</th><th scope="col">Applied on</th><th scope="col">Method</th><th scope="col" class="number">Applied amount</th></tr></thead>
            <tbody>
                @foreach ($financial_detail['payments'] as $payment)
                    <tr>
                        <td>{{ $payment['number'] }}@if (!empty($payment['description']))<div class="rental-note">{{ $payment['description'] }}</div>@endif</td>
                        <td>{{ $payment['date'] }}</td><td>{{ $payment['method'] }}</td><td class="number">{{ $payment['amount']['display'] }}</td>
                    </tr>
                @endforeach
                @foreach ($financial_detail['credits'] as $credit)
                    <tr><td>{{ $credit['label'] }}</td><td>—</td><td>Credit</td><td class="number">{{ $credit['amount']['display'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @elseif ($financial_detail['credits'])
        <h2 class="rental-section">{{ $document['kind'] === 'credit_note' ? 'Credit applied to documents' : 'Applied credits' }}</h2>
        <table class="rental-ledger">
            <thead><tr><th scope="col">Document reference</th><th scope="col" class="number">Applied amount</th></tr></thead>
            <tbody>
                @foreach ($financial_detail['credits'] as $credit)
                    <tr><td>{{ $credit['label'] }}</td><td class="number">{{ $credit['amount']['display'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="rental-summary">
        <tbody>
            <tr><th scope="row">{{ $hasOffsets ? 'Original allowances before offsets' : ($pricesIncludeTax ? 'Charges at stated rates before allowances' : 'Charges before line allowances and tax') }}</th><td class="number">{{ $financial_detail['totals']['price_subtotal']['display'] }}</td></tr>
            @foreach ([
                'line_discounts' => $hasOffsets ? 'Charges offset against credit' : 'Line allowances',
                'line_charges' => 'Additional line charges',
                'included_tax' => 'Tax already included in prices',
                'recorded_line_difference' => 'Recorded line variance',
            ] as $key => $label)
                @unless ($zeroMoney($financial_detail['totals'][$key]))
                    <tr><th scope="row">{{ $label }}</th><td class="number">{{ $financial_detail['totals'][$key]['display'] }}</td></tr>
                @endunless
            @endforeach
            @if ((!$zeroMoney($financial_detail['totals']['document_adjustments_before_tax'])
                || !$zeroMoney($financial_detail['totals']['ordinary_tax']))
                && $financial_detail['totals']['lines_before_tax']['raw'] !== $financial_detail['totals']['price_subtotal']['raw'])
                <tr><th scope="row">Line subtotal before tax</th><td class="number">{{ $financial_detail['totals']['lines_before_tax']['display'] }}</td></tr>
            @endif
            @unless ($zeroMoney($financial_detail['totals']['document_adjustments_before_tax']))
                <tr><th scope="row">Net document adjustments before tax</th><td class="number">{{ $financial_detail['totals']['document_adjustments_before_tax']['display'] }}</td></tr>
                <tr><th scope="row">Net amount before tax</th><td class="number">{{ $financial_detail['totals']['net_before_tax']['display'] }}</td></tr>
            @endunless
            @unless ($zeroMoney($financial_detail['totals']['ordinary_tax']))
                <tr><th scope="row">{{ $document['tax_label'] }}</th><td class="number">{{ $financial_detail['totals']['ordinary_tax']['display'] }}</td></tr>
            @endunless
            @foreach (['withholding' => 'Withholding deducted', 'recorded_total_difference' => 'Recorded total variance'] as $key => $label)
                @unless ($zeroMoney($financial_detail['totals'][$key]))
                    <tr><th scope="row">{{ $label }}</th><td class="number">{{ $financial_detail['totals'][$key]['display'] }}</td></tr>
                @endunless
            @endforeach
            <tr class="rental-total"><th scope="row">{{ $totalLabel }}</th><td class="number">{{ $amounts['grand_total']['display'] }}</td></tr>
            @unless ($zeroMoney($amounts['paid_total']))
                <tr><th scope="row">Less payments applied</th><td class="number">{{ $amounts['paid_total']['display'] }}</td></tr>
            @endunless
            @unless ($zeroMoney($amounts['credit_total']))
                <tr><th scope="row">{{ $document['kind'] === 'credit_note' ? 'Less credit used' : 'Less credits applied' }}</th><td class="number">{{ $amounts['credit_total']['display'] }}</td></tr>
            @endunless
            @php
                $currentBalanceLabel = match (true) {
                    $financial_detail['is_inactive'] => 'Closed balance',
                    $financial_detail['is_unposted'] => 'Balance after posting',
                    $document['kind'] === 'credit_note' => 'Credit remaining',
                    str_starts_with($amounts['balance_due']['raw'], '-') => 'Overpayment balance',
                    default => $balanceLabel,
                };
            @endphp
            <tr class="rental-balance"><th scope="row">{{ $currentBalanceLabel }}</th><td class="number">{{ $amounts['balance_due']['display'] }}</td></tr>
        </tbody>
    </table>

    @if ($document['payment_terms'] || $document['payment_mode'])
        <div class="rental-references">
            @if ($document['payment_terms'])<div><strong>Payment terms</strong> {{ $document['payment_terms'] }}</div>@endif
            @if ($document['payment_mode'])<div><strong>Payment instructions</strong> {{ $document['payment_mode'] }}</div>@endif
        </div>
    @endif
</article>
