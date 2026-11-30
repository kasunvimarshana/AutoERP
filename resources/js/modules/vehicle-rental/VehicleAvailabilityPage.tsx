/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState, type FormEvent } from 'react';
import { useNavigate } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { Button } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Panel } from '@/shared/components/Panel';
import { ApiError, toApiError } from '@/shared/api/apiError';
import { businessDateInputValue, formatBusinessDateTime } from '@/shared/utils/businessDate';
import { AgreementKind, agreementPermissions } from './agreements';
import { RESERVATION_PERMISSION, RESERVATION_REGISTER_PATH } from './reservationApi';
import { fetchAvailableVehicles, type AvailableVehicleOption } from './vehicleUseApi';
import { operationalTimeZoneLabel, OPERATIONAL_TIME_STEP_SECONDS, timestampWithOffset, USE_PERMISSION } from './vehicleUse';

export default function VehicleAvailabilityPage() {
    const navigate = useNavigate();
    const auth = useAuth();
    const canReserve = hasPermission(auth, RESERVATION_PERMISSION.view) && hasPermission(auth, RESERVATION_PERMISSION.manage);
    const canDispatch = hasPermission(auth, agreementPermissions[AgreementKind.Customer].view) && hasPermission(auth, USE_PERMISSION.manage);
    const today = businessDateInputValue();
    const [startsAt, setStartsAt] = useState(`${today}T08:00`);
    const [endsAt, setEndsAt] = useState(`${today}T18:00`);
    const [searchTerm, setSearchTerm] = useState('');
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [vehicles, setVehicles] = useState<AvailableVehicleOption[]>([]);
    const [checkedPeriod, setCheckedPeriod] = useState<{ startInput: string; endInput: string; start: string; end: string | null } | null>(null);
    const hasCurrentResults = checkedPeriod?.startInput === startsAt && checkedPeriod.endInput === endsAt;

    async function handleCheck(event: FormEvent) {
        event.preventDefault();
        if (!startsAt) return;
        if (endsAt && endsAt <= startsAt) {
            setError(new ApiError(
                'Expected end date & time must follow start date & time.',
                422,
                'VALIDATION_FAILED',
                'validation_error',
                { ends_at: ['Expected end date & time must follow start date & time.'] },
            ));
            return;
        }
        setLoading(true);
        setError(null);
        setCheckedPeriod(null);
        try {
            const startParam = timestampWithOffset(startsAt);
            const endParam = endsAt ? timestampWithOffset(endsAt) : null;
            const data = await fetchAvailableVehicles(startParam, endParam);
            setVehicles(data);
            setCheckedPeriod({ startInput: startsAt, endInput: endsAt, start: startParam, end: endParam });
        } catch (err) {
            setError(toApiError(err));
            setVehicles([]);
        } finally {
            setLoading(false);
        }
    }

    const normalizedSearch = searchTerm.trim().toLowerCase();
    const filteredVehicles = normalizedSearch === ''
        ? vehicles
        : vehicles.filter(vehicle =>
            [vehicle.display_label, vehicle.vehicle_number, vehicle.registration_number, vehicle.make, vehicle.model, vehicle.category]
                .some(value => value?.toLowerCase().includes(normalizedSearch)),
        );

    const columns: DataColumn<AvailableVehicleOption>[] = [
        {
            key: 'label',
            header: 'Vehicle',
            render: row => (
                <div>
                    <span className="font-semibold text-slate-900">{row.display_label}</span>
                    {row.registration_number && row.registration_number !== row.vehicle_number && (
                        <span className="ml-2 text-xs text-slate-500">({row.vehicle_number})</span>
                    )}
                </div>
            ),
        },
        {
            key: 'category',
            header: 'Category',
            render: row => row.category || 'General Fleet',
        },
        {
            key: 'make_model',
            header: 'Make & Model',
            render: row => [row.make, row.model].filter(Boolean).join(' ') || 'Standard',
        },
        {
            key: 'odometer',
            header: 'Current Odometer',
            render: row => `${Number(row.odometer_reading || 0).toLocaleString()} km`,
        },
        ...(canReserve || canDispatch ? [{
            key: 'actions',
            header: 'Actions',
            className: 'text-right',
            render: (row: AvailableVehicleOption) => (
                <div className="flex justify-end gap-2">
                    {canReserve && <Button
                        type="button"
                        variant="secondary"
                        onClick={() => {
                            if (!checkedPeriod) return;
                            const params = new URLSearchParams({ vehicle_id: String(row.id), starts_at: checkedPeriod.start });
                            if (checkedPeriod.end) params.set('ends_at', checkedPeriod.end);
                            navigate(`${RESERVATION_REGISTER_PATH}?${params}`);
                        }}
                    >
                        Reserve
                    </Button>}
                    {canDispatch && <Button
                        type="button"
                        variant="primary"
                        onClick={() => navigate(`/vehicle-rental/customer/agreements?vehicle_id=${row.id}`)}
                    >
                        Dispatch
                    </Button>}
                </div>
            ),
        }] : []),
    ];

    return (
        <div className="space-y-5">
            <ContentHeader
                title="Vehicle availability"
                description="Check fleet availability across planned and active custody periods to prevent booking collisions."
            />
            <Panel title="Availability Search">
                <form aria-label="Query vehicle availability" onSubmit={handleCheck} className="grid gap-3 md:grid-cols-3">
                    <Input
                        label="Required start date & time"
                        type="datetime-local"
                        required
                        step={OPERATIONAL_TIME_STEP_SECONDS}
                        value={startsAt}
                        onChange={e => setStartsAt(e.target.value)}
                        error={error?.fields.starts_at?.[0]}
                    />
                    <Input
                        label="Expected end date & time (optional)"
                        type="datetime-local"
                        step={OPERATIONAL_TIME_STEP_SECONDS}
                        value={endsAt}
                        onChange={e => setEndsAt(e.target.value)}
                        error={error?.fields.ends_at?.[0]}
                    />
                    <Input
                        label="Filter available results"
                        placeholder="Registration, make, model or category"
                        value={searchTerm}
                        onChange={e => setSearchTerm(e.target.value)}
                    />
                    <p className="text-sm text-slate-600 md:col-span-3">
                        Times use {operationalTimeZoneLabel()}. Availability checks confirmed bookings, planned assignments, and physical custody.
                    </p>
                    <div className="flex gap-2 md:col-span-3">
                        <Button type="submit" loading={loading}>Check Availability</Button>
                        {checkedPeriod && (
                            <Button
                                type="button"
                                variant="secondary"
                                onClick={() => {
                                    setSearchTerm('');
                                    setStartsAt(`${today}T08:00`);
                                    setEndsAt(`${today}T18:00`);
                                    setVehicles([]);
                                    setCheckedPeriod(null);
                                    setError(null);
                                }}
                            >
                                Reset
                            </Button>
                        )}
                    </div>
                </form>
            </Panel>
            <ErrorAlert error={error} inline />
            {loading ? (
                <LoadingState label="Checking fleet availability…" />
            ) : hasCurrentResults ? (
                <div className="space-y-3">
                    <div className="flex items-center justify-between">
                        <h3 className="text-base font-semibold text-slate-900">
                            Available Vehicles ({filteredVehicles.length})
                        </h3>
                    </div>
                    <p className="text-sm text-slate-600">
                        Checked from {formatBusinessDateTime(checkedPeriod.start)}{checkedPeriod.end ? ` to ${formatBusinessDateTime(checkedPeriod.end)}` : ' with no end time'}.
                    </p>
                    <DataTable
                        columns={columns}
                        rows={filteredVehicles}
                        rowKey={row => row.id}
                        emptyMessage="No vehicles are available for the selected time window."
                    />
                </div>
            ) : checkedPeriod ? <p className="text-sm text-slate-600">Run the availability check for the updated dates.</p> : null}
        </div>
    );
}
