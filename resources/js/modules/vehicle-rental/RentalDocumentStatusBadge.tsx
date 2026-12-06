/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { StatusBadge } from '@/shared/components/StatusBadge';
import { rentalBalanceLabels, type RentalDocumentBalanceStatus } from './rentalDocumentStatuses';

export function RentalDocumentStatusBadge({ status, balance_status, balance_status_label }: {
    status: string;
    balance_status: RentalDocumentBalanceStatus;
    balance_status_label?: string;
}) {
    if (balance_status === 'unposted' || balance_status === 'cancelled') {
        return <StatusBadge status={status} />;
    }

    const tone = balance_status === 'credit_available' ? 'available' : balance_status === 'credit_applied' ? 'settled' : balance_status;
    return <StatusBadge status={tone} label={balance_status_label ?? rentalBalanceLabels[balance_status]} />;
}
