/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { hasPermission } from '@/modules/auth/accessControl';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button } from '@/shared/components/Button';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import type { PaginationMeta } from '@/shared/types/pagination';
import {
    listReservations,
    getReservation,
    transitionReservation,
    convertReservation,
    ReservationStatus,
    RESERVATION_PERMISSION,
    type RentalReservation,
} from './reservationApi';
import { ReservationEditor } from './ReservationEditor';
import { AgreementKind, agreementPermissions } from './agreements';

const emptyFilters = { search: '', status: '', date_from: '', date_to: '' };
const statusOptions = [
    { value: ReservationStatus.Draft, label: 'Draft' },
    { value: ReservationStatus.Pending, label: 'Pending' },
    { value: ReservationStatus.Confirmed, label: 'Confirmed' },
    { value: ReservationStatus.Converted, label: 'Converted' },
    { value: ReservationStatus.Cancelled, label: 'Cancelled' },
    { value: ReservationStatus.Expired, label: 'Expired' },
];

export default function ReservationsPage() {
    const auth = useAuth();
    const canManage = hasPermission(auth, RESERVATION_PERMISSION.manage);
    const canConvert = canManage && hasPermission(auth, agreementPermissions[AgreementKind.Customer].manage);
    const canViewAgreement = hasPermission(auth, agreementPermissions[AgreementKind.Customer].view);
    const [searchParams, setSearchParams] = useSearchParams();
    const linkedVehicleId = Number(searchParams.get('vehicle_id'));
    const initialVehicleId = canManage && Number.isSafeInteger(linkedVehicleId) && linkedVehicleId > 0 ? linkedVehicleId : undefined;
    const initialTime = (key: string) => {
        const value = searchParams.get(key);
        return value && Number.isFinite(Date.parse(value)) ? value : undefined;
    };
    const { confirm, confirmDialog } = useConfirmDialog();

    const [rows, setRows] = useState<RentalReservation[]>([]);
    const [meta, setMeta] = useState<PaginationMeta>();
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<ApiError | null>(null);

    const [editing, setEditing] = useState<RentalReservation | 'new' | null>(initialVehicleId ? 'new' : null);
    const [selected, setSelected] = useState<RentalReservation | null>(null);
    const [detailError, setDetailError] = useState<ApiError | null>(null);
    const [actionLoading, setActionLoading] = useState(false);
    const [createdAgreementReference, setCreatedAgreementReference] = useState<string | null>(null);
    const [filters, setFilters] = useState(emptyFilters);
    const [appliedFilters, setAppliedFilters] = useState(emptyFilters);
    const canClearFilters = Object.values(filters).some(Boolean) || Object.values(appliedFilters).some(Boolean);

    useEffect(() => {
        const controller = new AbortController();
        listReservations(page, controller.signal, appliedFilters)
            .then(result => {
                if (!controller.signal.aborted) {
                    setRows(result.data);
                    setMeta(result.meta);
                    setError(null);
                }
            })
            .catch(failure => {
                if (!controller.signal.aborted) {
                    setRows([]);
                    setMeta(undefined);
                    setError(toApiError(failure));
                }
            })
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });
        return () => controller.abort();
    }, [page, revision, appliedFilters]);

    const selectedId = selected?.id;
    useEffect(() => {
        if (selectedId === undefined) return;
        const controller = new AbortController();
        getReservation(selectedId, controller.signal)
            .then(row => {
                if (!controller.signal.aborted) setSelected(row);
            })
            .catch(failure => {
                if (!controller.signal.aborted) setDetailError(toApiError(failure));
            });
        return () => controller.abort();
    }, [selectedId]);

    function handleCloseEditor() {
        setEditing(null);
        if (searchParams.has('vehicle_id')) {
            const next = new URLSearchParams(searchParams);
            for (const key of ['vehicle_id', 'starts_at', 'ends_at']) next.delete(key);
            setSearchParams(next, { replace: true });
        }
    }

    function reload() {
        setSelected(null);
        handleCloseEditor();
        setLoading(true);
        setRevision(v => v + 1);
    }

    async function handleTransition(reservation: RentalReservation, next: ReservationStatus) {
        setActionLoading(true);
        setDetailError(null);
        try {
            await transitionReservation(reservation.id, reservation.row_version, next);
            reload();
        } catch (failure) {
            setDetailError(toApiError(failure));
        } finally {
            setActionLoading(false);
        }
    }

    async function handleConvert(reservation: RentalReservation) {
        const approved = await confirm({
            title: 'Review agreement from reservation',
            confirmLabel: 'Create draft agreement',
            danger: false,
            message: (
                <div className="space-y-2">
                    <p>The draft copies {reservation.customer.name}, {reservation.currency.code}, the rental mode, and the booking dates in the workspace timezone. It uses today as the agreement date, generates a reference, and records the originating reservation in the notes.</p>
                    <p>The {reservation.billing_cycle} base rate will be <MoneyDisplay value={reservation.estimated_amount} currency={reservation.currency.code} /> from the rent estimate. The deposit requirement will be <MoneyDisplay value={reservation.estimated_deposit_amount} currency={reservation.currency.code} /> from the deposit estimate. Included kilometres, excess-kilometre rate, normal overtime rate, and night-out rate start at zero.</p>
                    {reservation.requested_vehicle && <p>Conversion releases the hold on {reservation.requested_vehicle.label}. Plan the vehicle assignment from the agreement when it is ready.</p>}
                </div>
            ),
        });
        if (!approved) return;
        setActionLoading(true);
        setDetailError(null);
        try {
            const agreement = await convertReservation(reservation.id, reservation.row_version, {});
            setCreatedAgreementReference(agreement.reference);
            reload();
        } catch (failure) {
            setDetailError(toApiError(failure));
        } finally {
            setActionLoading(false);
        }
    }

    return (
        <div>
            <ContentHeader
                title="Rental Reservations"
                description="Manage customer advance bookings, vehicle holds, and convert confirmed reservations to rental agreements."
                actions={
                    <>
                        <Button variant="secondary" onClick={reload} disabled={loading || actionLoading || editing !== null}>
                            Reload
                        </Button>
                        {canManage && (
                            <Button onClick={() => { setEditing('new'); setSelected(null); }} disabled={loading || actionLoading || editing !== null}>
                                New Reservation
                            </Button>
                        )}
                    </>
                }
            />

            {confirmDialog}
            <ErrorAlert error={error} inline />
            {createdAgreementReference && (
                <p role="status" className="mt-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-900">
                    Draft agreement {canViewAgreement ? (
                        <Link
                            className="font-semibold underline"
                            to={`/vehicle-rental/customer/agreements?search=${encodeURIComponent(createdAgreementReference)}`}
                        >
                            {createdAgreementReference}
                        </Link>
                    ) : createdAgreementReference} created.
                </p>
            )}

            {editing !== null && (
                <ReservationEditor
                    key={editing === 'new' ? 'new' : editing.id}
                    reservation={editing === 'new' ? undefined : editing}
                    initialVehicleId={editing === 'new' ? initialVehicleId : undefined}
                    initialStartAt={editing === 'new' && initialVehicleId ? initialTime('starts_at') : undefined}
                    initialEndAt={editing === 'new' && initialVehicleId ? initialTime('ends_at') : undefined}
                    onSaved={reload}
                    onCancel={handleCloseEditor}
                />
            )}

            <form
                onSubmit={event => {
                    event.preventDefault();
                    setLoading(true);
                    setPage(1);
                    setSelected(null);
                    setAppliedFilters({ ...filters, search: filters.search.trim() });
                }}
                className="mt-4 flex flex-wrap items-end gap-3"
            >
                <div className="w-full sm:w-64">
                    <Input
                        name="search"
                        label="Search reservations"
                        placeholder="Reference, customer, or vehicle"
                        value={filters.search}
                        onChange={event => setFilters({ ...filters, search: event.target.value })}
                    />
                </div>
                <Select label="Status" value={filters.status} onChange={event => setFilters({ ...filters, status: event.target.value })} options={statusOptions} placeholder="All statuses" />
                <Input label="Requested start from" type="date" value={filters.date_from} max={filters.date_to || undefined} onChange={event => setFilters({ ...filters, date_from: event.target.value })} />
                <Input label="Requested start through" type="date" value={filters.date_to} min={filters.date_from || undefined} onChange={event => setFilters({ ...filters, date_to: event.target.value })} />
                <Button type="submit" variant="secondary" disabled={loading}>
                    Search
                </Button>
                {canClearFilters && (
                    <Button
                        type="button"
                        variant="ghost"
                        disabled={loading}
                        onClick={() => {
                            setFilters(emptyFilters);
                            if (appliedFilters === emptyFilters) return;
                            setLoading(true);
                            setAppliedFilters(emptyFilters);
                            setSelected(null);
                            setPage(1);
                        }}
                    >
                        Clear
                    </Button>
                )}
            </form>

            {loading ? (
                <LoadingState label="Loading reservations…" />
            ) : error ? null : (
                <div className="mt-5 overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                    <table className="w-full text-left text-sm">
                        <caption className="sr-only">Rental reservations list</caption>
                        <thead>
                            <tr className="border-b border-slate-200 bg-slate-50 text-xs font-semibold uppercase tracking-wider text-slate-500">
                                {['Reservation Number', 'Customer', 'Vehicle / Category', 'Rental Period', 'Estimated Amount', 'Status', 'Actions'].map(label => (
                                    <th className="px-4 py-3" key={label}>{label}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.map(row => (
                                <tr key={row.id} className="transition-colors hover:bg-blue-50/40">
                                    <td className="px-4 py-3 font-medium text-slate-900">{row.reservation_number}</td>
                                    <td className="px-4 py-3 text-slate-700">{row.customer.name}</td>
                                    <td className="px-4 py-3 text-slate-600">
                                        {row.requested_vehicle?.label ?? row.requested_vehicle_category?.name ?? 'Any vehicle'}
                                    </td>
                                    <td className="px-4 py-3 text-slate-600">
                                        {formatBusinessDateTime(row.requested_start_at)} — {formatBusinessDateTime(row.requested_end_at)}
                                    </td>
                                    <td className="px-4 py-3 text-slate-900 font-medium">
                                        <MoneyDisplay value={row.estimated_amount} currency={row.currency.code} />
                                    </td>
                                    <td className="px-4 py-3">
                                        <StatusBadge status={row.status} />
                                    </td>
                                    <td className="px-4 py-3">
                                        <Button
                                            variant="secondary"
                                            disabled={actionLoading || editing !== null}
                                            onClick={() => { setDetailError(null); setSelected(selected?.id === row.id ? null : row); }}
                                        >
                                            {selected?.id === row.id ? 'Close' : 'Details'}
                                        </Button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {rows.length === 0 && <p className="p-5 text-slate-500">No reservations recorded.</p>}
                </div>
            )}

            <Pagination meta={meta} disabled={loading || actionLoading} onPageChange={value => { setLoading(true); setPage(value); setSelected(null); }} />

            {selected && (
                <section className="mt-5 space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm" aria-label="Reservation details">
                    <ErrorAlert error={detailError} inline />
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 pb-3">
                        <div>
                            <h2 className="text-xl font-semibold text-slate-900">{selected.reservation_number} · {selected.customer.name}</h2>
                            <p className="text-xs text-slate-500">Mode: {selected.rental_mode === 'self_drive' ? 'Self Drive' : 'With Driver'} · Cycle: {selected.billing_cycle === 'daily' ? 'Daily' : 'Monthly'}</p>
                        </div>
                        <div className="flex items-center gap-2">
                            <StatusBadge status={selected.status} />
                            <Button variant="secondary" onClick={() => setSelected(null)}>Close</Button>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3 text-sm">
                        <div className="rounded-lg bg-slate-50 p-3">
                            <span className="block text-xs font-semibold uppercase text-slate-500">Vehicle / Type</span>
                            <span className="font-medium text-slate-900">{selected.requested_vehicle?.label ?? selected.requested_vehicle_category?.name ?? 'Not specified'}</span>
                        </div>
                        <div className="rounded-lg bg-slate-50 p-3">
                            <span className="block text-xs font-semibold uppercase text-slate-500">Estimated {selected.billing_cycle} rate</span>
                            <span className="font-medium text-slate-900"><MoneyDisplay value={selected.estimated_amount} currency={selected.currency.code} /></span>
                        </div>
                        <div className="rounded-lg bg-slate-50 p-3">
                            <span className="block text-xs font-semibold uppercase text-slate-500">Estimated Deposit</span>
                            <span className="font-medium text-slate-900"><MoneyDisplay value={selected.estimated_deposit_amount} currency={selected.currency.code} /></span>
                        </div>
                    </div>

                    {selected.remarks && (
                        <p className="text-sm text-slate-700"><span className="font-semibold text-slate-900">Remarks:</span> {selected.remarks}</p>
                    )}

                    {selected.converted_agreement && (
                        <p className="text-sm font-medium">
                            {canViewAgreement ? <Link
                                to={`/vehicle-rental/customer/agreements?search=${encodeURIComponent(selected.converted_agreement.reference)}`}
                                className="text-blue-600 hover:text-blue-800 hover:underline"
                            >
                                Converted to Customer Agreement: {selected.converted_agreement.reference}
                            </Link> : <>Converted to customer agreement {selected.converted_agreement.reference}</>}
                        </p>
                    )}

                    {selected.history && selected.history.length > 0 && (
                        <details className="text-sm">
                            <summary className="cursor-pointer font-medium">Status history</summary>
                            <ul className="mt-2 space-y-2">
                                {selected.history.map(entry => (
                                    <li key={entry.id}>
                                        <StatusBadge status={entry.to_status} /> {formatBusinessDateTime(entry.changed_at)} · {entry.changed_by}
                                        {entry.reason && <p className="text-slate-600">{entry.reason}</p>}
                                    </li>
                                ))}
                            </ul>
                        </details>
                    )}

                    {canManage && (
                        <div className="flex flex-wrap gap-2 border-t border-slate-200 pt-4">
                            {selected.status === ReservationStatus.Draft && (
                                <>
                                    <Button variant="secondary" onClick={() => { setEditing(selected); setSelected(null); }}>Edit Draft</Button>
                                    <Button onClick={() => handleTransition(selected, ReservationStatus.Pending)} loading={actionLoading}>Submit for Approval</Button>
                                    <Button variant="primary" onClick={() => handleTransition(selected, ReservationStatus.Confirmed)} loading={actionLoading}>Confirm Booking</Button>
                                    <Button variant="danger" onClick={() => handleTransition(selected, ReservationStatus.Cancelled)} loading={actionLoading}>Cancel</Button>
                                </>
                            )}
                            {selected.status === ReservationStatus.Pending && (
                                <>
                                    <Button variant="secondary" onClick={() => { setEditing(selected); setSelected(null); }}>Edit Pending Reservation</Button>
                                    <Button variant="primary" onClick={() => handleTransition(selected, ReservationStatus.Confirmed)} loading={actionLoading}>Confirm Booking</Button>
                                    <Button variant="danger" onClick={() => handleTransition(selected, ReservationStatus.Cancelled)} loading={actionLoading}>Cancel</Button>
                                </>
                            )}
                            {selected.status === ReservationStatus.Confirmed && (
                                <>
                                    {canConvert && <Button variant="primary" onClick={() => handleConvert(selected)} loading={actionLoading}>Convert to Agreement</Button>}
                                    <Button variant="danger" onClick={() => handleTransition(selected, ReservationStatus.Cancelled)} loading={actionLoading}>Cancel Booking</Button>
                                </>
                            )}
                        </div>
                    )}
                </section>
            )}
        </div>
    );
}
