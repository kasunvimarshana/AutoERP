# Authentication and protected document audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope and findings

The review started at `812acdc89`. It inventoried all 1,236 versioned API routes across the registered providers and traced both authentication realms from the React client through the bearer guards, context middleware, and database. It reviewed browser navigation and download consumers, route and configuration caching, session revocation, retention, and PHP and npm dependencies. Repository-wide test suites cover business workflows beyond the authentication and document code reviewed in detail.

The supplied correlation ID `01M8RF7DR5H0D764PHCXESAK4Y` has no local log entry. A reproduced path to the same error was direct browser navigation from print and download controls to endpoints that require bearer authentication. The browser carried no bearer token into the new tab. Signed invoice actions could also fall back to a route that required an authenticated request. The affected controls now fetch documents through the API client or obtain a signed invoice URL before navigating.

| Status | Finding and correction |
| --- | --- |
| Resolved | Payment receipts, cheque PDFs, voucher print, invoice-layout source, and rental statements and billing-cycle documents now use authenticated requests. Downloads retain the server attachment name. Invoice print and PDF failures remain visible in the originating screen. |
| Resolved | Profile reload could restore the access token it started with after the API client had already refreshed it. Late refreshes and API retries could also cross a browser session change. Session markers now bind in-memory tokens, refresh results, and retries to their originating session. |
| Resolved | A tenant login from a protected document link could redirect to the dashboard. Login now uses the requested workspace route as its return destination. |
| Resolved | Tenant and platform refresh retries inside the grace window previously minted separate successors. Both realms now return the same verified replacement and preserve the current cookie when a later rotation has superseded it. Rejected refreshes commit required expiry and revocation state before returning the error. |
| Resolved | Organization access changes incorrectly filtered token rows by an organization-unit column found on sessions. User and organization revocation now traverse the owning Auth sessions under a transaction. Retention keeps session and token records with dependent rows. |
| Resolved | A reused Laravel request guard could retain a principal across a bearer-to-guest request. The request guard lifecycle now discards that state. Guard failures keep the existing public error envelope and record the correlation reference and reason in the server log. |
| Resolved | The default frontend API URL could send a tenant to the configured application origin. Workspace builds now use the same origin by default. Middleware aliases and trusted proxies load from cached configuration, and readiness validates realm guards and cookie paths. The Auth module owns the versioned OAuth routes, with Passport's unused default routes disabled. |
| Resolved | Quick Access settings could call a protected endpoint before a tenant user was available and report success after a failed save. Settings now wait for a tenant user before syncing, restore the prior cache on save errors, show accurate feedback, and require the current version to reset saved preferences. |
| Resolved | npm reported a critical advisory in Windows dependency tooling. The lockfile upgrades `cross-spawn` to `7.1.2`. [Upstream advisory](https://github.com/advisories/GHSA-ghv9-86vm-4v8m) |

The local workspace's ignored `.env` also had the old default expression and was updated to `VITE_API_BASE_URL=/`.

`DELETE /api/v1/user/quick-access` accepts `row_version` in the request body. Saved preferences require their current version. The default state uses a null version.

## Files changed

| Location | Files and change |
| --- | --- |
| Runtime configuration | `.env.example`, `config/trustedproxy.php`, `bootstrap/app.php`, `routes/web.php`, and `app/Modules/Core/Providers/CoreServiceProvider.php` update the workspace origin, proxy and alias resolution, API errors, and legacy print guard. |
| Auth runtime | `Providers/AuthServiceProvider.php`, `Services/CurrentUserContextResolver.php`, `Services/Readiness/AuthReadinessService.php`, and `Services/RefreshTokenCookie.php` under `app/Modules/Auth/` cover bearer state, validated token context, and readiness. |
| Auth controllers | `Http/Controllers/TenantAuthController.php`, `PlatformAuthController.php`, `TenantOAuthController.php`, and `TenantSessionController.php` under `app/Modules/Auth/` handle superseded refresh and read the resolved user context. |
| Token lifecycle | `Constants/AuthErrorCode.php`, `Services/Security/OpaqueTokenCodec.php`, `Services/TenantTokenService.php`, `Services/PlatformTokenService.php`, `Services/OrganizationUnit/RevokeOrganizationUnitAuthScopeService.php`, and `Services/UserIntegration/TenantUserAccessRevoker.php` under `app/Modules/Auth/` cover rotation and revocation. |
| Retention | `Services/AuthRetentionService.php` and `Models/AuthAccessTokenModel.php`, `AuthRefreshTokenModel.php`, `AuthSessionModel.php`, `AuthPlatformAccessTokenModel.php`, and `AuthPlatformSessionModel.php` under `app/Modules/Auth/` preserve referenced records. |
| Browser API | `resources/js/shared/api/apiClient.ts`, `authRefreshCoordinator.ts`, `authSessionStorage.ts`, and `requestClassification.ts` bind requests to the configured origin and active session. `resources/js/modules/auth/AuthProvider.tsx` commits the current access token and `LoginPage.tsx` preserves the requested route. |
| Shared document utilities | `resources/js/shared/utils/reportExport.ts` fetches authenticated exports and preserves attachment names. `reportExport.test.ts` verifies the download name. `safeNavigation.ts` opens signed previews from the original click and handles blocked popups and errors. |
| Invoice and Payment UI | `invoice/pages/InvoiceDetailPage.tsx`, `invoice/pages/InvoiceLayoutsPage.tsx`, `invoice/components/InvoiceLayoutPreviewModal.tsx`, `payment/pages/PaymentDetailPage.tsx`, `payment/pages/PaymentEntryPage.tsx`, and `payment/cheque-print/ChequePrintPreviewPage.tsx` under `resources/js/modules/` update document actions. |
| Rental and related UI | `vehicle-rental/AgreementFinancialSummaryPanel.tsx`, `AgreementPaymentModal.tsx`, `BillingCycleWizardModal.tsx`, `RentalBillingDocumentDetailModal.tsx`, and `agreementApi.ts`, plus `vehicle-service/pages/VehicleServicePaymentPreparePage.tsx` and `voucher/pages/VoucherDetailPage.tsx` under `resources/js/modules/`, update receipt and statement actions. `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` supplies the receipt preview URL. |
| Quick Access | `app/Modules/User/Http/Controllers/UserQuickAccessController.php` and `Services/UserQuickAccessService.php` enforce reset versioning. `resources/js/modules/settings/QuickAccessSettingsPage.tsx`, `quickAccessApi.ts`, and `quickAccessService.ts` handle scoped sync and save feedback. `QuickAccessSettingsPage.test.tsx` and `tests/Feature/User/UserQuickAccessApiTest.php` verify both paths. |
| Regression tests | `tests/Feature/Auth/AuthErrorContractTest.php`, `RefreshTokenRotationConcurrencyTest.php`, `app/Modules/VehicleRental/Tests/AuthenticatedRentalJourneyTest.php`, `resources/js/shared/api/apiClient.test.ts`, `authSessionStorage.test.ts`, `resources/js/modules/auth/AuthProviderSessionMarker.test.tsx`, `ProtectedRoute.test.tsx`, and `resources/js/modules/vehicle-service/pages/VehicleServicePaymentPreparePage.test.tsx` cover the verified failure paths. |
| Dependency and documentation | `package-lock.json` upgrades `cross-spawn`. `app/Modules/Auth/README.md` records diagnosis and deployment settings. |

## Verification

| Check | Result |
| --- | --- |
| Full PHP suites on SQLite and disposable MariaDB 10.4.32 | Both passed with 1,666 tests and 16,885 assertions. These runs preceded the isolated Quick Access reset changes and final receipt assertion. |
| Focused SQLite authentication, tenant access, invoice and rental journey, migration baseline, and historical retention | Passed with 52 tests and 668 assertions. |
| Payment receipt regression in `AuthenticatedRentalJourneyTest` | Passed with 73 assertions. The same path returns 401 without the bearer header and renders the correct receipt with it. |
| Final focused auth, Quick Access, and receipt regression on SQLite and MariaDB | Both passed with 17 tests and 215 assertions. |
| `npm test -- --maxWorkers=4` | Full frontend suite passed with 818 tests across 187 files. |
| Final focused Vitest for API, auth, export, Quick Access, and vehicle-service payment screens | Passed with 72 tests across 15 files after the last download and login refinements. |
| `npm run typecheck`, `npm run lint`, `npm run build`, and `php vendor/bin/pint --test` | Passed. |
| `composer validate --strict`, `composer audit --locked`, and `npm audit --audit-level=moderate` | Passed. The dependency audits returned zero advisories. |
| `php artisan auth:readiness`, `config:cache`, and `route:cache` | Passed. The cache check used a temporary configuration and a custom current-user alias. An isolated check verified that readiness detects a misconfigured cookie path. |
| Chrome platform smoke on an isolated SQLite database | Passed guest 401, sign-in, HttpOnly cookie, reload and refresh, profile reload, and logout with cookie removal. |
| Chrome tenant receipt smoke on an isolated SQLite database | Passed a guest 401 on the receipt endpoint, return to the original payment after login, receipt HTTP 200, and matching receipt content in the preview. |
| `php artisan auth:incident` | Located the new Chrome reproduction by its correlation ID and reported `bearer_missing`. The supplied incident reference remains unmatched locally. |

## Remaining release verification

- **Verification gap** The reported deployment request was unavailable for correlation. The confirmed local reproduction is a missing bearer header on a protected document navigation.
- **Verification gap** The production proxy, a populated staging database, deployment and restore rehearsal, and role-based business acceptance require the deployment environment and its approved access.

Automatic review blocked recursive cleanup of two ignored Chrome test profiles under `temp/`. The browser sessions were closed.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- Repository <https://github.com/kasunvimarshana/AutoERP>
