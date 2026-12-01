# Vehicle Rental report audit and reconciliation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objective

The Vehicle Rental report audit covered the specialized reports, dashboard, billing-statement exports, and the seven shared Reporting catalogue entries. Revenue, payables, and profitability use posted document evidence. Receivables, owner amounts, and profitability retain document currency. The reconciliation report ties customer and supplier documents to source agreements, payments, balances, and posted Finance control entries.

The [audit findings](../notes/2026-12-01-vehicle-rental-report-audit.md) record the calculation decisions, scope, and release verification gaps. The implementation uses the existing schema, records, and relationships.

## Modified and created files

Paths in the Rental backend and frontend rows are relative to their module directories.

| Location | Files | Change |
| --- | --- | --- |
| Rental API | `Http/Controllers/RentalReportsController.php`, `Http/Requests/RentalReconciliationReportRequest.php`, `Http/Requests/VehicleRevenueLicenseReportRequest.php`, `Routes/api.php` | Reconciliation API and exports, financial view parity, and expiry filters. |
| Rental services | `RentalReportDocuments.php`, `RentalFinancialReportTables.php`, `RentalReconciliationReportService.php`, `RentalRevenueReportService.php`, `OwnerDisbursementReportService.php`, `VehicleProfitabilityReportService.php`, `LesseeOutstandingReportService.php` | Posted evidence, date scope, credits, currency totals, GL trace, and report tables. |
| Rental services | `RentalReportDistance.php`, `RentalFleetCoverage.php`, `FleetUtilizationReportService.php`, `VehicleRevenueLicenseReportService.php`, `RunningChartReportService.php`, `RentalIncidentReportService.php`, `RentalDashboardService.php`, `RentalAuthorization.php` | Custody cutoff and distance, licence validity, chart calculations, incident evidence access, and dashboard counts. |
| Rental services | `RentalBillingDocumentService.php`, `TwoStageInvoicingService.php` | Resolve source relationships, preserve conservative vehicle attribution, and correct direct and cycle statement amounts and dates. |
| Reporting module | `DTOs/ReportDefinition.php`, `Services/ReportCatalog.php`, `Services/ReportQueryBuilder.php` | Use the workspace calendar in the relevant registers, add currency context and stable ordering, and avoid cross-currency totals. |
| Rental frontend | `RentalReportsPage.tsx`, `RentalDashboardPage.tsx`, `RentalRunningChartReportPage.tsx`, `VehicleUseRegisterPage.tsx`, `rentalReportsApi.ts`, `runningChartApi.ts`, `resources/js/app/router.tsx` | Report discovery, permission and routing, vehicle assignment links, API requests, and export selection. |
| Rental frontend | `reports/FinancialReportPage.tsx`, `reports/RentalReconciliationReportPage.tsx`, `reports/OwnerDisbursementReportPage.tsx`, `reports/RentalRevenueReportPage.tsx`, `reports/VehicleProfitabilityReportPage.tsx`, `reports/LesseeOutstandingReportPage.tsx`, `reports/FleetUtilizationReportPage.tsx`, `reports/RentalIncidentReportPage.tsx`, `reports/VehicleRevenueLicenseReportPage.tsx` | Shared financial table rendering, applied filters, currency display, and report lookups. |
| Blade reports | `financial-report.blade.php`, `billing-cycle-statement.blade.php`, `fleet-utilization.blade.php`, `lessee-outstanding.blade.php`, `revenue-license.blade.php`, `running-chart-sheet.blade.php` | Share financial results across export formats and correct operational and billing displays. |
| Blade reports | `owner-disbursement.blade.php`, `rental-revenue.blade.php`, `vehicle-profitability.blade.php` | Replaced by the shared financial template. |
| Backend tests | `AuthenticatedRentalJourneyTest.php`, `RentalBillingDocumentTest.php`, `RentalReportsTest.php`, `RunningChartReportTest.php`, `EndToEndWorkflowTest.php`, `OwnerVehicleInternalUseTest.php`, `RunningChartFlexibleEntryTest.php` | Exercise posted owner and customer evidence, actual PDF, credit and currency handling, exception detection, and permission boundaries. |
| Frontend tests | `RentalDashboardPage.test.tsx`, `RentalReportsPage.test.tsx`, `RentalRunningChartReportPage.test.tsx`, `reports/RentalReports.test.tsx` | Exercise navigation, permission-sensitive report links, report tabs, and applied exports. |
| Guides | `docs/modules/vehicle_rental_complete_guide.md`, `docs/user-guides/vehicle_rental_user_guide.md` | Update available reports, calculations, document dates, and workflow instructions. |

## Verification

The starting revision passed 381 SQLite Vehicle Rental tests with 3,477 assertions, and 190 frontend Vehicle Rental tests across 39 files.

| Gate | Result |
| --- | --- |
| Full SQLite, `php vendor/bin/phpunit --do-not-cache-result --stop-on-failure --stop-on-error` | 1,660 tests and 16,642 assertions passed. |
| MariaDB 10.4.32, `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'VehicleRental\|Reporting\|CoreModuleArchitectureTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest' --do-not-cache-result --stop-on-failure --stop-on-error` | 467 tests and 4,563 assertions passed on the completed files in a disposable database. |
| Final focused SQLite and MariaDB, filtered to `RentalReportsTest`, `RentalDashboardTest`, `RunningChartReportTest`, and the direct-statement regression | 18 tests and 312 assertions passed on each engine. |
| Financial workflow suite on SQLite and MariaDB, including `RentalBillingDocumentTest` and the posted deposit allocation journey | 39 tests on each engine. SQLite recorded 651 assertions and MariaDB recorded 649 before the last two statement-rendering assertions were loaded in that process. |
| `npm.cmd test -- --maxWorkers=3` | 186 files and 809 tests passed. The final report-specific frontend rerun passed all 5 tests. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, `npm.cmd run build` | All passed after the final frontend changes. |
| Pint | The full style check passed. The latest PHP changes also passed `php vendor/bin/pint --dirty --test`. |
| Routes | The Rental route list returned 145 routes, including reconciliation JSON and export endpoints. |
| Markdown and worktree whitespace | The two dated records pass an isolated Markdown lint check. The repository-wide Markdown run surfaced existing documentation violations. `git diff --check` passed. |

Early broad runs exposed a direct-statement line-total field error. The statement now reads the stored invoice-line total and the regression verifies the rendered amount. Another run loaded the earlier fleet payload with the revised print view. The view now accepts a payload without the new supply count during a rollout. The full SQLite process started before the last fleet report assertions and print adjustment. Fresh report-focused runs used the completed files on both engines.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- Repository <https://github.com/kasunvimarshana/AutoERP>
