/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useState } from 'react';
import { Link } from 'react-router-dom';
import { useAuth } from '@/modules/auth/AuthProvider';
import { toApiError, type ApiError } from '@/shared/api/apiError';
import { LinkButton } from '@/shared/components/Button';
import { ConfirmDialog } from '@/shared/components/ConfirmDialog';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { DataTable, type DataColumn } from '@/shared/components/DataTable';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { Input } from '@/shared/components/Input';
import { LoadingState } from '@/shared/components/LoadingState';
import { Pagination } from '@/shared/components/Pagination';
import { StatusBadge } from '@/shared/components/StatusBadge';
import { useApi } from '@/shared/hooks/useApi';
import { deleteChequeTemplate, listChequeTemplates } from './chequePrintApi';
import type { ChequeTemplate } from './chequePrintTypes';
import { hasPaymentPermission, paymentPermissions } from '../paymentPermissions';

export default function ChequeTemplateListPage() {
    const auth = useAuth();
    return <ChequeTemplateList key={`${auth.tenant?.id}/${auth.organizationUnit?.id}`} />;
}

function ChequeTemplateList() {
    const auth = useAuth();
    const canCreate = hasPaymentPermission(auth, paymentPermissions.templatesCreate);
    const canUpdate = hasPaymentPermission(auth, paymentPermissions.templatesUpdate);
    const canDelete = hasPaymentPermission(auth, paymentPermissions.templatesDelete);
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);
    const templates = useApi((signal) => listChequeTemplates({ search: search.trim() || undefined, page }, signal), [search.trim(), page]);
    const [deleting, setDeleting] = useState<ChequeTemplate | null>(null);
    const [busy, setBusy] = useState(false);
    const [actionError, setActionError] = useState<ApiError | null>(null);

    const rows = templates.data?.data ?? [];
    const isShared = (row: ChequeTemplate) => row.organization_unit_id == null && Boolean(auth.organizationUnit);

    const columns: DataColumn<ChequeTemplate>[] = [
        {
            key: 'template',
            header: 'Template',
            render: (row) => (
                <div>
                    <div className="flex items-center gap-2">
                        <span className="font-semibold text-slate-900">{row.template_name}</span>
                        {row.is_default && (
                            <span className="inline-flex items-center rounded-full bg-blue-50 px-2 py-0.5 text-xs font-medium text-blue-700 ring-1 ring-inset ring-blue-700/10">
                                Default
                            </span>
                        )}
                    </div>
                    <span className="block text-xs text-slate-500">{row.bank_name || 'Bank not specified'}</span>
                </div>
            ),
        },
        {
            key: 'page',
            header: 'Page dimensions',
            render: (row) => (
                <span className="text-sm text-slate-700 font-mono">
                    {row.page_width_mm} &times; {row.page_height_mm} mm
                </span>
            ),
        },
        {
            key: 'font',
            header: 'Typography',
            render: (row) => (
                <span className="text-sm text-slate-600">
                    {row.print_font ?? row.font_family ?? 'DejaVu Sans'} &bull; {row.font_size}pt
                </span>
            ),
        },
        {
            key: 'features',
            header: 'Features',
            render: (row) => {
                const meta = row.metadata ?? {};
                const tags: string[] = [];
                if (meta.crossing_type && meta.crossing_type !== 'none') tags.push('Crossing');
                if (meta.bearer_strike_through) tags.push('Bearer strike');
                if (Number(meta.date_letter_spacing) > 0) tags.push('Boxed date');
                return (
                    <span className="text-xs text-slate-500">
                        {tags.length > 0 ? tags.join(', ') : 'Standard'}
                    </span>
                );
            },
        },
        {
            key: 'status',
            header: 'Status',
            render: (row) => (
                <div className="space-y-1">
                    <StatusBadge status={row.is_active ? 'active' : 'inactive'} />
                    <p className="text-xs text-slate-600">{row.is_calibrated ? 'Calibrated' : 'Calibration required'}</p>
                </div>
            ),
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            mobile: false,
            render: (row) => (
                <div className="flex flex-wrap items-center gap-3 sm:justify-end">
                    {(isShared(row) ? canCreate : canUpdate) && <Link
                        className="font-semibold text-blue-600 hover:text-blue-800 hover:underline"
                        to={isShared(row) ? `/payments/cheque-templates/create?copy=${row.id}` : `/payments/cheque-templates/${row.id}/edit`}
                    >
                        {isShared(row) ? 'Copy' : 'Edit'}
                    </Link>}
                    {!isShared(row) && canDelete && (row.can_delete !== false && !row.is_default ? (
                        <button
                            type="button"
                            className="font-semibold text-rose-700 hover:text-rose-900 hover:underline"
                            onClick={() => setDeleting(row)}
                        >
                            Delete
                        </button>
                    ) : (
                        <span
                            className="text-xs text-slate-400 italic cursor-not-allowed"
                            title={row.is_default ? 'Default template cannot be deleted' : 'Template has print history; deactivate instead'}
                        >
                            Locked
                        </span>
                    ))}
                </div>
            ),
        },
    ];

    async function remove() {
        if (!deleting) return;
        setBusy(true);
        setActionError(null);
        try {
            await deleteChequeTemplate(deleting.id, deleting.row_version);
            setDeleting(null);
            templates.reload();
        } catch (error) {
            setActionError(toApiError(error));
        } finally {
            setBusy(false);
        }
    }

    return (
        <>
            <ContentHeader
                title="Cheque templates"
                description="Manage bank-specific cheque dimensions, millimeter alignments, and print configurations."
                actions={canCreate && <LinkButton to="/payments/cheque-templates/create">New template</LinkButton>}
            />
            <ErrorAlert error={actionError ?? templates.error} inline />

            <div className="mb-4 max-w-sm">
                <Input
                    label="Search templates or banks"
                    maxLength={100}
                    value={search}
                    onChange={(e) => { setSearch(e.target.value); setPage(1); }}
                />
            </div>

            {templates.loading ? (
                <LoadingState />
            ) : !templates.error && (
                <DataTable
                    rows={rows}
                    columns={columns}
                    rowKey={(row) => row.id}
                    mobileActions={canCreate || canUpdate || canDelete ? columns.find((column) => column.key === 'actions')?.render : undefined}
                    emptyMessage={search.trim() ? 'No cheque templates match this search.' : 'No cheque templates have been configured.'}
                />
            )}
            <Pagination meta={templates.data?.meta} onPageChange={setPage} />

            <ConfirmDialog
                open={Boolean(deleting)}
                title="Delete cheque template"
                message={`Delete template "${deleting?.template_name}"? Templates with recorded print history cannot be deleted and must be deactivated instead.`}
                confirmLabel="Delete"
                loading={busy}
                onCancel={() => !busy && setDeleting(null)}
                onConfirm={() => void remove()}
            />
        </>
    );
}
