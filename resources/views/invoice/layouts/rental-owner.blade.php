{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
@include('invoice.partials.rental-financial-document', [
    'documentTitle' => in_array($document['kind'], ['credit_note', 'debit_note'], true)
        ? 'Vehicle Owner '.$document['title'] : 'Vehicle Owner Bill',
    'partyLabels' => ['supplier' => 'Vehicle owner', 'purchaser' => 'Payable by'],
    'numberLabel' => in_array($document['kind'], ['credit_note', 'debit_note'], true) ? $document['number_label'] : 'Bill number',
    'chargeHeading' => 'Owner charges and services',
    'adjustmentHeading' => 'Owner deductions, withholding and bill adjustments',
    'paymentHeading' => 'Disbursements to owner',
    'balanceLabel' => 'Amount payable to owner',
    'totalLabel' => $document['kind'] === 'credit_note' ? 'Credit note total' : 'Net bill total',
    'theme' => 'owner',
])
