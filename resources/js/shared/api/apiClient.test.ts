/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { afterEach, describe, expect, it, vi } from 'vitest';
import { apiClient, shouldAttachAuthorizationHeader, shouldAttachTenantHeader } from './apiClient';
import { clearStoredAuthSession, commitAuthSession } from './authSessionStorage';
import { isPublicApiRequest, requestPath } from './requestClassification';

describe('public API request classification', () => {
    it('recognizes public authentication endpoints', () => {
        expect(isPublicApiRequest('/api/v1/auth/login')).toBe(true);
        expect(isPublicApiRequest('/api/v1/items')).toBe(false);
        expect(isPublicApiRequest('/api/v1/platform/operators')).toBe(false);
    });

    it('normalizes absolute and query-bearing URLs before classification', () => {
        expect(requestPath('https://example.test/api/v1/auth/login?source=web')).toBe('/api/v1/auth/login');
        expect(isPublicApiRequest('https://example.test/api/v1/platform/operators?x=1')).toBe(false);
    });
});

describe('shouldAttachAuthorizationHeader', () => {
    it('never sends a stored bearer token to public login endpoints', () => {
        expect(shouldAttachAuthorizationHeader('/api/v1/auth/login', 'tenant-token')).toBe(false);
        expect(shouldAttachAuthorizationHeader('/api/v1/platform/auth/login', 'platform-token')).toBe(false);
    });

    it('sends a non-empty bearer token only to protected endpoints', () => {
        expect(shouldAttachAuthorizationHeader('/api/v1/items', 'tenant-token')).toBe(true);
        expect(shouldAttachAuthorizationHeader('/api/v1/platform/operators', 'platform-token')).toBe(true);
        expect(shouldAttachAuthorizationHeader('/api/v1/items', null)).toBe(false);
        expect(shouldAttachAuthorizationHeader('/api/v1/items', '   ')).toBe(false);
    });
});

describe('shouldAttachTenantHeader', () => {
    it('never sends tenant context to platform or public authentication routes', () => {
        expect(shouldAttachTenantHeader('/api/v1/platform/auth/login', 'tenant', 7)).toBe(false);
        expect(shouldAttachTenantHeader('/api/v1/platform/tenants', 'tenant', 7)).toBe(false);
        expect(shouldAttachTenantHeader('/api/v1/auth/login', 'tenant', 7)).toBe(false);
    });

    it('adds tenant context only for authenticated tenant routes', () => {
        expect(shouldAttachTenantHeader('/api/v1/items', 'tenant', 7)).toBe(true);
        expect(shouldAttachTenantHeader('/api/v1/items', 'platform', 7)).toBe(false);
        expect(shouldAttachTenantHeader('/api/v1/items', 'tenant', null)).toBe(false);
    });
});

describe('authenticated API requests', () => {
    afterEach(clearStoredAuthSession);

    it('sends bearer and tenant context on a protected document download', async () => {
        commitAuthSession({ accessToken: 'workspace-token', authMode: 'tenant', tenantId: 7 });
        await apiClient.get('/api/v1/payments/1/receipt/export/pdf', {
            responseType: 'blob',
            adapter: async (config) => {
                expect(config.headers.get('Authorization')).toBe('Bearer workspace-token');
                expect(config.headers.get('X-Tenant-Id')).toBe('7');
                expect(config.responseType).toBe('blob');
                return { config, data: new Blob(), headers: {}, status: 200, statusText: 'OK' };
            },
        });
    });

    it('rejects an unexpected destination before sending credentials', async () => {
        commitAuthSession({ accessToken: 'workspace-token', authMode: 'tenant', tenantId: 7 });
        const adapter = vi.fn();
        await expect(apiClient.get('https://other.invalid/api/v1/payments/1/receipt', { adapter }))
            .rejects.toThrow('outside the configured API');
        expect(adapter).not.toHaveBeenCalled();
    });
});
