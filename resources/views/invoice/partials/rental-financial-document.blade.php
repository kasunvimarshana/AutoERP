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
                @if ($document['kind'] === 'tax_invoice')<div>Tax Invoice</div>@endif
                <div>{{ $document['number_label'] }} {{ $document['invoice_number'] }}</div>
            </td>
            <td class="rental-status">
                <strong>{{ $document['status'] }}</strong>
                <div>Issued {{ $document['invoice_date_display'] }}</div>
                @if ($document['due_date'])<div>Due {{ $document['due_date'] }}</div>@endif
                @if ($document['currency']['code'])<div>Currency {{ $document['currency']['code'] }}</div>@endif
            </td>
        </tr>
    </table>

    <table class="rental-parties">
        <tr>
            @foreach (['supplier' => $supplierLabel, 'purchaser' => $purchaserLabel] as $role => $partyLabel)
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

    <div class="rental-references">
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
        $showCharge = collect($document['lines'])->contains(fn ($line) => ! $zeroMoney($line['charge_amount']));
        $showTax = collect($document['lines'])->contains(fn ($line) => ! $zeroMoney($line['tax_amount']));
        $columns = 4 + (int) $showDiscount + (int) $showCharge + (int) $showTax;
    @endphp
    <h2 class="rental-section">{{ $document['kind'] === 'credit_note' ? 'Itemized credits' : 'Itemized charges' }}</h2>
    <table class="rental-ledger rental-lines">
        <thead>
            <tr>
                <th scope="col">Description</th>
                <th scope="col" class="number">Qty</th>
                <th scope="col" class="number">Unit rate</th>
                @if ($showDiscount)<th scope="col" class="number">Discount</th>@endif
                @if ($showCharge)<th scope="col" class="number">Other charge</th>@endif
                @if ($showTax)<th scope="col" class="number">{{ $document['tax_label'] }}</th>@endif
                <th scope="col" class="number">Line total</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($document['lines'] as $line)
                <tr>
                    <td>
                        {{ $line['description'] }}
                        @if ($line['formula'])<div class="rental-note">{{ $line['formula'] }}</div>@endif
                        @if ($line['original_amount'])<div class="rental-note">Calculated amount before override {{ $line['original_amount']['display'] }}</div>@endif
                    </td>
                    <td class="number">{{ $line['quantity']['exact_display'] }} {{ $line['uom'] }}</td>
                    <td class="number">{{ $line['unit_price']['display'] }}</td>
                    @if ($showDiscount)<td class="number">{{ $zeroMoney($line['discount_amount']) ? '—' : $line['discount_amount']['display'] }}</td>@endif
                    @if ($showCharge)<td class="number">{{ $zeroMoney($line['charge_amount']) ? '—' : $line['charge_amount']['display'] }}</td>@endif
                    @if ($showTax)<td class="number">{{ $zeroMoney($line['tax_amount']) ? '—' : $line['tax_amount']['display'] }}</td>@endif
                    <td class="number">{{ $line['line_total']['display'] }}</td>
                </tr>
                @foreach ($line['line_deductions'] as $deduction)
                    <tr>
                        <td colspan="{{ $columns }}" class="rental-note">Included in line {{ $line['line_number'] }} discount · {{ $deduction['label'] }} ({{ $deduction['amount']['display'] }})</td>
                    </tr>
                @endforeach
            @endforeach
        </tbody>
    </table>

    @if ($financial_detail['adjustments'])
        <h2 class="rental-section">Document adjustments</h2>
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
    @endif

    @if ($financial_detail['payments'])
        <h2 class="rental-section">{{ $paymentHeading }}</h2>
        <table class="rental-ledger">
            <thead><tr><th scope="col">Payment reference</th><th scope="col">Applied on</th><th scope="col">Method</th><th scope="col" class="number">Applied amount</th></tr></thead>
            <tbody>
                @foreach ($financial_detail['payments'] as $payment)
                    <tr><td>{{ $payment['number'] }}</td><td>{{ $payment['date'] }}</td><td>{{ $payment['method'] }}</td><td class="number">{{ $payment['amount']['display'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($financial_detail['credits'])
        <h2 class="rental-section">Applied credits</h2>
        <table class="rental-ledger">
            <thead><tr><th scope="col">Credit reference</th><th scope="col" class="number">Applied amount</th></tr></thead>
            <tbody>
                @foreach ($financial_detail['credits'] as $credit)
                    <tr><td>{{ $credit['label'] }}</td><td class="number">{{ $credit['amount']['display'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <table class="rental-summary">
        <tbody>
            <tr><th scope="row">Charges before line discounts and tax</th><td class="number">{{ $amounts['subtotal']['display'] }}</td></tr>
            @unless ($zeroMoney($amounts['line_discount_total']))
                <tr><th scope="row">Less line discounts</th><td class="number">{{ $amounts['line_discount_total']['display'] }}</td></tr>
            @endunless
            <tr><th scope="row">Net line total</th><td class="number">{{ $financial_detail['line_total']['display'] }}</td></tr>
            @unless ($zeroMoney($amounts['tax_total']))
                <tr><th scope="row">{{ $document['tax_label'] }} included in document total</th><td class="number">{{ $amounts['tax_total']['display'] }}</td></tr>
            @endunless
            <tr class="rental-total"><th scope="row">{{ $totalLabel }}</th><td class="number">{{ $amounts['grand_total']['display'] }}</td></tr>
            @unless ($zeroMoney($amounts['paid_total']))
                <tr><th scope="row">Payments applied</th><td class="number">{{ $amounts['paid_total']['display'] }}</td></tr>
            @endunless
            @unless ($zeroMoney($amounts['credit_total']))
                <tr><th scope="row">Credits applied</th><td class="number">{{ $amounts['credit_total']['display'] }}</td></tr>
            @endunless
            @if ($document['kind'] === 'credit_note')
                <tr class="rental-balance"><th scope="row">Credit remaining</th><td class="number">{{ $amounts['balance_due']['display'] }}</td></tr>
            @else
                <tr class="rental-balance"><th scope="row">{{ $financial_detail['is_payable'] ? $balanceLabel : 'Recorded balance' }}</th><td class="number">{{ $amounts['balance_due']['display'] }}</td></tr>
            @endif
        </tbody>
    </table>

    @if ($document['payment_terms'] || $document['payment_mode'])
        <div class="rental-references">
            @if ($document['payment_terms'])<div><strong>Payment terms</strong> {{ $document['payment_terms'] }}</div>@endif
            @if ($document['payment_mode'])<div><strong>Payment instructions</strong> {{ $document['payment_mode'] }}</div>@endif
        </div>
    @endif
</article>
