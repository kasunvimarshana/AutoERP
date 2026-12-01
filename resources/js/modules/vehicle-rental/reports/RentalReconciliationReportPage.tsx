/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { Select } from '@/shared/components/Select';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { fetchRentalReconciliationReport, type RentalReconciliationReportParams } from '../rentalReportsApi';
import { FinancialReportPage } from './FinancialReportPage';

export default function RentalReconciliationReportPage() {
    const today = businessDateInputValue();
    const initial: RentalReconciliationReportParams = { start_date: today.slice(0, 8) + '01', end_date: today };

    return <FinancialReportPage endpoint="reconciliation" title="Rental Document Reconciliation"
        initialFilters={initial} fetchReport={fetchRentalReconciliationReport}
        dateLabels={['Invoice date from', 'Invoice date through']}
        renderFilters={(filters, update) => <>
            <Select label="Document side" value={filters.direction ?? ''} placeholder={null}
                options={[{ value: '', label: 'Both sides' }, { value: 'outbound', label: 'Customer receivables' }, { value: 'inbound', label: 'Owner payables' }]}
                onChange={event => update(current => ({ ...current, direction: (event.target.value || undefined) as RentalReconciliationReportParams['direction'] }))} />
            <Select label="Reconciling result" value={filters.exceptions_only ?? ''} placeholder={null}
                options={[{ value: '', label: 'All documents' }, { value: '1', label: 'Exceptions only' }]}
                onChange={event => update(current => ({ ...current, exceptions_only: event.target.value === '1' ? 1 : undefined }))} />
        </>}
    />;
}
