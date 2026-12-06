# Vehicle Rental report coverage and work queues

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

The audit started from `73a5d8ea5` and traced the operational, compliance, billing, settlement, and fleet finance workflows through their report entry points and source records. It identified nine missing reports for daily decisions and a fleet utilization denominator that included dates outside recorded supply. The [audit and design](../notes/2026-12-06-vehicle-rental-report-coverage-audit.md) lists the report inventory, data ownership, metric definitions, and remaining evidence gaps.

The Rental report hub now exposes the new reports with source-specific access rules, links to the shared Rental registers when Reporting is available, and offers HTML, print preview, and PDF using the same filters as the screen. Fleet Utilization uses verified company or owner lease supply days and shows the resulting custody coverage. The implementation uses the current schema.

## Changed files

File names in each row are relative to the directory in that row.

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/VehicleRental/Enums` | `RentalWorkReport.php` | Defines supported work reports and their titles. |
| `app/Modules/VehicleRental/Http/Controllers` | `RentalReportsController.php` | Returns the same table data through JSON, HTML, print, and PDF. |
| `app/Modules/VehicleRental/Http/Requests` | `RentalWorkReportRequest.php` | Validates date ranges and report options and resolves the workspace. |
| `app/Modules/VehicleRental/Routes` | `api.php` | Registers report and export endpoints. |
| `app/Modules/VehicleRental/Services` | `FleetUtilizationReportService.php`, `RentalWorkReportService.php` | Calculates verified civil supply coverage and reads scoped operational and financial report evidence. |
| `app/Modules/VehicleRental/Tests` | `RentalReportsTest.php`, `RentalWorkReportTest.php` | Covers supply windows, lifecycle and date filters, branch isolation, permissions, and exports. |
| `resources/js/app` | `router.tsx`, `access/commerceRouteEntitlements.ts` | Enables navigation and direct links through tenant access rules. |
| `resources/js/modules/vehicle-rental` | `RentalReportsPage.tsx`, `RentalReportsPage.test.tsx`, `rentalReportsApi.ts` | Adds discoverable report links, access checks, and typed requests and responses. |
| `resources/js/modules/vehicle-rental/reports` | `FinancialReportPage.tsx`, `FleetUtilizationReportPage.tsx`, `RentalReports.test.tsx`, `RentalWorkReportPage.tsx`, `rentalWorkReports.ts` | Provides filters, pagination, export actions, the revised fleet measure, and UI regressions. |
| `resources/views/reports/vehicle-rental` | `fleet-utilization.blade.php` | Displays the revised fleet measure and uncovered custody in exported reports. |
| `docs` | `changes/2026-12-06-vehicle-rental-report-coverage.md`, `notes/2026-12-06-vehicle-rental-report-coverage-audit.md`, `user-guides/vehicle_rental_user_guide.md` | Records the design, coverage, verification, and operator workflow. |

## Verification

| Check | Result |
| --- | --- |
| `php artisan test` | Passed 1,711 tests and 17,998 assertions on SQLite. The starting revision passed 1,707 tests and 17,917 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml` | Passed 1,711 tests and 17,998 assertions on a disposable MariaDB 10.4.32 database. |
| `php artisan test --filter 'ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | Passed 2 tests and 25 assertions. |
| `npm test -- --maxWorkers=2` | Passed 842 tests across 189 files. The starting revision passed 841 tests. An earlier parallel run exhausted available memory. |
| `npx vitest run resources/js/modules/vehicle-rental/RentalReportsPage.test.tsx resources/js/modules/vehicle-rental/reports/RentalReports.test.tsx --maxWorkers=2 --reporter=dot --silent=true` | Passed all 11 report UI tests after the final label edit. |
| `npm run typecheck`, `npm run lint`, `npm run build`, `php vendor/bin/pint --test`, `git diff --check` | Passed. |
| Chrome with a disposable MariaDB workspace | Opened all nine new report pages from the hub, verified the shared installment link and new Fleet Utilization column, applied return filters, reloaded the report URL, checked the populated print preview, and downloaded a valid PDF. |
| Markdown lint | The new audit and change record pass isolated lint. The changed user guide has the same 117 diagnostics as its starting revision. The repository-wide scan reports existing documentation issues. |

Deployment data and physical printer output require verification in their respective environments.
