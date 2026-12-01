/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
    type ReactNode,
} from 'react';
import { ApiError, toApiError } from '@/shared/api/apiError';
import { refreshAccessToken } from '@/shared/api/authRefreshCoordinator';
import {
    AUTH_SESSION_INVALIDATED_EVENT,
    AUTH_SESSION_MARKER_KEY,
    clearStoredAuthSession,
    commitAuthSession,
    getStoredApiContext,
} from '@/shared/api/authSessionStorage';
import type { AuthMode } from '@/shared/api/authSessionStorage';
import { configureBusinessTimeZone } from '@/shared/utils/businessDate';
import { authApi } from './authApi';
import type { AuthOrganizationUnit, AuthTenant, AuthUser, LoginPayload } from './authTypes';

interface AuthContextValue {
    user: AuthUser | null;
    token: string | null;
    tenant: AuthTenant | null;
    organizationUnit: AuthOrganizationUnit | null;
    roles: string[];
    permissions: string[];
    permissionsLoaded: boolean;
    enabledModules: string[] | null;
    enabledModulesLoaded: boolean;
    isPlatformOperator: boolean;
    authMode: AuthMode;
    isAuthenticated: boolean;
    isLoading: boolean;
    bootstrapError: ApiError | null;
    login: (payload: LoginPayload) => Promise<void>;
    logout: () => Promise<void>;
    loadCurrentUser: (signal?: AbortSignal, options?: LoadCurrentUserOptions) => Promise<void>;
    switchOrganizationUnit: (organizationUnitId: number) => Promise<void>;
}

interface SessionPayload {
    token: string;
    user: AuthUser;
    tenant: AuthTenant | null;
    organizationUnit: AuthOrganizationUnit | null;
    roles: string[];
    permissions: string[];
    enabledModules: string[] | null;
    isPlatformOperator: boolean;
    authMode: AuthMode;
}

interface LoadCurrentUserOptions {
    notifyOtherTabs?: boolean;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
    const initial = getStoredApiContext();
    const [token, setToken] = useState<string | null>(initial.accessToken);
    const [authMode, setAuthMode] = useState<AuthMode>(initial.authMode);
    const [user, setUser] = useState<AuthUser | null>(null);
    const [tenant, setTenant] = useState<AuthTenant | null>(null);
    const [organizationUnit, setOrganizationUnit] = useState<AuthOrganizationUnit | null>(null);
    const [roles, setRoles] = useState<string[]>([]);
    const [permissions, setPermissions] = useState<string[]>([]);
    const [permissionsLoaded, setPermissionsLoaded] = useState(false);
    const [enabledModules, setEnabledModules] = useState<string[] | null>(null);
    const [enabledModulesLoaded, setEnabledModulesLoaded] = useState(false);
    const [isPlatformOperator, setIsPlatformOperator] = useState(false);
    const [isLoading, setIsLoading] = useState(initial.hasSession);
    const [bootstrapError, setBootstrapError] = useState<ApiError | null>(null);
    const authLoadId = useRef(0);

    const resetReactState = useCallback(() => {
        authLoadId.current += 1;
        setToken(null);
        setAuthMode('tenant');
        setUser(null);
        setTenant(null);
        setOrganizationUnit(null);
        setRoles([]);
        setPermissions([]);
        setPermissionsLoaded(false);
        setEnabledModules(null);
        setEnabledModulesLoaded(false);
        setIsPlatformOperator(false);
        setBootstrapError(null);
        configureBusinessTimeZone(null);
        setIsLoading(false);
    }, []);

    const clearAuthState = useCallback((clearStorage = true) => {
        if (clearStorage) clearStoredAuthSession();
        resetReactState();
    }, [resetReactState]);

    const commitSession = useCallback((session: SessionPayload, options: LoadCurrentUserOptions = {}) => {
        const tenantId = session.authMode === 'tenant' ? toPositiveInteger(session.tenant?.id) : null;
        commitAuthSession({
            accessToken: session.token,
            tenantId,
            authMode: session.authMode,
        }, {
            notifyOtherTabs: options.notifyOtherTabs,
        });
        setToken(session.token);
        setAuthMode(session.authMode);
        setUser(session.user);
        setTenant(session.tenant);
        setOrganizationUnit(session.organizationUnit);
        setRoles(session.roles);
        setPermissions(session.permissions);
        setPermissionsLoaded(true);
        setEnabledModules(session.enabledModules);
        setEnabledModulesLoaded(true);
        setIsPlatformOperator(session.isPlatformOperator);
        setBootstrapError(null);
        configureBusinessTimeZone(session.organizationUnit?.timezone ?? session.tenant?.timezone);
    }, []);

    const loadCurrentUser = useCallback(async (signal?: AbortSignal, options: LoadCurrentUserOptions = {}) => {
        const loadId = authLoadId.current + 1;
        authLoadId.current = loadId;
        setIsLoading(true);
        setBootstrapError(null);
        const storedContext = getStoredApiContext();

        try {
            if (!storedContext.hasSession) {
                clearAuthState(false);
                return;
            }

            if (!storedContext.accessToken) {
                await refreshAccessToken();
            }
            if (signal?.aborted || authLoadId.current !== loadId
                || getStoredApiContext().sessionMarker !== storedContext.sessionMarker) return;

            const current = await authApi.me(storedContext.authMode, signal);
            const currentContext = getStoredApiContext();
            if (signal?.aborted || authLoadId.current !== loadId
                || currentContext.sessionMarker !== storedContext.sessionMarker || !currentContext.accessToken) return;

            commitSession({
                token: currentContext.accessToken,
                user: current.user,
                tenant: current.tenant,
                organizationUnit: current.organization_unit,
                roles: current.roles ?? current.user.roles ?? [],
                permissions: current.permissions ?? current.user.permissions ?? [],
                enabledModules: current.enabled_modules ?? null,
                isPlatformOperator: current.is_platform_operator ?? current.user.is_platform_operator ?? false,
                authMode: storedContext.authMode,
            }, {
                notifyOtherTabs: options.notifyOtherTabs ?? false,
            });
        } catch (error: unknown) {
            if (signal?.aborted || authLoadId.current !== loadId
                || getStoredApiContext().sessionMarker !== storedContext.sessionMarker) return;
            const apiError = toApiError(error);
            if (isDefinitiveSessionFailure(apiError)) {
                clearAuthState();
                return;
            }

            setBootstrapError(apiError);
        } finally {
            if (authLoadId.current === loadId) {
                setIsLoading(false);
            }
        }
    }, [clearAuthState, commitSession]);

    const login = useCallback(async (payload: LoginPayload) => {
        authLoadId.current += 1;
        setIsLoading(true);
        setBootstrapError(null);
        try {
            const session = await authApi.login({
                ...payload,
                device_name: payload.device_name ?? window.navigator.userAgent.slice(0, 160),
            });
            const issuedToken = session.token.trim();
            if (issuedToken === '') {
                throw new ApiError('Login response did not include an access token.', 502, 'INVALID_LOGIN_RESPONSE', 'infrastructure');
            }

            commitSession({
                token: issuedToken,
                user: session.user,
                tenant: session.tenant,
                organizationUnit: session.organization_unit,
                roles: session.roles ?? session.user.roles ?? [],
                permissions: session.permissions ?? session.user.permissions ?? [],
                enabledModules: session.enabled_modules ?? null,
                isPlatformOperator: session.is_platform_operator ?? session.user.is_platform_operator ?? false,
                authMode: payload.auth_mode,
            });
        } catch (error: unknown) {
            clearAuthState();
            throw toApiError(error);
        } finally {
            setIsLoading(false);
        }
    }, [clearAuthState, commitSession]);

    const switchOrganizationUnit = useCallback(async (organizationUnitId: number) => {
        if (!Number.isSafeInteger(organizationUnitId) || organizationUnitId < 1) {
            throw new ApiError('Select a valid organization unit.', 422, 'INVALID_ORGANIZATION_UNIT', 'validation');
        }

        await authApi.switchOrganizationUnit(organizationUnitId);
        await loadCurrentUser(undefined, { notifyOtherTabs: true });
    }, [loadCurrentUser]);

    const logout = useCallback(async () => {
        const current = getStoredApiContext();
        try {
            if (current.hasSession && !current.accessToken) {
                await refreshAccessToken();
            }
            if ((current.hasSession || current.accessToken)
                && getStoredApiContext().sessionMarker === current.sessionMarker) {
                await authApi.logout(current.authMode);
            }
        } finally {
            if (getStoredApiContext().sessionMarker === current.sessionMarker) clearAuthState();
        }
    }, [clearAuthState]);

    useEffect(() => {
        function handleInvalidatedSession() {
            clearAuthState(false);
        }

        function handleStorage(event: StorageEvent) {
            if (event.storageArea !== window.localStorage || event.key !== AUTH_SESSION_MARKER_KEY) return;
            if (event.newValue === null) {
                clearAuthState(false);
                return;
            }

            resetReactState();
            setIsLoading(true);
            void loadCurrentUser();
        }

        window.addEventListener(AUTH_SESSION_INVALIDATED_EVENT, handleInvalidatedSession);
        window.addEventListener('storage', handleStorage);
        return () => {
            window.removeEventListener(AUTH_SESSION_INVALIDATED_EVENT, handleInvalidatedSession);
            window.removeEventListener('storage', handleStorage);
        };
    }, [clearAuthState, loadCurrentUser, resetReactState]);

    useEffect(() => {
        if (!getStoredApiContext().hasSession || user || bootstrapError) return;

        const controller = new AbortController();
        void Promise.resolve().then(() => loadCurrentUser(controller.signal));

        return () => controller.abort();
    }, [bootstrapError, loadCurrentUser, user]);

    const value = useMemo<AuthContextValue>(() => ({
        user,
        token,
        tenant,
        organizationUnit,
        roles,
        permissions,
        permissionsLoaded,
        enabledModules,
        enabledModulesLoaded,
        isPlatformOperator,
        authMode,
        isAuthenticated: Boolean(token && user),
        isLoading,
        bootstrapError,
        login,
        logout,
        loadCurrentUser,
        switchOrganizationUnit,
    }), [
        authMode,
        bootstrapError,
        enabledModules,
        enabledModulesLoaded,
        isPlatformOperator,
        isLoading,
        loadCurrentUser,
        login,
        logout,
        organizationUnit,
        permissions,
        permissionsLoaded,
        roles,
        switchOrganizationUnit,
        tenant,
        token,
        user,
    ]);

    return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
    const context = useContext(AuthContext);
    if (!context) {
        throw new Error('useAuth must be used inside AuthProvider.');
    }

    return context;
}

export function useOptionalAuth(): AuthContextValue | null {
    return useContext(AuthContext);
}

const DEFINITIVE_SESSION_ERROR_CODES = new Set([
    'AUTH_TOKEN_INVALID',
    'AUTH_TOKEN_REVOKED',
    'AUTH_TOKEN_EXPIRED',
    'AUTH_SESSION_MISSING',
    'AUTH_SESSION_NOT_FOUND',
    'AUTH_USER_INACTIVE',
    'AUTH_TENANT_MISMATCH',
    'TENANT_NOT_FOUND',
    'PLATFORM_OPERATOR_REQUIRED',
]);

export function isDefinitiveSessionFailure(error: ApiError): boolean {
    return [401, 403, 404].includes(error.status ?? 0)
        || (error.code !== null && DEFINITIVE_SESSION_ERROR_CODES.has(error.code));
}



function toPositiveInteger(value: unknown): number | null {
    const parsed = Number(value);
    return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}
