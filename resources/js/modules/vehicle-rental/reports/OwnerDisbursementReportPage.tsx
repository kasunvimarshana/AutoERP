/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState } from 'react';
import { lookupApi } from '@/shared/api/lookupApi';
import { LookupSelect } from '@/shared/components/LookupSelect';
import type { NamedResource } from '@/shared/types/common';
import { VehicleLookupSelect } from '@/modules/vehicle/components/VehicleLookupSelect';
import type { VehicleSummary } from '@/modules/vehicle/vehicleTypes';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { searchOwnerAgreements } from '../agreementApi';
import { fetchOwnerDisbursementReport, type OwnerDisbursementReportParams } from '../rentalReportsApi';
import { FinancialReportPage } from './FinancialReportPage';

export default function OwnerDisbursementReportPage() {
    const today = businessDateInputValue();
    const [supplier, setSupplier] = useState<NamedResource | null>(null);
    const [agreement, setAgreement] = useState<NamedResource | null>(null);
    const [vehicle, setVehicle] = useState<VehicleSummary | null>(null);
    const initial: OwnerDisbursementReportParams = { start_date: today.slice(0, 8) + '01', end_date: today, report_type: 'summary' };

    return <FinancialReportPage endpoint="owner-disbursements" title="Vehicle Owner Disbursement & Payables Ledger"
        initialFilters={initial} fetchReport={fetchOwnerDisbursementReport} activeTab="summary"
        dateLabels={['Period from', 'Period through']}
        tabs={[
            { id: 'summary', label: 'Owner Settlements Summary' },
            { id: 'owner_statement', label: 'Owner Statement' },
            { id: 'vehicle_statement', label: 'Vehicle Statement' },
            { id: 'statement_detail_1', label: 'Payment Allocations' },
            { id: 'statement_detail_2', label: 'Bill Breakdown' },
            { id: 'wht_ledger', label: 'Recorded Withholding' },
        ]}
        renderFilters={(_, update) => <>
            <LookupSelect label="Owner / supplier" value={supplier} search={lookupApi.suppliers} onChange={item => {
                setSupplier(item);
                update(current => ({ ...current, supplier_id: item?.id }));
            }} />
            <LookupSelect label="Owner agreement" value={agreement} search={searchOwnerAgreements} onChange={item => {
                setAgreement(item);
                update(current => ({ ...current, owner_agreement_id: item?.id }));
            }} />
            <VehicleLookupSelect value={vehicle} onChange={item => {
                setVehicle(item);
                update(current => ({ ...current, vehicle_id: item?.id }));
            }} />
        </>}
    />;
}
