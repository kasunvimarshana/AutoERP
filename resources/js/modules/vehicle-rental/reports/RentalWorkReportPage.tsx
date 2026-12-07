/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useCallback } from 'react';
import { Navigate, useParams } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { Select } from '@/shared/components/Select';
import { businessDateInputValue, shiftBusinessDate } from '@/shared/utils/businessDate';
import { fetchRentalWorkReport, type RentalWorkReportParams } from '../rentalReportsApi';
import { FinancialReportPage } from './FinancialReportPage';
import { canViewWorkReport, rentalWorkReports } from './rentalWorkReports';

type ReportKey = keyof typeof rentalWorkReports;

export default function RentalWorkReportPage() {
    const { report } = useParams();
    const auth = useAuth();
    if (!report || !Object.hasOwn(rentalWorkReports, report) || !canViewWorkReport(auth, rentalWorkReports[report as ReportKey])) {
        return <Navigate to="/vehicle-rental/reports" replace />;
    }
    return <WorkReport key={report} report={report as ReportKey} />;
}

function WorkReport({ report }: { report: ReportKey }) {
    const definition = rentalWorkReports[report];
    const billing = 'billing' in definition;
    const historicalDates = billing || 'payment' in definition || report === 'expense-recoveries';
    const today = businessDateInputValue();
    const initial: RentalWorkReportParams = {
        start_date: historicalDates ? shiftBusinessDate(today, -30) : today,
        end_date: historicalDates ? today : shiftBusinessDate(today, 30),
        ...(billing ? { unfinished_only: 1 } : { include_earlier: 1 }),
    };
    const fetchReport = useCallback((filters: RentalWorkReportParams, signal?: AbortSignal) => fetchRentalWorkReport(report, filters, signal), [report]);

    return <FinancialReportPage endpoint={`work/${report}`} title={definition.title} filenamePrefix={report}
        initialFilters={initial} fetchReport={fetchReport}
        dateLabels={[`${definition.dateLabel} from`, `${definition.dateLabel} through`]}
        renderFilters={(filters, update) => billing
            ? <Select label="Cycle stage" value={filters.unfinished_only ?? 0} placeholder={null}
                options={[{ value: '1', label: 'Unfinished cycles' }, { value: '0', label: 'All stages' }]}
                onChange={event => update(current => ({ ...current, unfinished_only: event.target.value === '1' ? 1 : 0 }))} />
            : <Select label="Earlier records" value={filters.include_earlier ?? 0} placeholder={null}
                options={[{ value: '1', label: 'Include earlier dates' }, { value: '0', label: 'Selected dates only' }]}
                onChange={event => update(current => ({ ...current, include_earlier: event.target.value === '1' ? 1 : 0 }))} />}
    />;
}
