/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useEffect, useId, useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { fieldError, toApiError, type ApiError } from '@/shared/api/apiError';
import { Button, LinkButton } from '@/shared/components/Button';
import { useConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { DecimalInput } from '@/shared/components/DecimalInput';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Panel } from '@/shared/components/Panel';
import { Select } from '@/shared/components/Select';
import { useApi } from '@/shared/hooks/useApi';
import { notifySuccess } from '@/shared/notifications/appToast';
import { exportReportBlob } from '@/shared/utils/reportExport';
import { hasPaymentPermission, paymentPermissions } from '../paymentPermissions';
import { BANK_CHEQUE_PRESETS } from './bankChequePresets';
import { ChequePreviewCanvas } from './ChequePreviewCanvas';
import { createChequeTemplate, getChequeCalibrationUrl, getChequeTemplate, previewChequeTemplate, updateChequeTemplate } from './chequePrintApi';
import type { ChequeLayout, ChequeTemplate, ChequeTemplatePayload } from './chequePrintTypes';

const templateListPath = '/payments/cheque-templates';

const initialTemplate: ChequeTemplatePayload = {
    bank_name: '',
    template_name: '',
    page_width_mm: '210',
    page_height_mm: '99',
    date_x_mm: '155',
    date_y_mm: '12',
    payee_x_mm: '25',
    payee_y_mm: '34',
    amount_x_mm: '160',
    amount_y_mm: '45',
    amount_words_x_mm: '25',
    amount_words_y_mm: '55',
    font_size: '12',
    font_family: 'DejaVu Sans',
    is_default: false,
    is_active: true,
    metadata: { currency_code: 'LKR' },
};

const mainCoordinates = [
    ['date', 'Date', 'date_x_mm', 'date_y_mm'],
    ['payee', 'Payee', 'payee_x_mm', 'payee_y_mm'],
    ['amount', 'Amount in figures', 'amount_x_mm', 'amount_y_mm'],
    ['words-0', 'Amount in words', 'amount_words_x_mm', 'amount_words_y_mm'],
] as const;

const optionalCoordinates = [
    ['words-1', 'Amount in words, line 2', 'amount_words_line_2'],
    ['crossing', 'Crossing', 'crossing'],
    ['bearer', 'Bearer strike', 'bearer'],
    ['memo', 'Memo', 'memo'],
    ['signatory', 'Signatory label', 'signatory'],
] as const;

const presetReset = {
    signatory_text: null,
    signatory_x_mm: null,
    signatory_y_mm: null,
    payee_width_mm: null,
    amount_width_mm: null,
    amount_words_width_mm: null,
    amount_words_line_2_width_mm: null,
    clearing_band_mm: null,
};

const dateFormats = [
    ['d/m/Y', '28/11/2030'],
    ['m/d/Y', '11/28/2030'],
    ['Y-m-d', '2030-11-28'],
    ['d-m-Y', '28-11-2030'],
    ['d.m.Y', '28.11.2030'],
    ['dmY', '28112030'],
    ['mdY', '11282030'],
    ['Ymd', '20301128'],
    ['d M Y', '28 Nov 2030'],
].map(([value, label]) => ({ value, label }));

function templateForm(template: ChequeTemplatePayload, copying = false): ChequeTemplatePayload {
    const metadata = { ...template.metadata };
    delete metadata.calibration_fingerprint;
    if (metadata.amount_prefix == null) delete metadata.amount_prefix;
    if (metadata.amount_suffix == null) delete metadata.amount_suffix;
    return {
        bank_name: template.bank_name ?? '',
        template_name: copying ? `${template.template_name.slice(0, 248)} (copy)` : template.template_name,
        page_width_mm: template.page_width_mm,
        page_height_mm: template.page_height_mm,
        date_x_mm: template.date_x_mm,
        date_y_mm: template.date_y_mm,
        payee_x_mm: template.payee_x_mm,
        payee_y_mm: template.payee_y_mm,
        amount_x_mm: template.amount_x_mm,
        amount_y_mm: template.amount_y_mm,
        amount_words_x_mm: template.amount_words_x_mm,
        amount_words_y_mm: template.amount_words_y_mm,
        font_size: template.font_size,
        font_family: template.font_family,
        is_default: !copying && template.is_default,
        is_active: template.is_active,
        metadata,
    };
}

export default function ChequeTemplateFormPage() {
    const auth = useAuth();
    const { id } = useParams();
    const [query] = useSearchParams();
    const source = id ?? query.get('copy');
    const sourceId = Number(source);
    if (source !== null && (!Number.isSafeInteger(sourceId) || sourceId < 1)) {
        return <Panel title="Cheque template unavailable"><LinkButton to={templateListPath} variant="secondary">Back to templates</LinkButton></Panel>;
    }
    const workspace = `${auth.tenant?.id}/${auth.organizationUnit?.id}`;
    return source === null
        ? <ChequeTemplateEditor key={`${workspace}/new`} />
        : <LoadedChequeTemplate key={`${workspace}/${id ? 'edit' : 'copy'}-${sourceId}`} id={sourceId} copying={!id} />;
}

function LoadedChequeTemplate({ id, copying }: { id: number; copying: boolean }) {
    const auth = useAuth();
    const template = useApi((signal) => getChequeTemplate(id, signal), [id]);
    if (template.loading) return <LoadingState />;
    if (!template.data) {
        return (
            <Panel title="Cheque template unavailable">
                <ErrorAlert error={template.error} inline />
                <div className="mt-3 flex flex-wrap gap-2">
                    <Button variant="secondary" onClick={template.reload}>Retry</Button>
                    <LinkButton to={templateListPath} variant="secondary">Back to templates</LinkButton>
                </div>
            </Panel>
        );
    }
    if (!copying && auth.organizationUnit && template.data.organization_unit_id == null) {
        return (
            <Panel title="Shared cheque template" description="Copy this layout into your organization unit to edit it.">
                <div className="flex flex-wrap gap-2">
                    {hasPaymentPermission(auth, paymentPermissions.templatesCreate) && (
                        <LinkButton to={`${templateListPath}/create?copy=${id}`}>Copy template</LinkButton>
                    )}
                    <LinkButton to={templateListPath} variant="secondary">Back to templates</LinkButton>
                </div>
            </Panel>
        );
    }
    return <ChequeTemplateEditor source={template.data} copying={copying} reloadSource={template.reload} />;
}

function ChequeTemplateEditor({ source, copying = false, reloadSource }: { source?: ChequeTemplate; copying?: boolean; reloadSource?: () => void }) {
    const id = useId();
    const auth = useAuth();
    const navigate = useNavigate();
    const canView = hasPaymentPermission(auth, paymentPermissions.templatesView);
    const canEdit = canView && hasPaymentPermission(auth, paymentPermissions.templatesUpdate);
    const [record, setRecord] = useState(copying ? undefined : source);
    const [savedForm, setSavedForm] = useState(() => templateForm(source ?? initialTemplate, copying));
    const [form, setForm] = useState(savedForm);
    const [presetId, setPresetId] = useState('');
    const [activeField, setActiveField] = useState<string | null>(null);
    const [busy, setBusy] = useState<'save' | 'download' | 'confirm' | null>(null);
    const [error, setError] = useState<ApiError | null>(null);
    const [message, setMessage] = useState('');
    const [sampleVersion, setSampleVersion] = useState<number>();
    const [confirmed, setConfirmed] = useState(false);
    const { confirm, confirmDialog } = useConfirmDialog();

    const dirty = JSON.stringify(form) !== JSON.stringify(savedForm);
    const { bank_name, template_name, is_active, is_default, ...layout } = form;
    const layoutKey = JSON.stringify(layout);
    const [draft, setDraft] = useState<{ key: string; layout: ChequeLayout }>();
    const [previewError, setPreviewError] = useState<{ key: string; error: ApiError }>();
    const [retry, setRetry] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            void previewChequeTemplate(JSON.parse(layoutKey) as Partial<ChequeTemplatePayload>, controller.signal)
                .then((result) => {
                    if (controller.signal.aborted) return;
                    setDraft({ key: layoutKey, layout: result });
                    setPreviewError(undefined);
                })
                .catch((requestError: unknown) => {
                    if (!controller.signal.aborted) setPreviewError({ key: layoutKey, error: toApiError(requestError) });
                });
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [layoutKey, retry]);

    const currentError = previewError?.key === layoutKey ? previewError.error : null;
    const currentLayout = draft?.key === layoutKey && !currentError ? draft.layout : null;
    const locked = Boolean(record && !canEdit);
    const calibrationReady = canEdit && record && !dirty && currentLayout?.errors.length === 0;
    const sampleDownloaded = Boolean(calibrationReady && record && sampleVersion === record.row_version);
    const getError = (key: string) => fieldError(error, key) ?? fieldError(currentError, key);

    function change<Key extends keyof ChequeTemplatePayload>(key: Key, value: ChequeTemplatePayload[Key]) {
        setForm((current) => ({ ...current, [key]: value }));
        setError(null);
        setMessage('');
        setConfirmed(false);
    }

    function changeMeta(key: string, value: unknown) {
        change('metadata', { ...form.metadata, [key]: value });
    }

    async function applyPreset() {
        const preset = BANK_CHEQUE_PRESETS.find(({ id }) => id === presetId);
        if (!preset || (dirty && !await confirm({
            title: 'Replace unsaved settings?',
            message: 'Applying this preset replaces the current template settings.',
            confirmLabel: 'Apply preset',
        }))) return;

        const { metadata, ...settings } = templateForm(preset.payload);
        setForm({
            ...settings,
            is_default,
            is_active,
            metadata: {
                ...form.metadata,
                ...presetReset,
                ...metadata,
                crossing_type: 'none',
                bearer_strike_through: false,
                memo_x_mm: null,
                memo_y_mm: null,
            },
        });
        setError(null);
        setMessage('');
        setConfirmed(false);
    }

    async function save(confirmCalibration = false) {
        if (busy || locked || (confirmCalibration && (!confirmed || !sampleDownloaded))) return;
        setBusy(confirmCalibration ? 'confirm' : 'save');
        setError(null);
        setMessage('');
        try {
            const saved = record
                ? await updateChequeTemplate(record.id, confirmCalibration
                    ? { expected_version: record.row_version, confirm_calibration: true }
                    : { ...form, expected_version: record.row_version })
                : await createChequeTemplate(form);
            const nextForm = templateForm(saved);
            setRecord(saved);
            setSavedForm(nextForm);
            setForm(nextForm);
            setConfirmed(false);
            setSampleVersion(undefined);
            setMessage(confirmCalibration ? 'Calibration confirmed.' : 'Template saved.');
            if (!record && canEdit) {
                notifySuccess('Template saved.');
                navigate(`${templateListPath}/${saved.id}/edit`, { replace: true });
            }
        } catch (requestError) {
            setError(toApiError(requestError));
        } finally {
            setBusy(null);
        }
    }

    async function downloadCalibration() {
        if (!calibrationReady || !record || busy) return;
        setBusy('download');
        setError(null);
        try {
            await exportReportBlob({
                url: getChequeCalibrationUrl(record.id),
                format: 'pdf',
                params: { expected_version: record.row_version },
            });
            setSampleVersion(record.row_version);
        } catch (requestError) {
            setSampleVersion(undefined);
            setConfirmed(false);
            setError(toApiError(requestError));
        } finally {
            setBusy(null);
        }
    }

    async function discardAnd(continueAction: () => void) {
        if (!dirty || await confirm({
            title: 'Discard unsaved changes?',
            message: 'Changes to this cheque template will be lost.',
            confirmLabel: 'Discard changes',
        })) continueAction();
    }

    function editField(key: string) {
        const input = document.getElementById(`${id}-${key}`);
        const section = input?.closest('details');
        if (section) section.open = true;
        input?.focus();
        input?.scrollIntoView?.({ block: 'center' });
    }

    function metaDecimal(key: string, label: string, options: { id?: string; group?: string; hint?: string; placeholder?: string } = {}) {
        return (
            <DecimalInput
                key={key}
                id={options.id}
                label={label}
                hint={options.hint}
                placeholder={options.placeholder}
                value={String(form.metadata?.[key] ?? '')}
                error={getError(`metadata.${key}`)}
                onFocus={options.group ? () => setActiveField(options.group ?? null) : undefined}
                onChange={(event) => changeMeta(key, event.target.value || null)}
            />
        );
    }
    return (
        <div className="min-w-0 space-y-4 print:hidden">
            <ContentHeader
                title={locked ? 'Cheque template saved' : record ? 'Edit cheque template' : copying ? 'Copy cheque template' : 'New cheque template'}
                description="Measure from the top-left edge of the detached cheque leaf."
                actions={canView ? <Button variant="secondary" disabled={busy !== null} onClick={() => void discardAnd(() => navigate(templateListPath))}>Back to templates</Button> : undefined}
            />
            {message && <p role="status" className="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800">{message}</p>}
            <ErrorAlert error={error} inline />
            {error?.status === 409 && reloadSource && (
                <Button variant="secondary" onClick={() => void discardAnd(reloadSource)}>Reload saved template</Button>
            )}
            {locked ? (
                <Panel title={record?.template_name} description="An operator with template editing access can download and confirm calibration.">
                    {canView && <LinkButton to={templateListPath} variant="secondary">View templates</LinkButton>}
                </Panel>
            ) : (
                <form onSubmit={(event) => { event.preventDefault(); void save(); }}>
                    <div className="grid min-w-0 items-start gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                        <div id={`${id}-preview`} className="min-w-0 scroll-mt-20 xl:sticky xl:top-20 xl:col-start-2 xl:row-start-1">
                            <Panel title="Live Cheque Layout Preview" description="Calibration sample · Preview only" className="space-y-3">
                                {draft ? (
                                    <ChequePreviewCanvas layout={draft.layout} label="Cheque calibration sample" activeField={activeField} onSelectField={busy ? undefined : editField} />
                                ) : (
                                    <div className="rounded-lg border border-slate-200 bg-slate-50 p-6 text-sm text-slate-600">
                                        {currentError ? 'Preview unavailable.' : 'Preparing calibration sample…'}
                                    </div>
                                )}
                                {currentError ? (
                                    <div role="alert" className="space-y-2 rounded-lg bg-rose-50 p-3 text-sm text-rose-800">
                                        <p>{draft && 'Showing the last available sample. '}{currentError.message}</p>
                                        {Object.keys(currentError.fields).length > 0 && (
                                            <ul className="list-disc space-y-1 pl-5">
                                                {Object.entries(currentError.fields).map(([key, messages]) => (
                                                    <li key={key}><span className="font-medium">{key.replace(/^metadata\./, '').replaceAll('_', ' ')}.</span> {messages.join(' ')}</li>
                                                ))}
                                            </ul>
                                        )}
                                        {Object.keys(currentError.fields).length === 0 && (
                                            <Button size="sm" variant="secondary" onClick={() => setRetry((value) => value + 1)}>Retry preview</Button>
                                        )}
                                    </div>
                                ) : !currentLayout && draft ? (
                                    <p role="status" className="text-xs text-slate-600">Updating sample…</p>
                                ) : null}
                                {currentLayout && currentLayout.errors.length > 0 && (
                                    <div role="status" className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
                                        <p className="font-semibold">Resolve these issues before calibration</p>
                                        <ul className="mt-1 list-disc space-y-1 pl-5">
                                            {currentLayout.errors.map((issue) => <li key={issue}>{issue}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {draft && <p className="text-xs text-slate-600">Select a printed field to focus its position input.</p>}
                            </Panel>
                        </div>

                        <fieldset className="min-w-0 space-y-4 xl:col-start-1 xl:row-start-1" disabled={busy !== null}>
                            <Panel title="Template settings">
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <Input label="Template name" required maxLength={255} value={template_name} error={getError('template_name')} onChange={(event) => change('template_name', event.target.value)} />
                                    <Input label="Bank name" maxLength={255} value={bank_name ?? ''} error={getError('bank_name')} onChange={(event) => change('bank_name', event.target.value)} />
                                    <DecimalInput label="Cheque width (mm)" required maxFractionDigits={3} value={form.page_width_mm} error={getError('page_width_mm')} onChange={(event) => change('page_width_mm', event.target.value)} />
                                    <DecimalInput label="Cheque height (mm)" required maxFractionDigits={3} value={form.page_height_mm} error={getError('page_height_mm')} onChange={(event) => change('page_height_mm', event.target.value)} />
                                    <Input label="Stock currency" maxLength={3} value={form.metadata?.currency_code ?? ''} placeholder="LKR" error={getError('metadata.currency_code')} onChange={(event) => changeMeta('currency_code', event.target.value.toUpperCase())} />
                                    <DecimalInput label="Font size (pt)" required maxFractionDigits={2} value={form.font_size} error={getError('font_size')} onChange={(event) => change('font_size', event.target.value)} />
                                </div>
                                <div className="mt-4 flex flex-wrap gap-4 text-sm">
                                    <label className="flex items-center gap-2">
                                        <input type="checkbox" checked={is_active} onChange={(event) => {
                                            const active = event.target.checked;
                                            setForm((current) => ({ ...current, is_active: active, is_default: active && current.is_default }));
                                            setMessage('');
                                            setConfirmed(false);
                                        }} />
                                        Active
                                    </label>
                                    <label className="flex items-center gap-2">
                                        <input type="checkbox" checked={is_default} disabled={!is_active} onChange={(event) => change('is_default', event.target.checked)} />
                                        Default template
                                    </label>
                                </div>
                                <details className="mt-4 border-t border-slate-200 pt-3">
                                    <summary className="cursor-pointer text-sm font-semibold text-slate-700">Start from a bank preset</summary>
                                    <div className="mt-3 space-y-2">
                                        <Select label="Approximate bank layout" value={presetId} options={BANK_CHEQUE_PRESETS.map((preset) => ({ value: preset.id, label: preset.label }))} hint="Measure and calibrate against your own bank stock." onChange={(event) => setPresetId(event.target.value)} />
                                        <Button variant="secondary" size="sm" disabled={!presetId} onClick={() => void applyPreset()}>Apply preset</Button>
                                    </div>
                                </details>
                            </Panel>

                            <Panel title="Field positions" description="X measures right from the left edge. Y measures down from the top edge.">
                                <div className="space-y-3">
                                    {mainCoordinates.map(([group, label, x, y]) => (
                                        <div key={group} className="grid grid-cols-2 gap-2 sm:grid-cols-3 sm:items-start">
                                            <span className="col-span-2 text-sm font-medium text-slate-700 sm:col-span-1 sm:pt-2.5">{label}</span>
                                            {([x, y] as const).map((key, index) => (
                                                <DecimalInput
                                                    key={key}
                                                    id={index === 0 ? `${id}-${group}` : undefined}
                                                    aria-label={`${label} ${index === 0 ? 'X' : 'Y'} (mm)`}
                                                    placeholder={index === 0 ? 'X (mm)' : 'Y (mm)'}
                                                    required
                                                    maxFractionDigits={3}
                                                    value={form[key]}
                                                    error={getError(key)}
                                                    onFocus={() => setActiveField(group)}
                                                    onChange={(event) => change(key, event.target.value)}
                                                />
                                            ))}
                                        </div>
                                    ))}
                                    <p className="text-xs text-slate-600">Use the leaf number already printed on bank stock.</p>
                                </div>
                            </Panel>
                            <Panel title="Layout options">
                                <details>
                                    <summary className="cursor-pointer text-sm font-semibold text-slate-700">Date, amounts and font</summary>
                                    <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                        <Select label="Date format" value={form.metadata?.date_format ?? 'd/m/Y'} placeholder={null} options={dateFormats} error={getError('metadata.date_format')} onChange={(event) => changeMeta('date_format', event.target.value)} />
                                        {metaDecimal('date_letter_spacing', 'Date box pitch (mm)', { group: 'date', hint: 'Distance between digit origins. Leave blank for a continuous date.' })}
                                        <Input label="Amount prefix" value={form.metadata?.amount_prefix ?? '**'} maxLength={20} error={getError('metadata.amount_prefix')} onChange={(event) => changeMeta('amount_prefix', event.target.value)} />
                                        <Input label="Amount suffix" value={form.metadata?.amount_suffix ?? '**'} maxLength={20} error={getError('metadata.amount_suffix')} onChange={(event) => changeMeta('amount_suffix', event.target.value)} />
                                        <Select
                                            label="Amount words case"
                                            value={form.metadata?.amount_words_case ?? 'title'}
                                            placeholder={null}
                                            options={[{ value: 'title', label: 'Title case' }, { value: 'upper', label: 'UPPERCASE' }]}
                                            onChange={(event) => changeMeta('amount_words_case', event.target.value)}
                                        />
                                        <Select
                                            label="Print font"
                                            value={form.font_family || 'DejaVu Sans'}
                                            placeholder={null}
                                            options={[...new Set(['DejaVu Sans', 'DejaVu Serif', 'DejaVu Sans Mono', 'Courier', 'Times', ...(form.font_family ? [form.font_family] : [])])].map((font) => ({
                                                value: font,
                                                label: /^(Arial|Helvetica)$/i.test(font) ? `DejaVu Sans (saved as ${font})` : font,
                                            }))}
                                            error={getError('font_family')}
                                            onChange={(event) => change('font_family', event.target.value)}
                                        />
                                    </div>
                                </details>
                                <details className="mt-3 border-t border-slate-200 pt-3">
                                    <summary className="cursor-pointer text-sm font-semibold text-slate-700">Additional printed fields</summary>
                                    <div className="mt-3 flex flex-wrap items-end gap-3">
                                        <Select
                                            label="Payee crossing"
                                            value={form.metadata?.crossing_type ?? 'none'}
                                            placeholder={null}
                                            options={[
                                                { value: 'none', label: 'None' },
                                                { value: 'ac_payee', label: 'A/C Payee Only' },
                                                { value: 'not_negotiable', label: 'Not Negotiable' },
                                            ]}
                                            onChange={(event) => changeMeta('crossing_type', event.target.value)}
                                        />
                                        <label className="flex min-h-10 items-center gap-2 text-sm">
                                            <input type="checkbox" checked={Boolean(form.metadata?.bearer_strike_through)} onChange={(event) => changeMeta('bearer_strike_through', event.target.checked)} />
                                            Strike through “Or Bearer”
                                        </label>
                                    </div>
                                    <div className="mt-3 grid gap-3">
                                        <Input label="Signatory label" value={form.metadata?.signatory_text ?? ''} maxLength={255} hint="Enter both coordinates to print this label." error={getError('metadata.signatory_text')} onChange={(event) => changeMeta('signatory_text', event.target.value)} />
                                        {optionalCoordinates.map(([group, label, key]) => (
                                            <div key={group} className="grid grid-cols-2 gap-2">
                                                {metaDecimal(`${key}_x_mm`, `${label} X (mm)`, { id: `${id}-${group}`, group })}
                                                {metaDecimal(`${key}_y_mm`, `${label} Y (mm)`, { group })}
                                            </div>
                                        ))}
                                        <p className="text-xs text-slate-600">Enter both memo coordinates to print the payment reference. Leave crossing, bearer or line 2 positions blank to use their defaults.</p>
                                    </div>
                                </details>
                                <details className="mt-3 border-t border-slate-200 pt-3">
                                    <summary className="cursor-pointer text-sm font-semibold text-slate-700">Field widths and printer offsets</summary>
                                    <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                        {metaDecimal('payee_width_mm', 'Payee width (mm)')}
                                        {metaDecimal('amount_width_mm', 'Amount box width (mm)')}
                                        {metaDecimal('amount_words_width_mm', 'Amount words, line 1 width (mm)')}
                                        {metaDecimal('amount_words_line_2_width_mm', 'Amount words, line 2 width (mm)')}
                                        {metaDecimal('clearing_band_mm', 'Reserved bottom band (mm)', { placeholder: '16' })}
                                        {metaDecimal('printer_offset_x_mm', 'Printer offset X (mm)', { hint: 'Positive moves right.' })}
                                        {metaDecimal('printer_offset_y_mm', 'Printer offset Y (mm)', { hint: 'Positive moves down.' })}
                                    </div>
                                </details>
                            </Panel>

                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <a className="text-sm font-medium text-blue-700 underline xl:hidden" href={`#${id}-preview`}>Back to preview</a>
                                <Button type="submit" className="ml-auto" loading={busy === 'save'} disabled={Boolean(record && !dirty)}>
                                    {record ? 'Save changes' : 'Create template'}
                                </Button>
                            </div>

                            <Panel title="Physical calibration">
                                <div className="space-y-3 text-sm text-slate-700">
                                    <p>{record?.is_calibrated && !dirty ? 'The saved layout is calibrated.' : 'Save the layout and resolve any preview issues to download its calibration PDF.'}</p>
                                    {canEdit && (
                                        <>
                                            <Button variant="secondary" disabled={!calibrationReady} loading={busy === 'download'} onClick={() => void downloadCalibration()}>Download calibration PDF</Button>
                                            <p>Print on plain paper at actual size (100%). {currentLayout && currentLayout.width >= 60 ? 'Measure the 50 mm reference line' : 'Measure the sample dimensions'} and align the sample with the bank leaf.</p>
                                            <label className="flex items-start gap-2">
                                                <input type="checkbox" checked={sampleDownloaded && confirmed} disabled={!sampleDownloaded || !bank_name?.trim() || !form.metadata?.currency_code} onChange={(event) => setConfirmed(event.target.checked)} />
                                                I verified this saved layout against the bank stock and printer.
                                            </label>
                                            {sampleDownloaded && (!bank_name?.trim() || !form.metadata?.currency_code) && <p>Save the bank name and stock currency before confirming calibration.</p>}
                                            <Button disabled={!sampleDownloaded || !confirmed} loading={busy === 'confirm'} onClick={() => void save(true)}>Confirm calibration</Button>
                                        </>
                                    )}
                                </div>
                            </Panel>
                        </fieldset>
                    </div>
                </form>
            )}
            {confirmDialog}
        </div>
    );
}
