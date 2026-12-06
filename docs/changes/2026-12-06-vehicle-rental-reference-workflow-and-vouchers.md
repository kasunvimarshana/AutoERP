# Vehicle Rental reference workflow and payment vouchers

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Re-audited the five-page reference scan against `7d53a3004`. Added the dedicated owner payment register and optional vehicle document entry requested in the scan. Checked voucher and cheque navigation, owner statement evidence, and licence and insurance report attribution. [Page-by-page findings](../notes/2026-12-06-vehicle-rental-reference-page-audit.md)

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Reporting/Services` and `app/Modules/VehicleRental/Services` | `ReportCatalog.php`, `RentalInvoiceQuery.php` | Register one row per owner voucher, verify attached rental bills in the same scope, and link to the existing Payment record. |
| `app/Modules/VehicleRental/Services` | `VehicleRevenueLicenseReportService.php`, `OwnerAccountStatementService.php`, `RentalReportDocuments.php`, `RentalFinancialReportTables.php` | Show current vehicle ownership evidence and normalize registration searches. Add owner codes and adjustment types to statements. |
| `app/Modules/Vehicle` | `VehicleController.php`, `StoreVehicleWithRelationsRequest.php`, `VehicleDocumentRequest.php`, `Vehicle.php`, `VehicleEngineTest.php` | Check document permission and validate civil dates on both entry paths. Reuse vehicle registration normalization and verify document rejection and persistence. |
| `app/Modules/VehicleRental/Tests` | `BuildsRentalFixture.php`, `RentalReportsTest.php` | Exercise branch scope, voucher identity and date, report output, ownership evidence, and statement detail. |
| `resources/js/modules/vehicle` | `VehicleCreatePage.tsx`, `VehiclePages.test.tsx`, `VehicleBasicFields.tsx`, `VehicleDocumentDraftEditor.tsx`, `VehicleDocumentTab.tsx` | Capture optional compliance evidence during vehicle creation and surface dates and validation messages in the owning form. |
| `resources/js/modules/vehicle-rental` | `RentalReportsPage.tsx`, `RentalReportsPage.test.tsx`, `rentalReportsApi.ts`, `VehicleRevenueLicenseReportPage.tsx`, `RentalReports.test.tsx` | Expose the voucher register and show vehicle ownership evidence in both expiry reports. |
| `resources/views/reports` | `revenue-license.blade.php`, `financial-report.blade.php`, `report.blade.php`, `header.blade.php`, `footer.blade.php` | Carry ownership evidence into print, fit statement details and repeating footers within the page, identify workspace currency, and show the correct row count label. |
| `docs/modules`, `docs/user-guides`, and `docs/notes` | `vehicle_rental_complete_guide.md`, `vehicle_rental_user_guide.md`, `2026-12-06-vehicle-rental-reference-page-audit.md` | Record report usage and reference discrepancies. |

## Verification

| Check | Result |
| --- | --- |
| Initial baseline | SQLite report, vehicle, shared reporting, multi-agreement payment, and receipt tests passed 48 tests and 681 assertions. |
| SQLite | The full suite passed 1,707 tests and 17,917 assertions. The final focused Reporting, Rental, Vehicle, and Finance contract run passed 41 tests and 662 assertions. |
| MariaDB | The Rental, Reporting, Vehicle, receipt, and migration suites passed 498 tests and 5,551 assertions on a disposable database. |
| Frontend | `npm test -- --maxWorkers=1 --shard=N/4` passed all four shards, totaling 841 tests across 189 files. `npm run typecheck`, `npm run lint`, and `npm run build` passed. |
| Formatting | `php vendor/bin/pint --test` and `git diff --check` passed. Markdown lint passed for the two new records. |
| Authenticated Chrome | Opened Rental Owner Payment Vouchers from the hub, downloaded PDF, CSV, and XLSX, and opened the synthetic voucher's existing cheque layout. Created a vehicle with two compliance records and an attached licence. Verified each expiry report and both owner statement variants on screen, in print preview, and in downloaded PDF files. |
| PDF pagination | Exported 120 mixed-currency vouchers with all references present, six decimal places preserved, and repeated headings and footers across four A4 pages. The representative voucher, expiry reports, and owner statements each fitted on one A4 page in Chrome print and PDF download. |

The browser checks used synthetic records. Historical openings and voucher allocations depend on the original posted records described in the page audit. Physical cheque printing was outside the local verification.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
