/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

export const rentalBalanceLabels = {
    unposted: 'Awaiting posting',
    cancelled: 'Closed',
    unpaid: 'Unpaid',
    partially_paid: 'Partially settled',
    paid: 'Settled',
    overdue: 'Overdue',
    overpaid: 'Overpaid',
    credit_available: 'Credit available',
    credit_partially_applied: 'Credit partially applied',
    credit_applied: 'Credit applied',
} as const;

export type RentalDocumentBalanceStatus = keyof typeof rentalBalanceLabels;

export const rentalBalanceStatusOptions = Object.entries(rentalBalanceLabels)
    .map(([value, label]) => ({ value, label }));

export const rentalDocumentStatusOptions = [
    { value: 'draft', label: 'Draft' },
    { value: 'approved', label: 'Approved' },
    { value: 'posted', label: 'Posted' },
    { value: 'partially_paid', label: 'Partially settled' },
    { value: 'paid', label: 'Settled' },
    { value: 'cancelled', label: 'Cancelled' },
    { value: 'void', label: 'Void' },
    { value: 'reversed', label: 'Reversed' },
];
