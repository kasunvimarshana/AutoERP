# Vehicle Rental licence expiry report and audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

Rechecked Vehicle Rental Reports from `96b2740f0` and expanded the existing revenue licence screen, API, and exports. The report supports renewal planning and identifies incomplete evidence using the current Vehicle and Rental schema. See the [design and acceptance criteria](../vehicle-rental/revenue-licence-expiry.md) and [audit findings](../notes/2026-12-05-vehicle-rental-licence-expiry-audit.md).

## Changed files

| Location | Change |
| --- | --- |
| `app/Modules/VehicleRental/Enums/RentalFleetOwnership.php`, `RevenueLicenceEvidence.php`, `RevenueLicenceExpiryStatus.php` | Define the report's ownership, evidence, and expiry values. |
| `app/Modules/VehicleRental/Http/Requests/VehicleRevenueLicenseReportRequest.php`, `Http/Controllers/RentalReportsController.php` | Validate the shared filter contract and export the full filtered result. |
| `app/Modules/VehicleRental/Services/VehicleRevenueLicenseReportService.php` | Resolve workspace-scoped licence evidence, classify civil-date expiry, filter and paginate, and provide matching totals and labels for all outputs. |
| `app/Modules/VehicleRental/Services/LesseeOutstandingReportService.php` | Use the workspace clock for both the report cutoff and generation timestamp. |
| `app/Modules/VehicleRental/Tests/RentalReportsTest.php` | Cover expiry boundaries, invalid and incomplete evidence, scope, pagination, and filter parity. |
| `resources/js/modules/vehicle-rental/rentalReportsApi.ts`, `RentalReportsPage.tsx`, `RentalReportsPage.test.tsx` | Align the typed API and report hub with the licence report. |
| `resources/js/modules/vehicle-rental/reports/VehicleRevenueLicenseReportPage.tsx`, `RentalReports.test.tsx` | Add search, filters, evidence, pagination, and export regression coverage. |
| `resources/views/reports/vehicle-rental/revenue-license.blade.php` | Present the same filter summary, evidence, and statuses in landscape print output. |
| `docs/vehicle-rental/revenue-licence-expiry.md`, `docs/notes/2026-12-05-vehicle-rental-licence-expiry-audit.md`, Rental module and user guides | Publish the design, assumptions, acceptance criteria, and findings. |

## Verification

The authenticated licence browser check combined status, evidence, and vehicle-status filters on mobile. It verified the zero-day window, inclusive date bounds, disabled export while filters were pending, and 52 matching vehicles across two screen pages and both export actions.

The downloaded PDF and Chrome print each kept all 52 vehicles in order on three A4 landscape pages with repeated table headings. An authenticated browser pass also exercised all nine populated Rental report screens and their print actions and PDF downloads. All seven shared Rental registers returned populated results in their five export formats. Both billing statements returned HTML, print, and PDF.

| Check | Result |
| --- | --- |
| Full SQLite profile | PHPUnit passed 1,705 tests and 17,764 assertions. |
| Disposable MariaDB 10.4.32 profile | The Vehicle Rental, Reporting, migration baseline, and historical retention filter passed 477 tests and 5,210 assertions. Final print layout was rechecked in Chrome and the server PDF generator after that run. |
| Focused SQLite | The report, billing document, dashboard, and migration checks passed 43 tests and 859 assertions. |
| Full frontend suite | Vitest passed 838 tests across 189 files in four shards, with one worker per shard. |
| Focused frontend | Vitest passed 13 checks across the Rental Reports hub, Running Chart report, and report screen test files after the final display changes. |
| Frontend build | `npm run build` passed after the final display changes. The gate used one Rayon thread and a bounded Node heap. |
| Static checks | PHP Pint, TypeScript, ESLint, Markdown lint, and `git diff --check` passed. |

## Author and maintainer

- **Lead Architect and Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
