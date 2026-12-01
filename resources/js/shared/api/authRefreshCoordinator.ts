/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import axios from 'axios';
import { ApiError, toApiError } from './apiError';
import {
    getStoredApiContext,
    invalidateStoredAuthSession,
    updateRefreshedSession,
    type StoredApiContext,
} from './authSessionStorage';
import { isPublicApiRequest } from './requestClassification';

interface RefreshResponse {
    access_token?: string;
    token?: string;
}

interface RefreshLease {
    owner: string;
    expiresAt: number;
}

interface RefreshBroadcastMessage {
    type: 'refreshed' | 'failed';
    owner: string;
    sessionMarker: string;
    accessToken?: string;
}

const AUTH_REFRESH_LOCK_NAME = 'autoerp-auth-refresh';
const AUTH_REFRESH_LEASE_KEY = 'autoerp.auth_refresh_lease';
const AUTH_REFRESH_CHANNEL = 'autoerp.auth_refresh';
const REFRESH_LEASE_DURATION_MS = 35_000;
const REFRESH_WAIT_GRACE_MS = 2_000;

const refreshClient = axios.create({
    baseURL: import.meta.env.VITE_API_BASE_URL || '/',
    headers: { Accept: 'application/json' },
    timeout: 30_000,
    withCredentials: true,
});

let pendingRefresh: { sessionMarker: string; promise: Promise<string> } | null = null;
let crossTabChannel: BroadcastChannel | null = null;

if (typeof window !== 'undefined' && typeof BroadcastChannel !== 'undefined') {
    try {
        crossTabChannel = new BroadcastChannel(AUTH_REFRESH_CHANNEL);
        crossTabChannel.onmessage = (event: MessageEvent<RefreshBroadcastMessage>) => {
            const message = event.data;
            if (message?.type === 'refreshed' && message.accessToken && typeof message.sessionMarker === 'string') {
                updateRefreshedSession(message.accessToken, message.sessionMarker);
            }
        };
    } catch {
        crossTabChannel = null;
    }
}

export function isRefreshInProgress(): boolean {
    return pendingRefresh !== null && pendingRefresh.sessionMarker === getStoredApiContext().sessionMarker;
}

export function resetRefreshCoordinatorState(): void {
    pendingRefresh = null;
}

export function refreshAccessToken(): Promise<string> {
    const context = getStoredApiContext();
    const { sessionMarker } = context;
    if (sessionMarker === null) {
        return Promise.reject(new ApiError('Authenticated session is not available.', 401, 'AUTH_SESSION_MISSING', 'authentication'));
    }
    if (pendingRefresh?.sessionMarker === sessionMarker) return pendingRefresh.promise;

    const promise = withCrossTabRefreshLock({ ...context, sessionMarker })
        .finally(() => {
            if (pendingRefresh?.promise === promise) pendingRefresh = null;
        });
    pendingRefresh = { sessionMarker, promise };
    return promise;
}

export function shouldAttemptAuthRefresh(url: string | undefined): boolean {
    if (isPublicApiRequest(url)) return false;
    if (!getStoredApiContext().hasSession) return false;
    if (!url) return true;

    return !/\/auth\/(?:login|refresh|token\/refresh)(?:\?|$)/.test(url);
}

type RefreshContext = StoredApiContext & { sessionMarker: string };

async function performRefresh(context: RefreshContext): Promise<string> {
    const endpoint = context.authMode === 'platform'
        ? '/api/v1/platform/auth/refresh'
        : '/api/v1/auth/refresh';

    try {
        const request = () => refreshClient.post<RefreshResponse>(endpoint, undefined, {
            headers: {
                ...(context.authMode === 'tenant' && context.tenantId ? { 'X-Tenant-Id': String(context.tenantId) } : {}),
            },
        });
        const { data } = await request().catch((error: unknown) => {
            if (toApiError(error).code !== 'AUTH_REFRESH_SUPERSEDED'
                || getStoredApiContext().sessionMarker !== context.sessionMarker) throw error;
            return request();
        });
        const rawToken = typeof data.access_token === 'string' ? data.access_token : data.token;
        const token = typeof rawToken === 'string' ? rawToken.trim() : '';
        if (token === '') {
            throw new ApiError('The refresh response did not include an access token.', 502, 'INVALID_REFRESH_RESPONSE', 'infrastructure');
        }

        if (!updateRefreshedSession(token, context.sessionMarker)) throw sessionChangedError();
        return token;
    } catch (error: unknown) {
        const apiError = toApiError(error);
        if (isTerminalRefreshFailure(apiError) && getStoredApiContext().sessionMarker === context.sessionMarker) {
            invalidateStoredAuthSession();
        }

        throw apiError;
    }
}

async function withCrossTabRefreshLock(context: RefreshContext): Promise<string> {
    const owner = createCoordinatorId();
    const { sessionMarker } = context;
    const refresh = async () => {
        const current = getStoredApiContext();
        if (current.sessionMarker !== sessionMarker) throw sessionChangedError();
        if (current.accessToken && current.accessToken !== context.accessToken) return current.accessToken;

        try {
            const accessToken = await performRefresh(context);
            broadcastRefresh({ type: 'refreshed', owner, sessionMarker, accessToken });
            return accessToken;
        } catch (error) {
            broadcastRefresh({ type: 'failed', owner, sessionMarker });
            throw error;
        }
    };

    if (typeof navigator !== 'undefined' && 'locks' in navigator && navigator.locks) {
        return navigator.locks.request(AUTH_REFRESH_LOCK_NAME, refresh);
    }

    const existingLease = readRefreshLease();
    if (existingLease && existingLease.expiresAt > Date.now()) {
        return waitForPeerRefresh(existingLease, context);
    }

    writeRefreshLease({ owner, expiresAt: Date.now() + REFRESH_LEASE_DURATION_MS });
    const acquired = readRefreshLease();
    if (acquired?.owner !== owner) {
        return acquired ? waitForPeerRefresh(acquired, context) : withCrossTabRefreshLock(context);
    }

    try {
        return await refresh();
    } finally {
        releaseRefreshLease(owner);
    }
}

function waitForPeerRefresh(
    lease: RefreshLease,
    context: RefreshContext,
): Promise<string> {
    if (typeof BroadcastChannel === 'undefined') {
        return waitForLeaseExpiry(lease).then(() => withCrossTabRefreshLock(context));
    }

    return new Promise<string>((resolve, reject) => {
        const channel = new BroadcastChannel(AUTH_REFRESH_CHANNEL);
        const remaining = Math.max(0, lease.expiresAt - Date.now());
        const timeout = window.setTimeout(() => {
            channel.close();
            void withCrossTabRefreshLock(context).then(resolve, reject);
        }, remaining + REFRESH_WAIT_GRACE_MS);

        channel.onmessage = (event: MessageEvent<RefreshBroadcastMessage>) => {
            const message = event.data;
            if (!message || message.owner !== lease.owner) return;

            window.clearTimeout(timeout);
            channel.close();
            if (message.type === 'refreshed' && message.accessToken && message.sessionMarker === context.sessionMarker
                && updateRefreshedSession(message.accessToken, context.sessionMarker)) {
                resolve(message.accessToken);
                return;
            }

            void withCrossTabRefreshLock(context).then(resolve, reject);
        };
    });
}

function waitForLeaseExpiry(lease: RefreshLease): Promise<void> {
    const delay = Math.max(0, lease.expiresAt - Date.now()) + REFRESH_WAIT_GRACE_MS;
    return new Promise((resolve) => window.setTimeout(resolve, delay));
}

function readRefreshLease(): RefreshLease | null {
    const raw = window.localStorage.getItem(AUTH_REFRESH_LEASE_KEY);
    if (!raw) return null;

    try {
        const parsed = JSON.parse(raw) as Partial<RefreshLease>;
        if (typeof parsed.owner !== 'string' || typeof parsed.expiresAt !== 'number') return null;
        return { owner: parsed.owner, expiresAt: parsed.expiresAt };
    } catch {
        return null;
    }
}

function writeRefreshLease(lease: RefreshLease): void {
    window.localStorage.setItem(AUTH_REFRESH_LEASE_KEY, JSON.stringify(lease));
}

function releaseRefreshLease(owner: string): void {
    if (readRefreshLease()?.owner === owner) {
        window.localStorage.removeItem(AUTH_REFRESH_LEASE_KEY);
    }
}

function broadcastRefresh(message: RefreshBroadcastMessage): void {
    if (crossTabChannel) {
        try {
            crossTabChannel.postMessage(message);
            return;
        } catch {
            // Re-create if channel closed
        }
    }
    if (typeof BroadcastChannel === 'undefined') return;
    try {
        const channel = new BroadcastChannel(AUTH_REFRESH_CHANNEL);
        channel.postMessage(message);
        channel.close();
    } catch {
        // BroadcastChannel unavailable
    }
}

function createCoordinatorId(): string {
    if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    return `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

function isTerminalRefreshFailure(error: ApiError): boolean {
    return error.status === 401 || error.status === 403 || error.code === 'AUTH_TOKEN_INVALID' || error.code === 'AUTH_TOKEN_REVOKED';
}

function sessionChangedError(): ApiError {
    return new ApiError('The active session changed while the request was in progress.', null, 'AUTH_SESSION_CHANGED', 'cancelled');
}
