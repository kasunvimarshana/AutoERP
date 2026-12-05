# Vehicle Rental Reports follow-up corrections

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Re-audited the reports and exports from `72136b861`. The fixes align report figures with the business dates, amounts, and source relationships recorded by Invoice, Payment, Finance, and Rental. The update uses the existing schema. See the [audit findings](../notes/2026-12-05-vehicle-rental-reports-follow-up-audit.md).

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/VehicleRental/Services` | `LesseeOutstandingReportService.php`, `RentalReportDocuments.php`, `RentalFinancialReportTables.php`, `RentalReconciliationReportService.php` | Apply the posting cutoff to historical aging. Reuse invoice tax, withholding, and document title presentation. Compare credit allocations and ledger source evidence with the recorded balances and posting plans. |
| `app/Modules/VehicleRental/Services` | `FleetUtilizationReportService.php`, `RunningChartReportService.php`, `RentalReportDistance.php`, `VehicleProfitabilityReportService.php`, `RentalDashboardService.php` | Preserve recorded mileage, driver and vehicle evidence, agreement identities, and expense currency. Validate assignment sheet scope and round per-kilometre rates at the currency precision. |
| `app/Modules/VehicleRental/Services` | `RentalBillingDocumentService.php`, `TwoStageInvoicingService.php` | Supply document and party context and the workspace generation time to statements. |
| `app/Modules/VehicleRental/Tests` | `RentalReportsTest.php`, `RunningChartReportTest.php`, `RentalBillingDocumentTest.php` | Cover posting cutoffs, recorded tax adjustments, damaged ledger evidence, six-decimal mileage, fleet history, and Running Chart scope and presentation. |
| `resources/js/modules/vehicle-rental` | `RentalRunningChartReportPage.tsx`, `RentalRunningChartReportPage.test.tsx`, `rentalReportsApi.ts`, `runningChartApi.ts` | Use the sheet API's agreement and format on deep links and match the printed mileage evidence. |
| `resources/js/modules/vehicle-rental/reports` | `FinancialReportPage.tsx`, `FleetUtilizationReportPage.tsx`, `RentalReports.test.tsx` | Show the generated report period and fleet status cutoff. Preserve mileage precision on screen. |
| `resources/views/reports/vehicle-rental` | `billing-cycle-statement.blade.php`, `fleet-utilization.blade.php`, `lessee-outstanding.blade.php`, `rental-incidents.blade.php`, `revenue-license.blade.php`, `running-chart-sheet.blade.php` | Render the correct statement labels, preserve significant digits, and fit populated 31-day sheet evidence on A4. Give previews a working print action and remove PDF links that requested HTML again. |
| `docs/notes` | `2026-12-05-vehicle-rental-reports-follow-up-audit.md` | Record findings, scope, and unresolved evidence needs. |

## Verification

The populated 31-day owner sheet rendered on one A4 landscape page in Chrome and the server PDF generator. Extracted text and visual inspection confirmed that both endpoints preserved the full date range, six-decimal distance, garage mileage, overtime totals, signature block, and footer.

All nine specialized reports opened from an authenticated Chrome session with populated fixture data and returned print previews and downloadable PDFs. All seven shared Rental registers returned populated data and served HTML, print, CSV, XLSX, and PDF exports. Customer and owner billing statements served HTML, print, and PDF with the recorded six-decimal test amount.

A reconciliation fixture with 225 exceptions returned the same ordered records across five API pages and both full exports even when the export request included a page filter. The PDF kept all 225 records within the page margins and repeated its table headers across eight pages.

| Check | Result |
| --- | --- |
| Full SQLite suite | `php vendor/bin/phpunit --do-not-cache-result --stop-on-failure` passed 1,703 tests and 17,690 assertions after the final changes. |
| MariaDB 10.4.32 module profile | The Vehicle Rental, Reporting, migration baseline, and historical retention filter passed 475 tests and 5,129 assertions before the final statement and preview changes. |
| Final report and billing filter | The report, dashboard, billing document, two-stage invoicing, migration baseline, and historical retention filter passed 76 tests and 1,078 assertions on each of SQLite and MariaDB after the final changes. |
| Full frontend suite | `npm test -- --pool=threads --maxWorkers=1 --shard=N/4` passed all 837 tests across 189 files. Four single-worker shards completed after the unsharded run exhausted the host's available memory. |
| TypeScript, ESLint, and Vite | `npm run typecheck`, `npm run lint`, and `npm run build` passed. The Vite retry used one Rayon thread and a bounded Node heap on this host. |
| Code and document style | `php vendor/bin/pint --test`, Markdown lint for the two audit records, and `git diff --check` passed. |

## Author and maintainer

- **Lead Architect and Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
