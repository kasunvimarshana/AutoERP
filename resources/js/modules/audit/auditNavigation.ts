/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useAuth } from '@/modules/auth/AuthProvider';
import { parsePositiveInteger } from '@/shared/utils/routeParams';
import { auditPermissions } from './auditPermissions';
import type { AuditListFilters, AuditLogSummary } from './auditTypes';

export function useTenantAuditScopeKey(): string {
    const { user, tenant, organizationUnit, permissions } = useAuth();
    return JSON.stringify([
        user?.id,
        tenant?.id,
        organizationUnit?.id,
        permissions.includes(auditPermissions.viewTenant),
        permissions.includes(auditPermissions.viewSensitive),
    ]);
}

export function parseAuditId(value: string | null | undefined): number | null {
    return value && /^\d+$/.test(value) ? parsePositiveInteger(value) : null;
}

export function readAuditFilters(params: URLSearchParams): AuditListFilters {
    return {
        per_page: parseAuditId(params.get('per_page')) ?? undefined,
        event_category: params.get('event_category') ?? undefined,
        event_name: params.get('event_name') ?? undefined,
        source_module: params.get('source_module') ?? undefined,
        actor_type: params.get('actor_type') ?? undefined,
        actor_id: params.get('actor_id') ?? undefined,
        subject_type: params.get('subject_type') ?? undefined,
        subject_id: params.get('subject_id') ?? undefined,
        from_date: params.get('from_date') ?? undefined,
        to_date: params.get('to_date') ?? undefined,
    };
}

export function auditFiltersToSearchParams(filters: AuditListFilters & { tenant_id?: number }): URLSearchParams {
    const params = new URLSearchParams();
    for (const [key, value] of Object.entries(filters)) {
        const text = String(value ?? '').trim();
        if (text && key !== 'cursor') params.set(key, text);
    }
    return params;
}

export function platformAuditTenantLabel(record: AuditLogSummary): string {
    return record.tenant.name ?? (record.tenant.id === null ? 'Platform control plane' : 'Tenant name unavailable');
}
