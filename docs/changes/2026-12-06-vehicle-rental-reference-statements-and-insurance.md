# Vehicle Rental owner statements and insurance expiry

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Reviewed the five-page rental report reference scan. Page 2 shows a vehicle statement with bill lines, a repair deduction, a payment, and a zero closing balance labeled as overpaid. Page 3 shows an owner statement covering six vehicles with one voucher, several deductions, and a zero closing balance. Its voucher row shows one vehicle. Both printed statements have blank opening amounts. Pages 4 and 5 repeat the same revenue licence page, with blank owner names in some rows and a blank generated date. The notes on page 1 request insurance expiry alongside the licence workflow.

The reports now carry opening balances forward, apply bills, credits, reversals, and settlement allocations by business date, and show the closing status by owner and currency, with a vehicle breakdown in the vehicle view. A voucher can cover multiple bills. The voucher summary groups those amounts and retains each bill allocation in the detail. Missing reversal dates surface as reconciliation issues and suppress affected balances. The insurance report uses recorded insurance documents and branch scope. The existing revenue licence report retains its licence evidence rules.

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/VehicleRental/Enums` | `OwnerReportType.php`, `RevenueLicenceEvidence.php` | Define statement variants and provide labels appropriate to the reported document type. |
| `app/Modules/VehicleRental/Http` and `app/Modules/VehicleRental/Routes` | `RentalReportsController.php`, `OwnerDisbursementReportRequest.php`, `api.php` | Validate statement variants and expose insurance report and export routes. |
| `app/Modules/VehicleRental/Services` | `OwnerAccountStatementService.php`, `OwnerDisbursementReportService.php`, `RentalFinancialReportTables.php`, `RentalReportDocuments.php` | Build balance rollforwards, bill and voucher details, and reliability indicators from scoped financial records. |
| `app/Modules/VehicleRental/Services` | `VehicleRevenueLicenseReportService.php` | Share expiry report logic between licence and insurance while preserving their separate evidence. |
| `app/Modules/VehicleRental/Tests` | `RentalReportsTest.php` | Verify period carry-forward, credits, reversal evidence, multi-vehicle allocation, branch isolation, and print content. |
| `resources/js/app` and `resources/js/modules/vehicle-rental` | `router.tsx`, `RentalReportsPage.tsx`, `rentalReportsApi.ts` | Register the insurance report and expose it from the report hub. |
| `resources/js/modules/vehicle-rental/reports` | `OwnerDisbursementReportPage.tsx`, `VehicleRevenueLicenseReportPage.tsx`, `RentalReports.test.tsx` | Add the statement variants and reuse the expiry screen with insurance-specific filters and labels. |
| `resources/views/reports/vehicle-rental` | `financial-report.blade.php`, `revenue-license.blade.php` | Support portrait owner statements and document-specific expiry printouts. |

## Verification

| Check | Result |
| --- | --- |
| SQLite `RentalReportsTest` | 15 tests and 337 assertions passed. |
| MariaDB `RentalReportsTest`, `RentalMultiAgreementPaymentTest`, and `PaymentReceiptTest` | 25 tests and 423 assertions passed. |
| Vitest report screen and hub tests | 10 tests across two files passed. |
| TypeScript, PHP Pint, and Markdown | Typecheck, dirty-file Pint, and Markdown lint for this record passed. |

This checkpoint covers the implemented reports. Live browser and PDF verification for the new views and the remaining vehicle creation and cheque navigation review are pending.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
