# Customer invoice and Owner bill integrity

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

The Vehicle Rental review followed source evidence, draft and posted documents, payment and credit allocations, and the signed output for each party. The [audit findings](../notes/2026-12-01-rental-billing-integrity-audit.md) identify the resolved defects, the verification scope, and the accounting rules that still need a decision.

Both billing directions use their existing Invoice, Tax, Finance, and Payment contracts. Standalone usage keeps its existing source-allocation identity even when the invoice prints measured quantities. Draft cancellation preserves mileage and adopted settlement evidence. The provisional invoice remains active while a dependent billing document is active. The work uses the existing schema and performed no data repair.

## Files changed

| File | Change |
| --- | --- |
| `app/Modules/Invoice/Services/InvoiceFinancialPresentation.php` | Reconcile signed withholding and expose recorded ordinary tax components. |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Format line tax components for the recipient-facing layouts. |
| `app/Modules/VehicleRental/Http/Requests/RentalBillingDocumentRequest.php` | Validate business dates and exact decimal input at the request boundary. |
| `app/Modules/VehicleRental/Services/Invoice/VehicleRentalInvoiceRestorationHandler.php` | Protect provisional invoices with active dependent billing documents. |
| `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php` | Preserve exact quantities and rates on measured usage and keep reviewed extensions consistent. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` | Preserve assessed sources, expose recorded supply and party details, reconcile statements and register amounts, and complete Customer quotation additions. |
| `app/Modules/VehicleRental/Services/RentalChargeDocuments.php` | Store measured usage lines with commercial supply dates and retain one source allocation per assessment. |
| `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php` | Use exact mileage aggregation in cycle quotations and show measured overtime where the rate reconciles. |
| `app/Modules/VehicleRental/Tests/BaseRentBillingTest.php` | Verify inclusive tax evidence and its separation from withholding. |
| `app/Modules/VehicleRental/Tests/OwnerSettlementBillingTest.php` | Verify exact overtime extensions and preservation of an assessment through cancellation and reissue. |
| `app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php` | Verify document scope, statements, signed output, cancellation rollback, supply periods, and input validation. |
| `app/Modules/VehicleRental/Tests/UsageChargeBillingTest.php` | Verify party-specific measured quantities and one allocation per assessment. |
| `resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx` | Show recorded contact, supply, and line tax details, with accurate overtime captions. |
| `resources/js/modules/vehicle-rental/RentalBillingSummaryMoney.tsx` | Format the currency and precision of each summary bucket. |
| `resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.tsx` | Use the recorded currency and precision in both registers. |
| `resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.test.tsx` | Verify non-default currency formatting in the Owner register. |
| `resources/js/modules/vehicle-rental/RentalQuotationPreviewModal.tsx` | Describe the selected overtime tier rates accurately. |
| `resources/js/modules/vehicle-rental/rentalBillingApi.ts` | Type the additional billing details and currency precision. |
| `resources/views/invoice/partials/rental-financial-document.blade.php` | Itemize applicable tax amounts and distinguish inclusive and fixed components. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | List document allowances, adjustments, posted payments, and applied credits. |
| `docs/notes/2026-12-01-rental-billing-integrity-audit.md` | Record the audit scope, resolved defects, and remaining decisions. |

## Verification

| Command or check | Result |
| --- | --- |
| `php artisan test --compact` with the baseline Rental, RentalInvoice, and OwnerSettlement filter | 388 tests and 3,756 assertions passed. |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite suite passed 1,666 tests and 16,917 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` with VehicleRental, Invoice, Payment, Tax, migration baseline, and historical retention filters | Final broad MariaDB 10.4.32 run passed 716 tests and 5,778 assertions. |
| Final focused billing, Invoice calculation and print, migration baseline, and historical retention tests on SQLite and MariaDB 10.4.32 | Each engine passed 119 tests and 1,231 assertions. |
| `AuthenticatedRentalJourneyTest` on SQLite and MariaDB 10.4.32 | Each engine passed 14 tests and 373 assertions. |
| `npm.cmd test -- --pool=forks --maxWorkers=2` | 187 files and 819 tests passed. A focused run of the edited Rental workspaces passed 3 files and 14 tests. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, `npm.cmd run build` | Passed. |
| `php vendor/bin/pint --test`, `php vendor/bin/pint --test --dirty`, and `git diff --check` | Passed. |
| `markdownlint-cli2 --no-globs` on the audit and change records | Passed. |
| Signed Customer and Owner HTML and PDF | Verified distinct party data, posted payments, credits, expected balances, and one A4 PDF page for each representative fixture. |
| Read-only tenant inventory | One local tenant and zero operational Rental or billing transactions in the inspected models. |

The full SQLite and frontend runs started before the final edits. The focused reruns covered the final files. An earlier broad MariaDB run encountered a missing enum import. After correcting the import, the focused and broad MariaDB runs passed.

Focused backend checks used `php vendor/bin/phpunit --do-not-cache-result` with the named filters. MariaDB added `-c phpunit.mysql.xml` and used dedicated databases ending in `_test`. The billing filter included RentalBillingDocumentTest, RentalQuotationPreviewTest, OwnerSettlementBillingTest, UsageChargeBillingTest, BaseRentBillingTest, TwoStageInvoicingTest, InvoiceCalculationServiceTest, InvoicePrintServiceTest, ModuleMigrationBaselineTest, and HistoricalRetentionMigrationTest.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
