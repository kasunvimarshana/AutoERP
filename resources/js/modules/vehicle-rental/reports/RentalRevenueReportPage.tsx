/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState } from 'react';
import { lookupApi } from '@/shared/api/lookupApi';
import { LookupSelect } from '@/shared/components/LookupSelect';
import type { NamedResource } from '@/shared/types/common';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { searchCustomerAgreements } from '../agreementApi';
import { fetchRentalRevenueReport, type RentalRevenueReportParams } from '../rentalReportsApi';
import { FinancialReportPage } from './FinancialReportPage';

export default function RentalRevenueReportPage() {
    const today = businessDateInputValue();
    const [customer, setCustomer] = useState<NamedResource | null>(null);
    const [agreement, setAgreement] = useState<NamedResource | null>(null);
    const initial: RentalRevenueReportParams = { start_date: today.slice(0, 8) + '01', end_date: today, report_type: 'summary' };

    return <FinancialReportPage endpoint="rental-revenue" title="Rental Revenue and Billing Summary"
        initialFilters={initial} fetchReport={fetchRentalRevenueReport} activeTab="summary"
        dateLabels={['Invoice date from', 'Invoice date through']}
        tabs={[{ id: 'summary', label: 'Revenue by Agreement' }, { id: 'invoice_listing', label: 'Invoices and Credits' }]}
        renderFilters={(_, update) => <>
            <LookupSelect label="Customer" value={customer} search={lookupApi.customers} onChange={item => {
                setCustomer(item);
                update(current => ({ ...current, customer_id: item?.id }));
            }} />
            <LookupSelect label="Customer agreement" value={agreement} search={searchCustomerAgreements} onChange={item => {
                setAgreement(item);
                update(current => ({ ...current, agreement_id: item?.id }));
            }} />
        </>}
    />;
}
