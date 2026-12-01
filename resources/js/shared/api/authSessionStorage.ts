/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

export type AuthMode = 'tenant' | 'platform';

export interface StoredApiContext {
    accessToken: string | null;
    tenantId: number | null;
    authMode: AuthMode;
    hasSession: boolean;
    sessionMarker: string | null;
}

export interface AuthSessionContext {
    accessToken: string;
    tenantId: number | null;
    authMode: AuthMode;
}

interface CommitAuthSessionOptions {
    notifyOtherTabs?: boolean;
}

export const AUTH_SESSION_MARKER_KEY = 'autoerp.auth_session';
export const AUTH_SESSION_INVALIDATED_EVENT = 'autoerp:auth-session-invalidated';

const TENANT_KEY = 'autoerp.tenant_id';
const AUTH_MODE_KEY = 'autoerp.auth_mode';
const LEGACY_AUTH_KEYS = [
    'autoerp.access_token',
    'autoerp.refresh_token',
    'autoerp.user',
    'autoerp.current_user',
    'autoerp.permissions',
    'autoerp.roles',
    'autoerp.tenant',
    'autoerp.organization_unit',
    'autoerp.organization_unit_id',
    'autoerp.session_id',
];

let accessTokenInMemory: string | null = null;
let accessTokenSessionMarker: string | null = null;

export function getStoredApiContext(): StoredApiContext {
    const sessionMarker = window.localStorage.getItem(AUTH_SESSION_MARKER_KEY);
    return {
        accessToken: accessTokenSessionMarker === sessionMarker ? accessTokenInMemory : null,
        tenantId: storedPositiveInteger(TENANT_KEY),
        authMode: storedAuthMode(),
        hasSession: sessionMarker !== null,
        sessionMarker,
    };
}

export function setTransientAccessToken(accessToken: string | null): void {
    accessTokenInMemory = normalizeToken(accessToken);
    accessTokenSessionMarker = window.localStorage.getItem(AUTH_SESSION_MARKER_KEY);
}

export function commitAuthSession(context: AuthSessionContext, options: CommitAuthSessionOptions = {}): void {
    const accessToken = normalizeToken(context.accessToken);
    if (accessToken === null) {
        throw new Error('An access token is required to commit an authenticated session.');
    }

    setPositiveInteger(TENANT_KEY, context.authMode === 'tenant' ? context.tenantId : null);
    window.localStorage.setItem(AUTH_MODE_KEY, context.authMode);
    LEGACY_AUTH_KEYS.forEach((key) => window.localStorage.removeItem(key));
    if ((options.notifyOtherTabs ?? true) || window.localStorage.getItem(AUTH_SESSION_MARKER_KEY) === null) {
        window.localStorage.setItem(AUTH_SESSION_MARKER_KEY, createSessionMarker());
    }
    setTransientAccessToken(accessToken);
}

export function updateRefreshedSession(accessToken: string, sessionMarker: string): boolean {
    if (window.localStorage.getItem(AUTH_SESSION_MARKER_KEY) !== sessionMarker) return false;
    const normalizedToken = normalizeToken(accessToken);
    if (normalizedToken === null) {
        throw new Error('A refreshed access token is required.');
    }

    setTransientAccessToken(normalizedToken);
    return true;
}

export function clearStoredAuthSession(): void {
    accessTokenInMemory = null;
    accessTokenSessionMarker = null;
    window.localStorage.removeItem(TENANT_KEY);
    window.localStorage.removeItem(AUTH_MODE_KEY);
    LEGACY_AUTH_KEYS.forEach((key) => window.localStorage.removeItem(key));
    window.localStorage.removeItem(AUTH_SESSION_MARKER_KEY);
}

export function invalidateStoredAuthSession(): void {
    clearStoredAuthSession();
    window.dispatchEvent(new Event(AUTH_SESSION_INVALIDATED_EVENT));
}

function storedPositiveInteger(key: string): number | null {
    const rawValue = window.localStorage.getItem(key);
    if (rawValue === null) return null;

    const value = Number(rawValue);
    return Number.isSafeInteger(value) && value > 0 ? value : null;
}

function storedAuthMode(): AuthMode {
    return window.localStorage.getItem(AUTH_MODE_KEY) === 'platform' ? 'platform' : 'tenant';
}

function setPositiveInteger(key: string, value: number | null): void {
    if (Number.isSafeInteger(value) && Number(value) > 0) {
        window.localStorage.setItem(key, String(value));
        return;
    }

    window.localStorage.removeItem(key);
}

function normalizeToken(value: string | null): string | null {
    if (typeof value !== 'string') return null;
    const normalized = value.trim();
    return normalized !== '' ? normalized : null;
}

function createSessionMarker(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}
