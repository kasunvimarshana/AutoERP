# Vehicle Rental remediation and verification

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Context and objectives

The audit started at `b4c854650`. It followed the active Rental routes from the React workspaces through authorization, validation, persistence, and invoice and payment integration. The changes address observable defects in party and organization scope, transaction lifecycles, historical reports, and finance schedules. The existing 28 Rental migrations were inspected and exercised through the schema gates. Application guards and existing relationships supported these fixes without a schema upgrade.

The reservation and expense guards serialize writes on existing records. Confirmation locks the physical vehicle before the reservation. Expense billing and reversal both lock the expense before its allocation rows. Invoice cancellation and reversal restore linked Rental records inside the Invoice transaction. Failures roll back those writes and their audit history together.

The report changes use business dates for historical allocations and workspace dates for civil-day boundaries. Financial summaries retain the existing two-decimal display fields. The invoice listing selects recorded, posted Rental invoices and retains the underlying invoice identity. The report access checks follow the same dedicated permission in the sidebar, router, and API.

Open accounting decisions and deployment evidence are recorded in the [audit findings](../notes/2026-11-30-vehicle-rental-audit.md).

## Files changed

| File | Change |
| --- | --- |
| `Payment/Contracts/HistoricalReceivableBalancesInterface.php` | Exposed the shared business-date balance query and coverage check. |
| `Reporting/Providers/ReportingServiceProvider.php` | Bound the reporting implementation to the shared contract. |
| `Reporting/Services/CustomerOutstandingAsOfBalances.php` | Reused historical evidence checks with the caller’s invoice scope. |
| `VehicleRental/Routes/api.php` | Applied Invoice entitlement checks for payable and recovery creation. |
| `VehicleRental/Http/Controllers/RentalExpenseController.php` | Scoped allocation lookup to the active organization and serialized invoice status. |
| `VehicleRental/Http/Controllers/RunningChartController.php` | Validated dispatch and agreement identity together and kept the supplied version. |
| `VehicleRental/Http/Requests/LesseeOutstandingReportRequest.php` | Used trusted workspace context and a civil report date. |
| `VehicleRental/Http/Requests/RefreshVehicleFinanceDueStatusesRequest.php` | Validated the requested civil date. |
| `VehicleRental/Http/Requests/RentalReservationTransitionRequest.php` | Reserved the converted status for agreement creation. |
| `VehicleRental/Http/Requests/VehicleRevenueLicenseReportRequest.php` | Used trusted tenant and organization context. |
| `VehicleRental/Models/VehicleFinanceInstallment.php` | Shared due-status calculation and settlement reset. |
| `VehicleRental/Services/FleetUtilizationReportService.php` | Scoped fleet evidence and converted workspace reporting boundaries to UTC. |
| `VehicleRental/Services/Invoice/VehicleRentalInvoiceRestorationHandler.php` | Restored current linked sources and audited installment resets. |
| `VehicleRental/Services/LesseeOutstandingReportService.php` | Reconstructed historical balance and age from dated, attributed invoice evidence. |
| `VehicleRental/Services/OwnerDisbursementReportService.php` | Attributed payments by agreement invoice allocation and scoped chart evidence. |
| `VehicleRental/Services/OwnerSettlementBillingService.php` | Applied scope, date, currency, type, status, and row-lock checks for owner deductions. |
| `VehicleRental/Services/RentalBillingDocumentService.php` | Enforced billing-side access, scoped document mutations, and resolved source IDs independently. |
| `VehicleRental/Services/RentalExpenseService.php` | Validated organization and physical links and made reversal and billing coordinate through row locks. |
| `VehicleRental/Services/RentalReservationService.php` | Protected conversion, stored UTC timestamps, and serialized confirmation with dispatch. |
| `VehicleRental/Services/RentalRevenueReportService.php` | Listed actual Rental invoices and calculated published amounts with decimal arithmetic. |
| `VehicleRental/Services/VehicleDriverReassignmentService.php` | Applied HR lookup scope and excluded reversed evidence from edits and availability checks. |
| `VehicleRental/Services/VehicleFinanceService.php` | Reconciled installments with Invoice balances, audited cancellation, and validated schedules. |
| `VehicleRental/Services/VehicleProfitabilityReportService.php` | Scoped fleet, chart, and expense reads and used workspace date boundaries. |
| `VehicleRental/Services/VehicleRevenueLicenseReportService.php` | Corrected days to expiry, filtered counts, and organization scope. |
| `VehicleRental/Tests/RentalBillingDocumentTest.php` | Exercised one-sided billing permissions and stale draft writes. |
| `VehicleRental/Tests/RentalExpenseTest.php` | Exercised live-bill reversal conflicts and blocked rebilling of reversed allocations. |
| `VehicleRental/Tests/RentalReportsTest.php` | Tested historical cutoff, invoice provenance and filtering, and licence countdown. |
| `VehicleRental/Tests/RentalReservationTest.php` | Verified UTC timestamps and atomic conversion entry points. |
| `VehicleRental/Tests/RunningChartFlexibleEntryTest.php` | Verified mismatched agreements and stale versions fail before chart creation. |
| `VehicleRental/Tests/VehicleDriverReassignmentTest.php` | Verified reassignment preserves reversed charts. |
| `VehicleRental/Tests/VehicleFinanceTest.php` | Verified payable type, installment reconciliation, cancellation, and schedule guards. |
| `resources/js/app/navigation/rentalNavigation.ts` | Applied the report permission and aligned dashboard navigation with its route. |
| `resources/js/app/navigation/rentalNavigation.test.ts` | Updated the expected report navigation label. |
| `resources/js/app/router.tsx` | Applied the report permission to the report workspace and individual report pages. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.tsx` | Hid links that require permissions beyond report access. |
| `resources/js/modules/vehicle-rental/RentalReportsPage.test.tsx` | Verified navigation for a reports-only user. |
| `resources/js/modules/vehicle-rental/VehicleFinanceEditor.tsx` | Aligned generated maturity with payment frequency and exposed the supported automatic flat schedule. |
| `resources/js/modules/vehicle-rental/VehicleFinanceEditor.test.tsx` | Checked month-end and weekly maturity. |
| `resources/js/modules/vehicle-rental/rentalReportsApi.ts` | Shared the report route and permission constants. |
| [Audit findings](../notes/2026-11-30-vehicle-rental-audit.md) | Recorded decisions required and gaps in verification. |

PHP paths in the table are relative to `app/Modules/`. JavaScript paths are relative to the repository root.

## Verification

| Check | Result |
| --- | --- |
| Starting revision, `php artisan test --filter VehicleRental --compact` | 373 passed, 3,214 assertions. |
| Starting revision, `npx vitest run vehicle-rental --reporter=dot` | 38 files and 181 tests passed. |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite run passed 1,649 tests and 16,330 assertions. The final populated owner statement regression was run separately. |
| `php vendor/bin/phpunit --filter 'VehicleRental\|CoreModuleArchitectureTest' --do-not-cache-result` | Final SQLite run passed 380 tests and 3,324 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'VehicleRental\|CustomerOutstandingReportTest\|HistoricalRetentionMigrationTest\|ModuleMigrationBaselineTest' --do-not-cache-result` | MariaDB 10.4.32 passed 379 tests and 3,292 assertions on a dedicated disposable database. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'VehicleFinanceTest\|PaymentMethodWiseSummaryReportTest' --do-not-cache-result` | MariaDB passed 6 tests and 86 assertions, including the final schedule guards. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter RentalReportsTest --do-not-cache-result` | MariaDB passed 7 tests and 125 assertions, including payment attribution for a populated owner statement. |
| `php vendor/bin/phpunit --filter 'RentalReportsTest\|CoreModuleArchitectureTest' --do-not-cache-result` | SQLite passed 13 tests and 191 assertions after the final owner statement adjustment. |
| `php vendor/bin/phpunit --filter 'VehicleFinanceTest\|CoreModuleArchitectureTest' --do-not-cache-result` | SQLite passed 11 tests and 126 assertions, including the final schedule guards. |
| `php vendor/bin/phpunit --filter 'HistoricalRetentionMigrationTest\|ModuleMigrationBaselineTest' --do-not-cache-result` | SQLite passed 2 tests and 25 assertions. |
| `npx vitest run rentalNavigation RentalReportsPage VehicleFinanceEditor --reporter=dot --silent=true` | 3 files and 5 tests passed. |
| `npm test -- --maxWorkers=4` and isolated `npx vitest run PaymentEntryInvoiceSettlement --reporter=dot --silent=true` | The four-worker run passed 800 tests and hit one Selling payment wait failure. The isolated file passed all four tests. |
| `npm test` | Final run with the repository worker configuration passed 185 files and 801 tests. |
| `npm run typecheck`, `npm run lint`, `npm run build`, and `php vendor/bin/pint --test` | Passed. The production build transformed 806 modules. |
| Authenticated local HTTP smoke | Fixture login, aging report JSON, and print export succeeded. The reports-only role received HTTP 403 from the dashboard. |
| `git diff --check` and Markdown lint of the two dated records | Passed. |
