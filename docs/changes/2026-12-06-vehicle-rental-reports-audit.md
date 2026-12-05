# Vehicle Rental Reports audit and corrections

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Reviewed Vehicle Rental Reports from `e9fa190b5`. The audit traced the specialized reports, shared Reporting catalogue, dashboard, and billing statements through their source records, workspace permissions, calculations, API responses, screens, and exports. The [audit findings](../notes/2026-12-06-vehicle-rental-reports-audit.md) describe the corrected discrepancies and the evidence still required for unresolved historical records. The corrections use the existing schema.

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Payment/Services` and `app/Modules/Payment/Tests` | `PaymentReversalService.php`, `HistoricalPaymentReversalTest.php` | Record authoritative allocation reversal dates and verify the historical balance around a whole-payment reversal. |
| `app/Modules/Reporting/Services` | `CustomerOutstandingAsOfBalances.php` | Read the whole-payment business date for legacy allocations recorded in the original payment journal. |
| `app/Modules/VehicleRental/Models` | `BillingCycleItem.php` | Preserve the archived vehicle relation on historical billing items. |
| `app/Modules/VehicleRental/Services` | `RentalReportDistance.php`, `RunningChartReportService.php` | Correct chart overlap, replacement headings, owner assignment selection, and displayed remarks. |
| `app/Modules/VehicleRental/Services` | `LesseeOutstandingReportService.php`, `OwnerDisbursementReportService.php` | Align aging with receivable eligibility and retain bill and withholding results when a settlement reversal date needs investigation. |
| `app/Modules/VehicleRental/Services` | `RentalBillingDocumentService.php`, `RentalReportDocuments.php`, `RentalReconciliationReportService.php`, `RentalFinancialReportTables.php` | Scope source evidence, preserve agreement and vehicle attribution, and reconcile posting and balance discrepancies. |
| `app/Modules/VehicleRental/Tests` | `RentalReportsTest.php`, `RunningChartFlexibleEntryTest.php`, `RunningChartReportTest.php` | Cover overlapping charts, replacements, historical eligibility, owner reversals, branch scope, archived vehicles, and journal and balance discrepancies. |
| `resources/js/modules/vehicle-rental` | `RentalRunningChartReportPage.tsx`, `RentalRunningChartReportPage.test.tsx`, `rentalReportsApi.ts` | Follow assignment navigation and carry authoritative report dates through the API contract. |
| `resources/js/modules/vehicle-rental/reports` | `FinancialReportPage.tsx`, `LesseeOutstandingReportPage.tsx`, `RentalReports.test.tsx` | Clear stale export errors and use the generated aging cutoff for PDF and print. |
| `docs/modules` and `docs/notes` | `vehicle_rental_complete_guide.md`, `2026-12-06-vehicle-rental-reports-audit.md` | Document the revised mileage treatment, audit findings, and verification boundaries. |

## Verification

| Check | Result |
| --- | --- |
| SQLite | The full suite passed 1,705 tests and 17,781 assertions. The final focused run passed 56 tests and 981 assertions across Rental reports, billing documents, historical payment reversals, customer aging, and migration guards. |
| MariaDB 10.4.32 | The disposable Vehicle Rental and Reporting profile passed 477 tests and 5,227 assertions. The subsequent focused profile, including legacy whole-payment reversal and historical balance coverage, passed 56 tests and 981 assertions. |
| Frontend | Vitest passed 839 tests across 189 files in four shards. The focused rerun passed 12 tests after the aging date and export changes. |
| Code and build | TypeScript, ESLint, PHP Pint, the Vite production build, Markdown lint for the new records, and `git diff --check` passed. |
| Authenticated Chrome | All nine specialized reports displayed populated records and returned print previews and PDF downloads. The live aging retry verified the default workspace cutoff before applying a different date and exporting. The mobile incident screen and pending Running Chart filter behavior were also checked. |
| Shared reports and statements | The dashboard returned the fixture data. All seven shared Rental registers returned populated results and served HTML, print, CSV, XLSX, and PDF. Customer and owner billing statements served print HTML and PDF. |
| PDF rendering | Inspected A4 browser prints and server PDFs for all nine specialized reports and the two downloaded billing statements. Text and page bounds checks confirmed the expected references, monetary precision, and margins. |

Production records and physical printer output were outside the local verification environment.
The repository-wide Markdown check reported existing formatting issues in older files. The two new audit records were checked independently.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
