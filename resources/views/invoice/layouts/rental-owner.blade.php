{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
@include('invoice.partials.rental-financial-document', [
    'documentTitle' => in_array($document['kind'], ['credit_note', 'debit_note'], true)
        ? 'Vehicle Owner '.$document['title'] : 'Vehicle Owner Bill',
    'supplierLabel' => 'Vehicle owner',
    'purchaserLabel' => 'Payable by',
    'adjustmentHeading' => 'Owner deductions, withholding and bill adjustments',
    'paymentHeading' => 'Disbursements to owner',
    'balanceLabel' => 'Amount payable to owner',
    'totalLabel' => $document['kind'] === 'credit_note' ? 'Credit note total' : 'Net bill total',
    'theme' => 'owner',
])
