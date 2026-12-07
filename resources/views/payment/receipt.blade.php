{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $document_title }} - {{ $payment_number }}</title>
    <style>
        * { box-sizing: border-box; }
        @page {
            size: A4 portrait;
            margin: 10mm 12mm 10mm 12mm;
        }
        html, body {
            background: #fff;
            color: #0f172a;
            font-family: "DejaVu Sans", Arial, Helvetica, sans-serif;
            font-size: 11px;
            line-height: 1.4;
        }
        body { margin: 0; padding: 0; }
        .receipt-container {
            width: 100%;
            max-width: 820px;
            margin: 0 auto;
            padding: 20px;
        }
        .mode-pdf .receipt-container {
            max-width: none;
            padding: 0;
        }
        .screen-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 16px;
            margin-bottom: 20px;
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
        }
        .screen-toolbar .title {
            font-weight: 700;
            font-size: 13px;
            color: #0f172a;
        }
        .screen-toolbar .actions {
            display: flex;
            gap: 8px;
        }
        .screen-toolbar button, .screen-toolbar a {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: #fff;
            color: #0f172a;
            border: 1px solid #cbd5e1;
            border-radius: 6px;
            padding: 6px 12px;
            font-size: 11px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .screen-toolbar button.primary {
            background: #2563eb;
            color: #fff;
            border-color: #2563eb;
        }
        .header-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 20px;
            border-bottom: 2px solid #0f172a;
            padding-bottom: 12px;
        }
        .header-table td {
            vertical-align: top;
        }
        .company-name {
            font-size: 20px;
            font-weight: 700;
            color: #0f172a;
            letter-spacing: -0.02em;
        }
        .doc-title {
            font-size: 16px;
            font-weight: 700;
            text-align: right;
            color: {{ $is_inbound ? '#059669' : '#2563eb' }};
            letter-spacing: 0.05em;
        }
        .doc-meta {
            text-align: right;
            font-size: 11px;
            color: #475569;
            margin-top: 4px;
        }
        .party-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 6px;
            padding: 12px 14px;
            margin-bottom: 16px;
        }
        .party-box table {
            width: 100%;
            border-collapse: collapse;
        }
        .party-box td {
            vertical-align: top;
            font-size: 11px;
        }
        .label {
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            color: #64748b;
            letter-spacing: 0.05em;
            margin-bottom: 2px;
        }
        .value {
            font-size: 12px;
            font-weight: 600;
            color: #0f172a;
        }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            margin-bottom: 16px;
        }
        .data-table th {
            background: #f1f5f9;
            color: #475569;
            font-size: 9px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            padding: 7px 10px;
            border-top: 1px solid #cbd5e1;
            border-bottom: 1px solid #cbd5e1;
            text-align: left;
        }
        .data-table td {
            padding: 8px 10px;
            border-bottom: 1px solid #f1f5f9;
            font-size: 11px;
            overflow-wrap: anywhere;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .summary-box {
            margin-top: 10px;
            margin-bottom: 16px;
        }
        .summary-table {
            width: 100%;
            max-width: 320px;
            margin-left: auto;
            border-collapse: collapse;
        }
        .mode-pdf .summary-table { width: 240pt; }
        .summary-table td {
            padding: 6px 10px;
            font-size: 11px;
        }
        .summary-table tr.total-row td {
            border-top: 2px solid #0f172a;
            border-bottom: 2px solid #0f172a;
            font-size: 14px;
            font-weight: 700;
        }
        .words-box {
            background: #f8fafc;
            border-left: 3px solid #2563eb;
            padding: 8px 12px;
            margin-bottom: 20px;
            font-size: 11px;
        }
        .signatures-table {
            width: 100%;
            margin-top: 40px;
            border-collapse: collapse;
        }
        .signatures-table td {
            width: 50%;
            text-align: center;
            vertical-align: bottom;
            padding: 0 30px;
        }
        .sign-line {
            border-top: 1px dashed #64748b;
            padding-top: 6px;
            font-size: 10px;
            font-weight: 600;
            color: #475569;
        }
        @media print {
            .screen-toolbar { display: none !important; }
            body { background: #fff !important; }
            .receipt-container { padding: 0; width: 100%; max-width: 100%; }
            .data-table tr, .summary-box, .words-box, .signatures-table { page-break-inside: avoid; break-inside: avoid; }
        }
    </style>
</head>
<body class="mode-{{ $mode ?? 'html' }}">

<div class="receipt-container">
    @if(($mode ?? 'html') === 'html')
    <div class="screen-toolbar">
        <div>
            <div class="title">{{ $document_title }} · {{ $payment_number }}</div>
            <div style="font-size: 11px; color: #64748b; margin-top: 2px;">
                {{ ucfirst(str_replace('_', ' ', $is_posted ? $posting_status : $status)) }} · {{ $payment_date }}
            </div>
        </div>
        <div class="actions">
            <button type="button" class="primary" onclick="window.print()">
                Print {{ $is_posted ? ($is_inbound ? 'receipt' : 'voucher') : 'payment record' }}
            </button>
            <button type="button" onclick="window.close()">
                Close
            </button>
        </div>
    </div>
    @endif

    <table class="header-table">
        <tr>
            <td>
                <div class="company-name">{{ $issuer_name }}</div>
                @if($issuer_unit)
                    <div style="font-size: 11px; color: #475569; margin-top: 3px;">{{ $issuer_unit }}</div>
                @endif
                @if($agreement_reference)
                <div style="font-size: 11px; font-weight: 600; color: #2563eb; margin-top: 4px;">
                    Agreement {{ count($agreement_references ?? []) > 1 ? 'References' : 'Ref' }}: {{ $agreement_reference }}
                </div>
                @endif
            </td>
            <td>
                <div class="doc-title">{{ $document_title }}</div>
                <div class="doc-meta">
                    <strong>Payment #:</strong> {{ $payment_number }}<br>
                    <strong>Payment date:</strong> {{ $payment_date }}<br>
                    <strong>Status:</strong> {{ ucfirst(str_replace('_', ' ', $is_posted ? $posting_status : $status)) }}
                    @if($original_payment_number)
                        <br><strong>Original payment:</strong> {{ $original_payment_number }}
                    @endif
                </div>
            </td>
        </tr>
    </table>

    <div class="party-box">
        <table>
            <tr>
                <td style="width: 55%;">
                    <div class="label">{{ $party_role }}</div>
                    <div class="value">{{ $party['name'] }}</div>
                    @if(!empty($party['code']))
                    <div style="color: #64748b; font-size: 10px;">Account Code: {{ $party['code'] }}</div>
                    @endif
                    @if(!empty($party['phone']))
                    <div style="color: #64748b; font-size: 10px;">Phone: {{ $party['phone'] }}</div>
                    @endif
                </td>
                <td style="width: 45%;">
                    @if($reference_number)
                    <div class="label">Transaction Reference</div>
                    <div class="value" style="font-size: 11px;">{{ $reference_number }}</div>
                    @endif
                    @if($notes)
                    <div class="label" style="margin-top: 4px;">Notes</div>
                    <div style="color: #475569; font-size: 10px;">{{ $notes }}</div>
                    @endif
                </td>
            </tr>
        </table>
    </div>

    <!-- Payment Methods Breakdown -->
    <div style="font-size: 11px; font-weight: 700; color: #0f172a; margin-top: 14px;">
        PAYMENT METHOD DETAILS
    </div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Method</th>
                <th>Details / Reference</th>
                <th class="text-right">Amount ({{ $currency['code'] }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lines as $line)
            <tr>
                <td style="font-weight: 600;">{{ $line['method_name'] }}</td>
                <td style="color: #475569;">{{ $line['details'] ?: '—' }}</td>
                <td class="text-right" style="font-weight: 700;">{{ $line['display_amount'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <!-- Invoices Settled Breakdown -->
    @if(count($allocations) > 0)
    <div style="font-size: 11px; font-weight: 700; color: #0f172a; margin-top: 16px;">
        ALLOCATION TO INVOICES & BILLS
    </div>
    <table class="data-table">
        <thead>
            <tr>
                <th>Invoice / Bill</th>
                <th>Allocation Date</th>
                <th class="text-right">Invoice Total</th>
                <th class="text-right">Balance Before</th>
                <th class="text-right">Paid Amount</th>
                <th class="text-right">Remaining Balance</th>
            </tr>
        </thead>
        <tbody>
            @foreach($allocations as $alloc)
            <tr>
                <td>
                    <div style="font-weight: 700; color: #2563eb;">{{ $alloc['invoice_number'] }}</div>
                    @if($alloc['agreement_reference'])
                        <div style="color: #475569;">{{ $alloc['agreement_reference'] }}</div>
                    @endif
                </td>
                <td>{{ $alloc['allocation_date'] }}</td>
                <td class="text-right">{{ $alloc['display_invoice_total'] }}</td>
                <td class="text-right">{{ $alloc['display_balance_before'] }}</td>
                <td class="text-right" style="font-weight: 700; color: #059669;">{{ $alloc['display_allocated_amount'] }}</td>
                <td class="text-right" style="font-weight: 600;">{{ $alloc['display_balance_after'] }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <!-- Totals Summary Table -->
    <div class="summary-box">
        <table class="summary-table">
            @if($is_posted)
            <tr>
                <td class="text-right" style="color: #64748b;">Total Amount Settled:</td>
                <td class="text-right" style="font-weight: 600;">{{ $currency['symbol'] }} {{ $display_allocated_amount }}</td>
            </tr>
            @if($has_unapplied_amount)
            <tr>
                <td class="text-right" style="color: #059669; font-weight: 600;">Advance / Unapplied Surplus:</td>
                <td class="text-right" style="color: #059669; font-weight: 700;">{{ $currency['symbol'] }} {{ $display_unapplied_amount }}</td>
            </tr>
            @endif
            @if($has_refunded_amount)
            <tr>
                <td class="text-right" style="color: #64748b;">Amount Refunded:</td>
                <td class="text-right" style="font-weight: 600;">{{ $currency['symbol'] }} {{ $display_refunded_amount }}</td>
            </tr>
            @endif
            @endif
            <tr class="total-row">
                <td class="text-right">Total Payment:</td>
                <td class="text-right" style="color: {{ $is_inbound ? '#059669' : '#2563eb' }};">{{ $currency['symbol'] }} {{ $display_total_amount }}</td>
            </tr>
        </table>
    </div>

    @if(!empty($amount_in_words))
    <div class="words-box">
        <strong>Amount in Words:</strong> {{ $amount_in_words }}
    </div>
    @endif

    @if($is_posted)
    <table class="signatures-table">
        <tr>
            <td>
                <div class="sign-line">{{ $is_inbound ? 'Customer / Payer Signature' : 'Authorized By' }}</div>
            </td>
            <td>
                <div class="sign-line">{{ $is_inbound ? 'Cashier / Authorized Signature' : 'Payee / Owner Signature' }}</div>
            </td>
        </tr>
    </table>
    @endif
</div>

</body>
</html>
