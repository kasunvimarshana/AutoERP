import { useState } from 'react';
import { useParams } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTime } from '@/shared/utils/businessDate';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { hasPaymentPermission, paymentPermissions } from '../paymentPermissions';
import { ChequePreviewCanvas } from './ChequePreviewCanvas';
import { getChequeExportUrl, listChequePrintLogs, listChequePrintTemplates, markChequePrinted, previewCheque } from './chequePrintApi';

export default function ChequePrintPreviewPage() {
    const { paymentId, lineId } = useParams();
    return <ChequePrintWorkspace key={`${paymentId}/${lineId}`} paymentId={Number(paymentId)} lineId={Number(lineId)} />;
}

function ChequePrintWorkspace({ paymentId, lineId }: { paymentId: number; lineId: number }) {
    const auth = useAuth();
    const canPrint = hasPaymentPermission(auth, paymentPermissions.chequesPrint);
    const canEdit = hasPaymentPermission(auth, paymentPermissions.templatesView)
        && hasPaymentPermission(auth, paymentPermissions.templatesUpdate);
    const canCopy = hasPaymentPermission(auth, paymentPermissions.templatesView)
        && hasPaymentPermission(auth, paymentPermissions.templatesCreate);
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const [historyPage, setHistoryPage] = useState(1);
    const [templateId, setTemplateId] = useState<number | null>(null);
    const [confirmedToken, setConfirmedToken] = useState<string | null>(null);
    const [openedToken, setOpenedToken] = useState<string | null>(null);
    const [notes, setNotes] = useState('');
    const [busy, setBusy] = useState(false);
    const [actionError, setActionError] = useState<ApiError | null>(null);
    const [message, setMessage] = useState('');

    const templates = useApi((signal) => listChequePrintTemplates(search, page, signal), [search, page]);
    const rows = templates.data?.data ?? [];
    const preview = useApi(
        (signal) => previewCheque(paymentId, lineId, templateId ?? undefined, signal),
        [paymentId, lineId, templateId],
        templateId !== null || rows.length > 0,
    );
    const history = useApi((signal) => listChequePrintLogs(paymentId, lineId, historyPage, signal), [paymentId, lineId, historyPage]);
    const selected = preview.data && (templateId === null || preview.data.template.id === templateId) ? preview.data : null;
    const template = selected?.template;
    const payment = selected?.payment;
    const token = selected?.print_token;
    const blockers = selected?.print_blockers ?? [];
    const ready = Boolean(canPrint && token && confirmedToken === token && !preview.loading
        && blockers.length === 0 && (!payment?.is_reprint || notes.trim() !== ''));
    const templateOptions = template && !rows.some((row) => row.id === template.id) ? [template, ...rows] : rows;
    const operator = payment?.last_printed_by_name;

    async function openPrintDocument(format: 'print' | 'pdf') {
        if (!ready || !template || !token) return;
        setBusy(true);
        setActionError(null);
        setMessage('');
        try {
            await exportReportBlob({
                url: getChequeExportUrl(paymentId, lineId, format, template.id),
                format,
                params: { print_token: token, reprint_acknowledged: payment?.is_reprint ? 1 : undefined },
            });
            setOpenedToken(token);
        } catch (error) {
            setActionError(toApiError(error));
            preview.reload();
        } finally {
            setBusy(false);
        }
    }

    async function recordPrinted() {
        if (!ready || !template || !token || openedToken !== token) return;
        setBusy(true);
        setActionError(null);
        setMessage('');
        try {
            const log = await markChequePrinted(paymentId, lineId, template.id, token, notes.trim());
            setMessage(`Cheque recorded as printed at ${formatBusinessDateTime(log.printed_at)}.`);
            setOpenedToken(null);
            setConfirmedToken(null);
            setNotes('');
            setHistoryPage(1);
            history.reload();
            preview.reload();
        } catch (error) {
            setActionError(toApiError(error));
            preview.reload();
        } finally {
            setBusy(false);
        }
    }

    return (
        <div className="space-y-4">
            <ContentHeader
                title="Cheque preview and print"
                description={payment && `${payment.payment_number} · ${payment.payee_name} · ${payment.currency_code ?? ''} ${payment.formatted_amount ?? payment.amount}`}
                actions={<LinkButton to={`/payments/${paymentId}`} variant="secondary">Back to payment</LinkButton>}
            />
            <ErrorAlert error={actionError ?? templates.error ?? preview.error} />
            {message && <p role="status" className="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{message}</p>}
            <Panel title="Cheque template">
                <div className="grid gap-3 sm:grid-cols-2">
                    <Input
                        label="Find templates"
                        value={search}
                        onChange={(event) => { setSearch(event.target.value); setPage(1); }}
                    />
                    <Select
                        label="Cheque template"
                        value={templateId ?? template?.id ?? ''}
                        options={[
                            { value: '', label: 'Select a template' },
                            ...templateOptions.map((row) => ({
                                value: String(row.id),
                                label: [row.bank_name, row.template_name, row.is_calibrated ? 'Calibrated' : 'Calibration required'].filter(Boolean).join(' · '),
                            })),
                        ]}
                        onChange={(event) => {
                            setTemplateId(event.target.value ? Number(event.target.value) : null);
                            setOpenedToken(null);
                            setConfirmedToken(null);
                            setNotes('');
                            setActionError(null);
                        }}
                    />
                </div>
                <Pagination meta={templates.data?.meta} onPageChange={setPage} />
                {!templates.loading && rows.length === 0 && !template && <p className="text-sm text-slate-600">No active templates match this search.</p>}
                {template && (template.organization_unit_id == null ? canCopy : canEdit) && (
                    <LinkButton
                        variant="secondary"
                        to={template.organization_unit_id == null ? `/payments/cheque-templates/create?copy=${template.id}` : `/payments/cheque-templates/${template.id}/edit`}
                    >
                        {template.organization_unit_id == null ? 'Copy template' : 'Edit template'}
                    </LinkButton>
                )}
            </Panel>
            {(templates.loading || preview.loading) && <LoadingState />}
            {selected && template && payment && (
                <>
                    <p className="text-sm text-slate-700">
                        Cheque {payment.cheque_number} · {payment.formatted_cheque_date ?? payment.cheque_date}
                        {payment.external_bank_name && ` · Recorded bank ${payment.external_bank_name}${payment.external_bank_branch ? ` (${payment.external_bank_branch})` : ''}`}
                    </p>
                    <div className="overflow-auto rounded-xl border border-slate-300 bg-slate-100 p-4">
                        <ChequePreviewCanvas payment={payment} template={template} layout={selected.layout} />
                    </div>
                    {blockers.length > 0 && (
                        <div role="alert" className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                            <strong>Printing unavailable</strong>
                            <ul className="list-disc pl-5">{blockers.map((blocker) => <li key={blocker}>{blocker}</li>)}</ul>
                        </div>
                    )}
                    {payment.is_reprint && (
                        <p className="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                            Reprint review. {payment.print_count
                                ? `Recorded as printed ${payment.print_count} time(s). Last confirmation ${formatBusinessDateTime(payment.last_printed_at ?? '')}${operator ? ` by ${operator}` : ''}.`
                                : 'This cheque is already marked issued.'}
                        </p>
                    )}
                    {canPrint && blockers.length === 0 && (
                        <Panel title="Print on bank stationery">
                            <div className="space-y-3 text-sm">
                                <p>Use the calibrated printer and feed orientation. Print one copy at actual size (100%). Verify the result before signing or releasing the cheque.</p>
                                <label className="flex items-start gap-2">
                                    <input
                                        type="checkbox"
                                        disabled={!token || busy}
                                        checked={Boolean(token && confirmedToken === token)}
                                        onChange={(event) => setConfirmedToken(event.target.checked ? token ?? null : null)}
                                    />
                                    <span>I checked that the stock matches {template.bank_name || template.template_name} and that the leaf number is {payment.cheque_number}.</span>
                                </label>
                                <Input
                                    label={payment.is_reprint ? 'Reprint reason (required)' : 'Print notes (optional)'}
                                    value={notes}
                                    maxLength={2000}
                                    onChange={(event) => setNotes(event.target.value)}
                                />
                                <div className="flex flex-wrap gap-2">
                                    <Button variant="secondary" disabled={!ready || busy} onClick={() => void openPrintDocument('print')}>
                                        Open print layout
                                    </Button>
                                    <Button variant="secondary" disabled={!ready || busy} onClick={() => void openPrintDocument('pdf')}>
                                        Download print PDF
                                    </Button>
                                    <Button disabled={!ready || busy || openedToken !== token} onClick={() => void recordPrinted()}>
                                        Confirm physical print
                                    </Button>
                                </div>
                            </div>
                        </Panel>
                    )}
                </>
            )}
            <details className="rounded-lg border border-slate-200 p-3">
                <summary className="cursor-pointer font-medium">Print history</summary>
                <ErrorAlert error={history.error} />
                {history.loading && <LoadingState />}
                {history.data?.data.length === 0 && <p className="mt-2 text-sm">No print confirmations recorded.</p>}
                <ul className="mt-2 space-y-2 text-sm">
                    {history.data?.data.map((log) => (
                        <li key={log.id}>
                            {formatBusinessDateTime(log.printed_at)} · {log.printed_by_name || 'Operator unavailable'} · {log.cheque_template_name || 'Template unavailable'} · {log.print_status}
                            {log.notes && <p className="whitespace-pre-wrap text-slate-600">{log.notes}</p>}
                        </li>
                    ))}
                </ul>
                <Pagination meta={history.data?.meta} onPageChange={setHistoryPage} />
            </details>
        </div>
    );
}
