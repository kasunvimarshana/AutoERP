{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
@include('invoice.partials.rental-financial-document', [
    'documentTitle' => in_array($document['kind'], ['credit_note', 'debit_note'], true)
        ? 'Customer Rental '.$document['title'] : 'Customer Rental Invoice',
    'supplierLabel' => 'Rental provider',
    'purchaserLabel' => 'Bill to customer',
    'adjustmentHeading' => 'Allowances and invoice adjustments',
    'paymentHeading' => 'Payments received',
    'balanceLabel' => 'Amount due from customer',
    'totalLabel' => $document['kind'] === 'credit_note' ? 'Credit note total' : 'Invoice total',
    'theme' => 'customer',
])
