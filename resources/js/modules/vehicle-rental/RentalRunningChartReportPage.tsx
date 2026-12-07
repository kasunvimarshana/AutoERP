/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useEffectEvent, useRef, useState, type FormEvent } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { LookupSelect } from '@/shared/components/LookupSelect';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { toApiError, ApiError } from '@/shared/api/apiError';
import type { NamedResource } from '@/shared/types/common';
import { businessDateInputValue } from '@/shared/utils/businessDate';
import { AgreementKind } from './agreements';
import { searchCustomerAgreements, searchOwnerAgreements } from './agreementApi';
import { exportRunningChartReport, fetchRunningChartReport, type RunningChartReportData } from './runningChartApi';

const sheetModeOptions = [
    { value: 'lessee', label: 'Lessee Sheet (Customer format)' },
    { value: 'owner', label: "Owner Sheet (With Lessee's details)" },
];

function positiveId(value: string | null): number | undefined {
    const id = Number(value);
    return Number.isSafeInteger(id) && id > 0 ? id : undefined;
}

export default function RentalRunningChartReportPage() {
    const [searchParams, setSearchParams] = useSearchParams();
    const today = businessDateInputValue();
    const firstDayOfMonth = today.slice(0, 8) + '01';
    const kindParam = searchParams.get('agreement_kind');
    const linkedUse = positiveId(searchParams.get('vehicle_use_id'));
    const linkedAgreementId = positiveId(searchParams.get('agreement_id'));
    const request = useRef<AbortController | null>(null);
    const generatedQuery = useRef<string | null>(null);
    const linkedKind = kindParam === AgreementKind.Customer || kindParam === AgreementKind.Owner ? kindParam : undefined;

    const [agreement, setAgreement] = useState<NamedResource | null>(null);
    const [agreementEdited, setAgreementEdited] = useState(false);
    const [startDate, setStartDate] = useState<string>(searchParams.get('start_date') || firstDayOfMonth);
    const [endDate, setEndDate] = useState<string>(searchParams.get('end_date') || today);
    const [sheetMode, setSheetMode] = useState<'lessee' | 'owner'>(searchParams.get('sheet_mode') === 'owner' || linkedKind === AgreementKind.Owner ? 'owner' : 'lessee');
    const [agreementKind, setAgreementKind] = useState<AgreementKind>(() => {
        return linkedKind ?? (searchParams.get('sheet_mode') === 'owner' ? AgreementKind.Owner : AgreementKind.Customer);
    });
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<ApiError | null>(null);
    const [report, setReport] = useState<RunningChartReportData | null>(null);
    const [submitted, setSubmitted] = useState<{ id?: number; mode: string; kind?: AgreementKind } | null>(null);
    const [busyExport, setBusyExport] = useState<'print' | 'pdf' | null>(null);
    const selectedId = agreement?.id ?? (agreementEdited ? undefined : linkedAgreementId);
    const pending = report !== null && submitted !== null && (startDate !== report.header.start_date || endDate !== report.header.end_date
        || sheetMode !== submitted.mode || (agreementEdited && (agreement?.id !== submitted.id || agreementKind !== submitted.kind)));

    async function handleExport(format: 'print' | 'pdf') {
        if (!report) return;
        setBusyExport(format);
        setError(null);
        const preview = format === 'print' ? window.open('', '_blank') : null;
        if (preview) {
            preview.document.title = 'Preparing running chart…';
            preview.document.body.textContent = 'Preparing running chart…';
        }
        try {
            await exportRunningChartReport({
                agreement_id: report.header.agreement_id || undefined,
                agreement_kind: report.header.agreement_kind,
                start_date: report.header.start_date,
                end_date: report.header.end_date,
                vehicle_use_id: report.header.vehicle_use_id,
                sheet_mode: report.header.is_owner_sheet ? 'owner' : 'lessee',
            }, format, preview);
        } catch (err) {
            preview?.close();
            setError(toApiError(err));
        } finally {
            setBusyExport(null);
        }
    }

    const loadLinkedSheet = useEffectEvent(() => {
        const start = searchParams.get('start_date') || firstDayOfMonth;
        const end = searchParams.get('end_date') || today;
        const mode = searchParams.get('sheet_mode') === 'owner' || linkedKind === AgreementKind.Owner ? 'owner' : 'lessee';
        setStartDate(start);
        setEndDate(end);
        setSheetMode(mode);
        setAgreementKind(linkedKind ?? (mode === 'owner' ? AgreementKind.Owner : AgreementKind.Customer));
        setAgreement(null);
        setAgreementEdited(false);
        if (linkedAgreementId || linkedUse) {
            void loadReport(linkedAgreementId, start, end, mode, linkedKind, linkedUse, true);
        } else {
            setReport(null);
            setLoading(false);
            setError(null);
        }
    });

    useEffect(() => {
        const query = searchParams.toString();
        if (generatedQuery.current === query) {
            generatedQuery.current = null;
            return;
        }
        generatedQuery.current = null;
        request.current?.abort();
        let cancelled = false;
        queueMicrotask(() => {
            if (!cancelled) loadLinkedSheet();
        });
        return () => { cancelled = true; };
    }, [searchParams]);

    useEffect(() => () => request.current?.abort(), []);

    async function loadReport(id: number | undefined, start: string, end: string, mode: 'lessee' | 'owner', kind?: AgreementKind, useId?: number, initializeSelection = false) {
        if ((!id && !useId) || !start || !end) return;
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        setReport(null);
        setLoading(true);
        setError(null);
        try {
            const data = await fetchRunningChartReport({
                ...(id ? { agreement_id: id } : {}),
                ...(useId ? { vehicle_use_id: useId } : {}),
                ...(kind ? { agreement_kind: kind } : {}),
                start_date: start,
                end_date: end,
                sheet_mode: mode,
            }, controller.signal);
            if (controller.signal.aborted) return;
            const resolvedKind = data.header.agreement_kind ?? kind;
            const resolvedMode = data.header.is_owner_sheet ? 'owner' : mode;
            setSheetMode(resolvedMode);
            if (initializeSelection && id) {
                setAgreement({ id, name: data.header.agreement_selection_label ?? data.header.agreement_number });
                setAgreementKind(resolvedKind ?? AgreementKind.Customer);
            }
            setSubmitted({ id, mode: resolvedMode, kind: resolvedKind });
            setReport(data);
            const query = new URLSearchParams({
                ...(id ? { agreement_id: String(id) } : {}),
                ...(useId ? { vehicle_use_id: String(useId) } : {}),
                ...(data.header.agreement_kind ? { agreement_kind: data.header.agreement_kind } : {}),
                start_date: start,
                end_date: end,
                sheet_mode: resolvedMode,
            });
            if (query.toString() !== searchParams.toString()) {
                generatedQuery.current = query.toString();
                setSearchParams(query, { replace: true });
            }
        } catch (err) {
            if (!controller.signal.aborted) setError(toApiError(err));
        } finally {
            if (!controller.signal.aborted) setLoading(false);
        }
    }

    function handleGenerate(e: FormEvent) {
        e.preventDefault();
        if (!selectedId && !linkedUse) {
            return;
        }
        if (startDate && endDate && endDate < startDate) {
            setError(new ApiError(
                'Period end date must be on or after period start date.',
                422,
                'VALIDATION_FAILED',
                'validation',
                { end_date: ['Period end date must be on or after period start date.'] },
            ));
            return;
        }
        void loadReport(selectedId, startDate, endDate, sheetMode, agreement ? agreementKind : linkedKind, linkedUse, !agreement);
    }

    return (
        <div className="space-y-5">
            <ContentHeader
                title="Running Chart report (31-day matrix sheet)"
                description="Review daily mileage, overtime, night-outs, and recorded tolls for up to 31 days."
                actions={<LinkButton variant="secondary" to="/vehicle-rental/reports">Reports Hub</LinkButton>}
            />

            <Panel title="Report Parameters">
                <form aria-label="Generate running chart report" onSubmit={handleGenerate} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-6 items-end">
                    <Select
                        label="Sheet Type"
                        disabled={loading}
                        options={sheetModeOptions}
                        value={sheetMode}
                        onChange={e => {
                            const nextMode = e.target.value as 'lessee' | 'owner';
                            setSheetMode(nextMode);
                            if (nextMode === 'lessee' && agreementKind !== AgreementKind.Customer) {
                                setAgreementEdited(true);
                                setAgreementKind(AgreementKind.Customer);
                                setAgreement(null);
                            }
                        }}
                    />
                    {sheetMode === 'owner' && !linkedUse && (
                        <Select
                            label="Agreement Source"
                            disabled={loading}
                            value={agreementKind}
                            options={[
                                { value: AgreementKind.Owner, label: 'Owner Agreement (Direct)' },
                                { value: AgreementKind.Customer, label: 'Customer Agreement (Lessee contract)' },
                            ]}
                            onChange={e => {
                                const nextKind = e.target.value as AgreementKind;
                                setAgreementEdited(true);
                                setAgreementKind(nextKind);
                                setAgreement(null);
                            }}
                        />
                    )}
                    {!linkedUse && <div className={sheetMode === 'owner' ? '' : 'sm:col-span-2'}>
                        <LookupSelect
                            label={agreementKind === AgreementKind.Owner ? 'Owner Agreement' : 'Customer Agreement'}
                            placeholder={agreementKind === AgreementKind.Owner ? 'Search agreement or owner...' : 'Search agreement or customer...'}
                            value={agreement}
                            onChange={item => {
                                setAgreementEdited(true);
                                setAgreement(item);
                            }}
                            search={agreementKind === AgreementKind.Owner ? searchOwnerAgreements : searchCustomerAgreements}
                            disabled={loading}
                            required
                            loadOnOpen
                            minSearchLength={0}
                            error={error?.fields.agreement_id?.[0]}
                        />
                    </div>}
                    {linkedUse && <p className="self-center text-sm text-slate-700">{report?.header.agreement_vehicle_number ?? 'Selected vehicle assignment'}</p>}
                    <Input
                        label="Period start date"
                        type="date"
                        required
                        value={startDate}
                        max={endDate}
                        onChange={e => setStartDate(e.target.value)}
                        error={error?.fields.start_date?.[0]}
                    />
                    <Input
                        label="Period end date"
                        type="date"
                        required
                        value={endDate}
                        min={startDate}
                        onChange={e => setEndDate(e.target.value)}
                        error={error?.fields.end_date?.[0]}
                    />
                    <div>
                        <Button type="submit" loading={loading} disabled={!selectedId && !linkedUse} className="w-full">
                            Generate Sheet
                        </Button>
                    </div>
                </form>
            </Panel>

            <ErrorAlert error={error} inline />

            {loading ? (
                <LoadingState label="Compiling running chart matrix and calculations…" />
            ) : report ? (
                <div className="space-y-4">
                    {/* Toolbar */}
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                        {(report.summary.draft_chart_count ?? 0) > 0 && (
                            <p role="status" className="mb-2 text-sm text-amber-900">
                                This sheet includes {report.summary.draft_chart_count} draft entries.
                            </p>
                        )}
                        <div>
                            <h2 className="text-lg font-bold text-slate-900">
                                {report.header.report_title}
                            </h2>
                            <p className="text-sm text-slate-600">
                                Agreement: <strong className="text-slate-900">{report.header.agreement_number}</strong> • Client: <strong className="text-slate-900">{report.header.client_name}</strong> • Vehicle: <strong className="text-slate-900">{report.header.agreement_vehicle_number}</strong>
                                {report.header.is_owner_sheet && report.header.owner_name && (
                                    <> • Owner: <strong className="text-slate-900">{report.header.owner_name}</strong></>
                                )}
                            </p>
                            <p className="text-sm text-slate-600">{report.header.duration}</p>
                        </div>
                        <div className="flex gap-2">
                            <Button
                                type="button"
                                variant="secondary"
                                disabled={busyExport !== null || pending}
                                loading={busyExport === 'print'}
                                onClick={() => void handleExport('print')}
                            >
                                Print Sheet
                            </Button>
                            <Button
                                type="button"
                                disabled={busyExport !== null || pending}
                                loading={busyExport === 'pdf'}
                                onClick={() => void handleExport('pdf')}
                            >
                                Download PDF
                            </Button>
                        </div>
                    </div>
                    {pending && <p className="text-sm text-slate-600">Generate the sheet to apply the edited filters before exporting.</p>}

                    {/* Report Matrix Table */}
                    <div className="overflow-x-auto rounded-xl border border-slate-300 bg-white shadow-sm">
                        <table className="w-full border-collapse text-left text-xs text-slate-700">
                            <thead>
                                <tr className="border-b border-slate-300 bg-slate-100 text-slate-800 font-bold uppercase tracking-wider">
                                    <th className="p-2 border-r border-slate-300">Date</th>
                                    <th className="p-2 border-r border-slate-300 text-right">Start KM</th>
                                    <th className="p-2 border-r border-slate-300 text-right">Finish KM</th>
                                    <th className="p-2 border-r border-slate-300 text-right">Day KM</th>
                                    <th className="p-2 border-r border-slate-300 text-right font-black">Cumul. KM</th>
                                    <th className="p-2 border-r border-slate-300">On Time</th>
                                    <th className="p-2 border-r border-slate-300">Off Time</th>
                                    {report.header.is_owner_sheet && (
                                        <th className="p-2 border-r border-slate-300">Lessee</th>
                                    )}
                                    <th className="p-2 border-r border-slate-300 text-right">OT Hours</th>
                                    <th className="p-2 border-r border-slate-300 text-center">OT Type</th>
                                    <th className="p-2 border-r border-slate-300 text-center">Night Out</th>
                                    <th className="p-2 border-r border-slate-300 text-right">Pass</th>
                                    <th className="p-2 border-r border-slate-300 text-right">Garage KM</th>
                                    <th className="p-2 border-r border-slate-300">Driver</th>
                                    <th className="p-2">Remarks</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-200">
                                {report.rows.map(row => (
                                    <tr
                                        key={row.date}
                                        className={
                                            row.is_replacement_day
                                                ? 'bg-amber-50/80 hover:bg-amber-100/80 text-amber-950 font-medium'
                                                : row.is_active_day
                                                ? 'hover:bg-slate-50'
                                                : 'bg-slate-50/50 text-slate-400'
                                        }
                                    >
                                        <td className="p-2 border-r border-slate-200 font-semibold">{row.date}</td>
                                        <td className="p-2 border-r border-slate-200 text-right font-mono">{row.start_odometer || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 text-right font-mono">{row.finish_odometer || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 text-right font-mono font-bold text-slate-900">{row.comparative_mileage}</td>
                                        <td className="p-2 border-r border-slate-200 text-right font-mono font-black text-blue-900">{row.cumulative_mileage}</td>
                                        <td className="p-2 border-r border-slate-200">{row.on_time || '-'}</td>
                                        <td className="p-2 border-r border-slate-200">{row.off_time || '-'}</td>
                                        {report.header.is_owner_sheet && (
                                            <td className="p-2 border-r border-slate-200 font-medium">{row.lessee || '-'}</td>
                                        )}
                                        <td className="p-2 border-r border-slate-200 text-right font-semibold text-amber-900">{row.ot_hours || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 text-center">{row.ot_type || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 text-center font-bold">{row.night_out || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 text-right font-mono font-semibold">{row.pass || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 text-right">{row.garage_km || '-'}</td>
                                        <td className="p-2 border-r border-slate-200 font-medium">{row.driver_name || '-'}</td>
                                        <td className="p-2 truncate max-w-xs">
                                            {row.is_replacement_day ? (
                                                <span className="inline-flex items-center rounded px-1.5 py-0.5 text-[11px] font-semibold bg-amber-200 text-amber-900">
                                                    {row.remarks}
                                                </span>
                                            ) : (
                                                <span className="text-slate-500">{row.remarks || '-'}</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    {/* Summary Cards */}
                    <div className="grid gap-4 md:grid-cols-5">
                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase text-slate-500">Comparative Distance</span>
                            <p className="mt-1 text-2xl font-black text-slate-900">
                                {report.summary.total_comparative_mileage.toLocaleString(undefined, { maximumFractionDigits: 6 })} <span className="text-sm font-normal text-slate-500">km</span>
                            </p>
                            <span className="text-xs text-slate-500">Final Cumulative: {report.summary.final_cumulative_mileage.toLocaleString(undefined, { maximumFractionDigits: 6 })} km</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase text-slate-500">Contract Allowance</span>
                            <p className="mt-1 text-2xl font-black text-blue-900">
                                {report.summary.has_contract_allowance === false ? 'Unavailable' : `${report.summary.included_km.toLocaleString(undefined, { maximumFractionDigits: 6 })} km`}
                            </p>
                            <span className="text-xs text-slate-500">Terms Included Distance</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase text-slate-500">Excess Distance</span>
                            <p className={`mt-1 text-2xl font-black ${report.summary.excess_km > 0 ? 'text-rose-600' : 'text-emerald-600'}`}>
                                {report.summary.has_contract_allowance === false ? 'Unavailable' : `${report.summary.excess_km.toLocaleString(undefined, { maximumFractionDigits: 6 })} km`}
                            </p>
                            <span className="text-xs text-slate-500">Distance above the recorded allowance</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase text-slate-500">Overtime & Night Outs</span>
                            <p className="mt-1 text-2xl font-black text-amber-700">
                                {report.summary.total_ot_hours} <span className="text-sm font-normal text-slate-500">hrs</span>
                            </p>
                            <span className="text-xs text-slate-500">Night Out Halts: {report.summary.total_night_out}</span>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
                            <span className="text-xs font-semibold uppercase text-slate-500">Toll / Pass Total</span>
                            <p className="mt-1 text-2xl font-black text-slate-900">
                                {report.summary.total_pass}
                            </p>
                            <span className="text-xs text-slate-500">Recorded toll expenses</span>
                        </div>
                    </div>

                    {/* Signatures */}
                    <div className="rounded-xl border border-slate-200 bg-white p-6 shadow-sm">
                        <div className="grid grid-cols-3 gap-8 text-center text-xs text-slate-600">
                            <div>
                                <div className="border-t border-dashed border-slate-400 pt-2 font-bold uppercase text-slate-800">
                                    Driver's Signature
                                </div>
                                <span className="text-slate-400">Assigned Chauffeur</span>
                            </div>
                            <div>
                                <div className="border-t border-dashed border-slate-400 pt-2 font-bold uppercase text-slate-800">
                                    {report.header.signature_label ?? (report.header.is_owner_sheet ? 'Owner / Authorized Signature' : 'Customer Authorized Signature')}
                                </div>
                                <span className="text-slate-400">Authorized Representative</span>
                            </div>
                            <div>
                                <div className="border-t border-dashed border-slate-400 pt-2 font-bold uppercase text-slate-800">
                                    Management Verification
                                </div>
                                <span className="text-slate-400">AutoERP Fleet Control</span>
                            </div>
                        </div>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
