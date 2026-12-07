# Vehicle Rental report cutoffs and exports

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Re-audited Vehicle Rental reports from `c070e63da`, including the specialized screens, shared registers, dashboard, and billing statements. Corrected settlement chronology and statement detail, current-day aging when future business dates affect the live balance, vehicle attribution, report pagination, and print and export behavior. The changes use the existing schema. The audit records the source evidence that is still needed for unresolved historical records. [Audit findings](../notes/2026-12-06-vehicle-rental-report-cutoff-audit.md)

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/VehicleRental/Services` | `RentalReportDocuments.php`, `OwnerAccountStatementService.php`, `OwnerDisbursementReportService.php` | Verify scoped allocation reversal dates, apply activity on its business date, and show recorded owner bill adjustments and settlement coverage. |
| `app/Modules/VehicleRental/Services` | `LesseeOutstandingReportService.php`, `VehicleProfitabilityReportService.php`, `RentalReconciliationReportService.php` | Reconstruct cutoff balances when necessary, retain in-scope unattributed amounts, and recover from stale page requests. |
| `app/Modules/VehicleRental/Services` | `RentalDashboardService.php`, `RentalReportDistance.php`, `RentalFinancialReportTables.php` | Use recorded physical distance, show net allocations and adjustment details, and identify incomplete totals. |
| `app/Modules/Reporting/Services` | `CustomerOutstandingAsOfBalances.php` | Explain why missing business dates prevent a cutoff balance from being verified. |
| `resources/js/modules/vehicle-rental/reports` and `resources/views/reports/vehicle-rental` | `FinancialReportPage.tsx`, `financial-report.blade.php` | Show generation dates and date validation and keep portrait tables inside the printable width. |
| `resources/js/shared/utils` | `reportExport.ts`, `reportExport.test.ts` | Preserve JSON validation messages on binary requests and verify their client behavior. |
| `app/Modules/VehicleRental/Tests` | `RentalReportsTest.php`, `RentalDashboardTest.php` | Exercise cutoff, historical reversal, statement adjustment, attribution, stale page, and distance regressions. |
| `docs/modules` and `docs/user-guides` | `vehicle_rental_complete_guide.md`, `vehicle_rental_user_guide.md` | Update the report catalogue, routes, permissions, and cutoff and statement instructions. |
| `docs/notes` | `2026-12-06-vehicle-rental-report-cutoff-audit.md` | Record discrepancies, corrections, and evidence still required. |

## Verification

| Check | Result |
| --- | --- |
| Full SQLite | `php vendor/bin/phpunit --do-not-cache-result --stop-on-failure` passed 1,706 tests and 17,859 assertions during the audit. |
| SQLite report rerun | The final named report, aging, payment reversal, and migration guard run passed 34 tests and 621 assertions. |
| MariaDB | The disposable Vehicle Rental and Reporting profile passed 478 tests and 5,300 assertions. The subsequent named report, aging, payment reversal, and migration guard run passed 34 tests and 621 assertions. |
| Frontend | Vitest passed 840 tests across 189 files in four single-worker shards. TypeScript, ESLint, and the Vite production build passed. |
| Code style | Full PHP Pint and `git diff --check` passed. |
| Authenticated Chrome | Exercised all ten specialized reports and both owner statement variants against populated local records. Each displayed its data, opened a print preview, and downloaded a PDF. The insurance report displayed the policy independently of the vehicle's licence. |
| PDF rendering | Rendered the browser prints and downloads for all twelve views and the two downloaded billing statements. Each fixture fit on one A4 page. Verified the portrait statements' closing balance, status, signed adjustment, and margins in the final renders. |
| Related authenticated endpoints | The dashboard returned the fixture data. All seven shared Rental registers returned rows, and HTML, print, CSV, XLSX, and PDF worked. Both billing statements returned print HTML and PDF. |
| Markdown | Both audit records passed lint. The two existing guides went from 276 to 275 findings after correcting the billing statement link. The report documentation changes introduced zero new findings. |

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
