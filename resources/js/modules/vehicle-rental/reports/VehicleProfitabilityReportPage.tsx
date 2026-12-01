/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useState } from 'react';
import { Select } from '@/shared/components/Select';
import { VehicleLookupSelect } from '@/modules/vehicle/components/VehicleLookupSelect';
import type { VehicleSummary } from '@/modules/vehicle/vehicleTypes';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { fetchVehicleProfitabilityReport, type VehicleProfitabilityReportParams } from '../rentalReportsApi';
import { FinancialReportPage } from './FinancialReportPage';

export default function VehicleProfitabilityReportPage() {
    const today = businessDateInputValue();
    const [vehicle, setVehicle] = useState<VehicleSummary | null>(null);
    const initial: VehicleProfitabilityReportParams = { start_date: today.slice(0, 8) + '01', end_date: today, ownership_type: 'all' };

    return <FinancialReportPage endpoint="vehicle-profitability" title="Fleet Vehicle Profitability"
        initialFilters={initial} fetchReport={fetchVehicleProfitabilityReport} renderFilters={(filters, update) => <>
            <Select label="Ownership scope" value={filters.ownership_type} placeholder={null}
                options={[{ value: 'all', label: 'Entire fleet' }, { value: 'company', label: 'Company owned' }, { value: 'owner_leased', label: 'Owner leased' }]}
                onChange={event => update(current => ({ ...current, ownership_type: event.target.value as VehicleProfitabilityReportParams['ownership_type'] }))} />
            <VehicleLookupSelect value={vehicle} onChange={item => {
                setVehicle(item);
                update(current => ({ ...current, vehicle_id: item?.id }));
            }} />
        </>}
    />;
}
