/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useLocation, useParams } from 'react-router-dom';
import { Button, LinkButton } from '@/shared/components/Button';
import { ContentHeader } from '@/shared/components/ContentHeader';
import { DetailGrid } from '@/shared/components/DetailGrid';
import { ErrorAlert } from '@/shared/components/ErrorAlert';
import { LoadingState } from '@/shared/components/LoadingState';
import { Panel } from '@/shared/components/Panel';
import { useApi } from '@/shared/hooks/useApi';
import { formatBusinessDateTimeWithSeconds } from '@/shared/utils/businessDate';
import { auditApi } from './auditApi';
import { parseAuditId, useTenantAuditScopeKey } from './auditNavigation';

export default function AuditLogDetailPage() {
    const { id } = useParams();
    const { search } = useLocation();
    const scope = useTenantAuditScopeKey();
    return <AuditLogDetail key={JSON.stringify([scope, id])} auditId={parseAuditId(id)} search={search} />;
}

function AuditLogDetail({ auditId, search }: { auditId: number | null; search: string }) {
    const request = useApi((signal) => auditApi.get(auditId ?? 0, signal), [auditId], auditId !== null);
    const record = request.data;
    const back = <LinkButton variant="secondary" to={{ pathname: '/administration/audit-logs', search }}>Back to audit logs</LinkButton>;

    if (auditId === null) {
        return (
            <>
                <ContentHeader
                    title="Audit Log Detail"
                    description="The requested audit-log identifier is invalid."
                    actions={back}
                />
                <Panel title="Invalid audit log">
                    <p className="text-sm text-slate-600">Open an audit record from the audit-log list.</p>
                </Panel>
            </>
        );
    }

    return (
        <>
            <ContentHeader
                title={record?.event_name ?? 'Audit Log Detail'}
                description="Immutable event evidence. Sensitive payloads are visible only with the dedicated permission."
                actions={back}
            />
            <ErrorAlert error={request.error} title="Unable to load audit event" inline />
            {request.loading ? <LoadingState label="Loading audit event..." /> : request.error ? (
                <Button className="mt-3" variant="secondary" onClick={request.reload}>Retry</Button>
            ) : record ? (
                <div className="space-y-5">
                    <Panel title="Event">
                        <DetailGrid items={[
                            { label: 'Event UUID', value: <span className="break-all font-mono text-xs">{record.event_uuid}</span> },
                            { label: 'Category', value: record.event_category },
                            { label: 'Event name', value: record.event_name },
                            { label: 'Occurred', value: formatDateTime(record.occurred_at) },
                            { label: 'Recorded', value: formatDateTime(record.recorded_at) },
                            { label: 'Source module', value: record.source_module },
                        ]} />
                    </Panel>
                    <Panel title="Scope and actor">
                        <DetailGrid items={[
                            { label: 'Tenant', value: record.tenant.name ?? 'Tenant name unavailable' },
                            { label: 'Organization unit', value: record.organization_unit.name ?? (record.organization_unit.id ? 'Organization name unavailable' : 'Tenant-wide') },
                            { label: 'Actor type', value: record.actor.type },
                            { label: 'Actor', value: record.actor.name ?? 'Actor name unavailable' },
                            { label: 'Subject type', value: record.subject.type },
                            { label: 'Subject', value: record.subject.reference ?? 'Reference unavailable' },
                        ]} />
                    </Panel>
                    <Panel title="Source">
                        <DetailGrid items={[
                            { label: 'Module', value: record.source.module ?? record.source_module },
                            { label: 'Type', value: record.source.type ?? '-' },
                            { label: 'Reference', value: record.source.reference ?? '-' },
                            { label: 'Tags', value: (record.tags?.length ?? 0) > 0 ? record.tags.join(', ') : '-' },
                            { label: 'Sensitive details', value: record.sensitive_details_visible ? 'Visible' : 'Restricted' },
                            { label: 'Producer key', value: record.producer_key ?? '-' },
                        ]} />
                    </Panel>
                    {record.sensitive_details_visible && (
                        <>
                            <JsonPanel title="Changes" value={record.changes} />
                            <JsonPanel title="Metadata" value={record.metadata} />
                            <JsonPanel title="Request context" value={record.request} />
                        </>
                    )}
                </div>
            ) : null}
        </>
    );
}

function JsonPanel({ title, value }: { title: string; value: unknown }) {
    return (
        <Panel title={title}>
            <pre className="max-h-[32rem] overflow-auto whitespace-pre-wrap break-words rounded-lg bg-slate-950 p-4 text-xs text-slate-100">{JSON.stringify(value ?? {}, null, 2)}</pre>
        </Panel>
    );
}

function formatDateTime(value: string): string {
    return formatBusinessDateTimeWithSeconds(value);
}
