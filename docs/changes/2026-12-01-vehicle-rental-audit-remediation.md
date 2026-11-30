# Vehicle Rental audit remediation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Context and changes

The audit traced booking, customer and owner agreements, physical custody, chart and incident evidence, billing, expenses, payments, vehicle finance, and reports across the React, HTTP, service, and database layers.

New reservation writes preserve explicit offsets and interpret legacy local values in the workspace timezone. Day filters apply the same civil calendar. A vehicle booking is confirmed under the physical vehicle lock and uses the dispatch availability rules. The create and edit screens show the source of preset values. Conversion shows the draft agreement defaults and the effect on the confirmation hold before submitting.

Fleet utilization counts distinct workspace dates touched by physical custody. The report uses actual handovers and returns, including custody beyond the planned return. Report screens and exports use the same generated filters. Profitability uses actual custodial evidence, finalized charts and cycles, and approved expense records. Direct customer usage charges follow the linked chart to the vehicle. Expenses enforce storage precision before persistence.

Existing migration history and stored operational records are preserved. The [audit findings](../notes/2026-12-01-vehicle-rental-audit.md) record remaining accounting decisions and verification gaps.

## Files changed

Backend paths below are relative to `app/Modules/VehicleRental/`. Frontend paths are relative to `resources/js/modules/vehicle-rental/`.

| Files | Changes |
| --- | --- |
| `Http/Controllers/RentalReservationController.php`, `Http/Requests/RentalReservationQueryRequest.php` | Use validated filters, civil dates, statuses, and paging. |
| `Http/Requests/StoreRentalReservationRequest.php`, `Http/Requests/UpdateRentalReservationRequest.php`, `Http/Requests/ConvertRentalReservationRequest.php` | Validate estimates against database precision and reject malformed conversion terms. |
| `Services/RentalReservationService.php` | Resolve workspace offsets and date filters, scope customer lookups, and enforce physical vehicle availability on confirmation. |
| `Http/Requests/StoreRentalExpenseRequest.php`, `Services/RentalExpenseService.php` | Bound amount precision and gross total, validate the business date, and normalize the expense type before fingerprinting. |
| `Models/VehicleUse.php`, `Services/FleetUtilizationReportService.php`, `Services/VehicleProfitabilityReportService.php` | Reuse the physical-custody overlap predicate, improve report calculations and financial evidence selection, and resolve human-readable vehicle names. |
| `Services/TwoStageInvoicingService.php` | Load make and model names for billing review. |
| `Tests/RentalReservationTest.php`, `Tests/RentalExpenseTest.php`, `Tests/RentalReportsTest.php` | Cover date boundaries, repeated local time, blocked booking, expense overflow, and custody and distance calculations. |
| `ReservationEditor.tsx`, `ReservationsPage.tsx`, `VehicleAvailabilityPage.tsx` | Expose booking dates and source values, retain the category, gate actions by permission, and review conversion before saving. |
| `ReservationEditor.test.tsx`, `ReservationsPage.test.tsx`, `VehicleAvailabilityPage.test.tsx` | Verify offset conversion, preserved instants, conversion review, and stale availability detection. |
| `reports/useRentalReport.ts`, `reports/FleetUtilizationReportPage.tsx`, `reports/LesseeOutstandingReportPage.tsx`, `reports/OwnerDisbursementReportPage.tsx`, `reports/RentalIncidentReportPage.tsx`, `reports/RentalRevenueReportPage.tsx`, `reports/VehicleProfitabilityReportPage.tsx`, `reports/VehicleRevenueLicenseReportPage.tsx` | Reuse abortable report generation and bind export to applied filters. Explain custody, profitability, and withholding inputs. |
| `reports/RentalReports.test.tsx` | Verify exports follow generated filters and report tabs select the requested report. |
| `resources/views/reports/vehicle-rental/fleet-utilization.blade.php`, `resources/views/reports/vehicle-rental/vehicle-profitability.blade.php` | Include calculation and source explanations in print and PDF output. |

## Verification

The starting revision passed 377 SQLite Vehicle Rental tests with 3,404 assertions and 187 frontend Vehicle Rental tests across 38 files.

| Gate | Result |
| --- | --- |
| Full SQLite, `php vendor/bin/phpunit --do-not-cache-result --stop-on-error --stop-on-failure` | 1,656 tests and 16,533 assertions passed on the final PHP files. |
| Focused SQLite, `php vendor/bin/phpunit --filter 'RentalReservationTest\|RentalExpenseTest\|RentalReportsTest\|AuthenticatedRentalJourneyTest\|TwoStageInvoicingTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest' --do-not-cache-result` | 74 tests and 876 assertions passed on the final PHP files. |
| MariaDB 10.4.32, `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'VehicleRental\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest\|CoreModuleArchitectureTest' --do-not-cache-result` | 387 tests and 3,520 assertions passed on a disposable database. The focused filter from the SQLite row then passed all 74 tests and 876 assertions on the final PHP files. |
| `npm test` | 185 files and 808 tests passed. The final Vehicle Rental rerun passed 38 files and 189 tests. |
| `npm run typecheck`, `npm run lint`, and `npm run build` | Passed. |
| `php vendor/bin/pint --dirty --test` | Passed on the final PHP files. |
| `php artisan route:list --path=api/v1/vehicle-rental --except-vendor` | Returned 143 Rental routes. |
| Markdown lint and `git diff --check` | Passed for the two dated audit records and the worktree diff. |

The first full SQLite process loaded the VehicleUse model before its new custody scope was added and read the updated report services afterward. The full SQLite result above is from a fresh process started after the PHP changes were complete.

## Author and maintainer

- Lead Architect & Developer: Kasun Vimarshana
- Email: <kasunvmail@gmail.com>
- Phone: +94713525253
- Repository: <https://github.com/kasunvimarshana/AutoERP>
