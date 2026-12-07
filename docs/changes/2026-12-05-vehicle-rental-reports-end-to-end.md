# Vehicle Rental Reports end-to-end audit and corrections

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

The audit started at `4c2ce4e6b`. It followed the nine specialized Vehicle Rental Reports through the hub, routes, permissions, lifecycle records, calculations, screens, and print, HTML, and PDF exports. It also checked the dashboard, shared Rental reporting catalogue, and billing statements. The [audit findings](../notes/2026-12-05-vehicle-rental-reports-audit.md) record the defects, corrections, and business decisions that require additional source evidence. The implementation uses the existing schema.

## Changed files

Paths in scoped rows are relative to the indicated directory.

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Invoice/Models` | `InvoiceCreditAllocation.php` | Resolve the source credit note for invoice-backed allocations. |
| `app/Modules/Payment/Contracts` and `app/Modules/Reporting/Services` | `HistoricalReceivableBalancesInterface.php`, `CustomerOutstandingAsOfBalances.php` | Include the entire as-of date and allow scoped callers to supply independently verified credits. |
| `app/Modules/VehicleRental/Enums` | `IncidentStatus.php`, `IncidentType.php` | Supply human-readable labels for recorded incident facts. |
| `app/Modules/VehicleRental/Http/Controllers` | `RunningChartReportController.php` | Use a safe PDF filename for company-fleet sheets and external reference values. |
| `app/Modules/VehicleRental/Services` | `RentalReportDocuments.php`, `OwnerDisbursementReportService.php`, `LesseeOutstandingReportService.php` | Trace signed owner allocation events and automatically applied credits by business date and retain significant decimal digits. |
| `app/Modules/VehicleRental/Services` | `RentalRevenueReportService.php`, `VehicleProfitabilityReportService.php`, `RentalFinancialReportTables.php`, `RentalReconciliationReportService.php`, `RentalBillingDocumentService.php` | Reconcile withholding, invoice totals, postings, and ledger lines. Load report vehicle and finalized chart evidence through their relationships. |
| `app/Modules/VehicleRental/Services` | `FleetUtilizationReportService.php`, `RentalDashboardService.php`, `VehicleRevenueLicenseReportService.php`, `RunningChartReportService.php`, `RentalIncidentReportService.php` | Correct fleet counts, historical odometers, mileage precision, licence precedence, owner sheet scope, signature captions, and incident evidence. |
| `resources/js/modules/vehicle-rental` | `RentalRunningChartReportPage.tsx`, `rentalReportsApi.ts`, `runningChartApi.ts` | Preserve generated filters and align chart and incident payloads with the screens. |
| `resources/js/modules/vehicle-rental/reports` | `FinancialReportPage.tsx`, `FleetUtilizationReportPage.tsx`, `LesseeOutstandingReportPage.tsx`, `RentalIncidentReportPage.tsx`, `VehicleRevenueLicenseReportPage.tsx`, `RentalReports.test.tsx` | Keep unapplied edits out of report requests, show licence and incident evidence, and keep report actions usable on narrow screens. |
| `resources/views/reports/vehicle-rental` | `financial-report.blade.php`, `fleet-utilization.blade.php`, `lessee-outstanding.blade.php`, `rental-incidents.blade.php`, `revenue-license.blade.php`, `running-chart-sheet.blade.php`, `billing-cycle-statement.blade.php` | Preserve printable margins, keep financial tables and the 31-day matrix within the page, and expose consistent evidence, cutoff, and print controls. |
| `app/Modules/VehicleRental/Tests` | `AgreementFinancialAdjustmentsTest.php`, `EndToEndWorkflowTest.php`, `RentalDashboardTest.php`, `RentalReportsTest.php`, `RunningChartReportTest.php` | Cover cutoff balances, superseding allocations, rendered incident and internal chart output, licence selection, and fractional readings. |
| `docs/modules`, `docs/user-guides`, and `docs/notes` | `vehicle_rental_complete_guide.md`, `vehicle_rental_user_guide.md`, `2026-12-05-vehicle-rental-reports-audit.md` | Document report dates, amounts, and attribution rules. |

## Verification

| Check | Result |
| --- | --- |
| Full SQLite | `php vendor/bin/phpunit --do-not-cache-result --stop-on-failure` passed 1,689 tests and 17,431 assertions. The subsequent focused run covering the report, billing, and permission paths passed 43 tests and 792 assertions. |
| MariaDB 10.4.32 | `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'VehicleRental\|Reporting\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest' --do-not-cache-result --stop-on-failure` passed 474 tests and 5,061 assertions on a disposable database. The final report, billing, permission, and schema rerun passed 45 tests and 817 assertions. |
| Frontend | Vitest passed 833 tests across 189 files in four shards with one worker per shard. The report-specific rerun after the final labels passed 15 tests across four files. |
| Type, style, and build | TypeScript, ESLint, Pint, the Vite production build, Markdown lint for the two new records, and `git diff --check` passed. |
| Authenticated Chrome | All nine specialized reports opened with populated data and produced a print preview and a downloadable PDF. The smoke test also checked the incident report on a narrow viewport and disabled export for an unapplied Running Chart edit. |
| PDF rendering | The nine browser prints and nine server PDFs each produced one A4 page for the fixture. Text extraction and rendered-page inspection confirmed the expected references, exact amounts, and margins. |
| Related authenticated endpoints | All seven shared Rental catalogue reports ran. Four had fixture rows. The customer and owner billing statements both returned printable HTML and one-page A4 PDFs with verified margins. |

Production records, physical printer output, and deployment acceptance were outside the local verification scope. Missing historical settlement dates require source evidence.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
