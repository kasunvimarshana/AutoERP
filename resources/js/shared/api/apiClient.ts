/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import axios, { type InternalAxiosRequestConfig } from 'axios';
import { isRefreshInProgress, refreshAccessToken, shouldAttemptAuthRefresh } from './authRefreshCoordinator';
import { getStoredApiContext } from './authSessionStorage';
import { ApiError, toApiError } from './apiError';
import { isPublicApiRequest, requestPath } from './requestClassification';
import { serializeQueryParams } from './queryParams';

interface AuthRetryConfig extends InternalAxiosRequestConfig {
    autoerpAuthRetried?: boolean;
    autoerpSessionMarker?: string | null;
}

const apiBaseUrl = import.meta.env.VITE_API_BASE_URL || '/';

export const apiClient = axios.create({
    baseURL: apiBaseUrl,
    headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
    },
    timeout: 30_000,
    withCredentials: true,
    paramsSerializer: {
        serialize: serializeQueryParams,
    },
});

apiClient.interceptors.request.use(async (config) => {
    const request = config as AuthRetryConfig;
    const target = new URL(apiClient.getUri(config), window.location.origin);
    const apiOrigin = new URL(apiBaseUrl, window.location.origin).origin;
    if (target.origin !== apiOrigin || !['http:', 'https:'].includes(target.protocol)) {
        throw new ApiError('The request was rejected because its destination is outside the configured API.', null);
    }

    const sessionMarker = getStoredApiContext().sessionMarker;
    if (typeof FormData !== 'undefined' && config.data instanceof FormData) {
        config.headers.delete('Content-Type');
    }

    if (!isPublicApiRequest(config.url) && isRefreshInProgress()) {
        try {
            await refreshAccessToken();
        } catch {
            // In-flight refresh failed; allow request to proceed and be handled downstream.
        }
    }

    const context = getStoredApiContext();
    if (context.sessionMarker !== sessionMarker
        || (request.autoerpAuthRetried && request.autoerpSessionMarker !== sessionMarker)) {
        throw new ApiError('The active session changed while the request was in progress.', null, 'AUTH_SESSION_CHANGED', 'cancelled');
    }
    request.autoerpSessionMarker = sessionMarker;
    if (isPublicApiRequest(config.url)) {
        config.headers.delete('Authorization');
    } else if (shouldAttachAuthorizationHeader(config.url, context.accessToken)) {
        config.headers.Authorization = `Bearer ${context.accessToken}`;
    }
    if (shouldAttachTenantHeader(config.url, context.authMode, context.tenantId)) {
        config.headers['X-Tenant-Id'] = String(context.tenantId);
    } else {
        config.headers.delete('X-Tenant-Id');
    }

    return config;
});

apiClient.interceptors.response.use(
    (response) => response,
    async (error: unknown) => {
        if (!axios.isAxiosError(error)) throw toApiError(error);
        const response = error.response;
        if (response?.data instanceof Blob && response.data.type.includes('json')) {
            try {
                response.data = JSON.parse(await response.data.text());
            } catch {
                // Preserve the HTTP status when the error body cannot be decoded.
            }
        }
        if (response?.status !== 401 || !error.config) {
            throw toApiError(error);
        }

        const config = error.config as AuthRetryConfig;
        if (config.autoerpAuthRetried || config.autoerpSessionMarker !== getStoredApiContext().sessionMarker
            || !shouldAttemptAuthRefresh(config.url)) {
            return Promise.reject(toApiError(error));
        }

        config.autoerpAuthRetried = true;
        try {
            const currentContext = getStoredApiContext();
            const usedToken = typeof config.headers.Authorization === 'string'
                ? config.headers.Authorization.replace(/^Bearer\s+/i, '').trim()
                : '';

            let accessToken = currentContext.accessToken;
            if (!accessToken || accessToken === usedToken) {
                accessToken = await refreshAccessToken();
            }

            config.headers.Authorization = `Bearer ${accessToken}`;
            return await apiClient.request(config);
        } catch (refreshError: unknown) {
            return Promise.reject(toApiError(refreshError));
        }
    },
);

export function shouldAttachAuthorizationHeader(
    url: string | undefined,
    accessToken: string | null,
): boolean {
    return typeof accessToken === 'string'
        && accessToken.trim() !== ''
        && !isPublicApiRequest(url);
}

export function shouldAttachTenantHeader(
    url: string | undefined,
    authMode: 'tenant' | 'platform',
    tenantId: number | null,
): boolean {
    if (authMode !== 'tenant' || tenantId === null || !Number.isSafeInteger(tenantId) || tenantId < 1) {
        return false;
    }

    const path = requestPath(url);
    if (!path.startsWith('/api/v1/')) return false;
    if (path.startsWith('/api/v1/platform/')) return false;
    if (isPublicApiRequest(path)) return false;

    return true;
}
