# Customer rental invoice workflow

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

The Customer Rental Invoice brings together agreement charges, finalized Running Chart evidence, approved allowances, payments, and credits. The workflow uses Vehicle Rental for commercial sources, Invoice for document and balance state, Payment for receipts and allocations, and the established Tax and Finance posting services. The previous [billing integrity review](2026-12-01-rental-billing-document-integrity.md) describes the shared document contracts.

- Standalone mileage assessments reserve a contractual allowance period that can extend beyond their service date. Chart-based Customer cycles now check live standalone invoices across the allowance period at creation, attachment, and finalization. Standalone assessment and reissue check the reciprocal cycle reservation. Locks and the existing transactions protect source selection and rollback when a conflict occurs.
- A supplementary Customer document must use a business date on or after the provisional invoice date. A supplementary credit requires a posted provisional invoice. When the credit is posted, the existing balance updater applies it up to the amount due. The cycle statement reports applied credit and the remaining available credit separately from cash receipts.
- Daily driver charges and quotation usage lines show the recorded quantity and rate where the extension reconciles. The completed invoice carries the rental period and applicable vehicle and driver references. Vehicle attribution uses the workspace's civil days for both the review and issued lines. The detail view uses recorded counterparty information and displays all three overtime tiers.
- PDF, detail, and single-document statements retain significant digits beyond the configured currency precision when recorded amounts require them. This makes the charge, tax, settlement, and balance figures reconcile without changing the shared posting precision. Longer signed invoices can continue onto another A4 page with the balance table kept together.

The changes use existing schema, immutable source calculations, and recorded invoice data. Deploying the code requires no data migration. A failed billing request rolls back its changes in the existing transaction. The representative tests use synthetic transactions. Reconciliation of historical standalone mileage, older unapplied credits, and posted documents requires populated data. Agreement rules for cycle mileage across multiple allowance windows and Finance policy for settling amounts below the currency minor unit remain open.

## Files changed

| File | Change |
| --- | --- |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Render exact recorded rental amounts, including taxes and settlements. |
| `app/Modules/VehicleRental/Services/Invoice/RentalInvoicePrintLayoutProvider.php` | Include assigned driver references in the rental print layout. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` | Use recorded party details and reconcile quotation line quantities and rates. |
| `app/Modules/VehicleRental/Services/RentalChargeDocuments.php` | Check standalone mileage and chart cycle coverage in both directions. |
| `app/Modules/VehicleRental/Services/RentalDriverPricing.php` | Expose the daily driver quantity and rate. |
| `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php` | Guard billing and credit timing, preserve charge references, and report applied and available credits. |
| `app/Modules/VehicleRental/Services/UsageChargeBilling.php` | Cover standalone mileage assessment, including zero-cost evidence. |
| `app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php` | Verify a signed itemized invoice, Finance posting, payment, credit, statement, exact balance, and A4 output. |
| `app/Modules/VehicleRental/Tests/RentalQuotationPreviewTest.php` | Reconcile quotation quantities, rates, and extensions. |
| `app/Modules/VehicleRental/Tests/TwoStageInvoicingTest.php` | Verify transaction rollback, posting chronology, credit consumption, and daily driver rates. |
| `app/Modules/VehicleRental/Tests/UsageChargeBillingTest.php` | Verify overlapping mileage protection and release of a cancelled invoice. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx` | Explain credit posting prerequisites and constrain document dates. |
| `resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx` | Show recorded tax identifiers, triple overtime, settlement labels, and exact amounts. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Type provisional document date and posting status in the review. |
| `resources/js/modules/vehicle-rental/rentalBillingApi.ts` | Type recorded party tax identifiers. |
| `resources/views/invoice/partials/rental-financial-document.blade.php` | Keep line deductions with the associated charge and group document references. |
| `resources/views/invoice/partials/rental-style.blade.php` | Arrange print references in two columns. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Preserve stored statement precision and show available credit. |

## Verification

The invoice regression exercises a charge total of 30,746.001234, followed by an applied payment of 10,000 and a credit of 100. The detail, statement, and signed print show a remaining balance of 20,646.001234. The posted Finance journal reconciles to the recorded total.

| Command or check | Result |
| --- | --- |
| Baseline `php vendor/bin/phpunit --do-not-cache-result` with the initial billing and print filter | 71 tests and 797 assertions passed. |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite suite passed 1,667 tests and 16,992 assertions. |
| Focused billing, signed print, authenticated Rental journey, migration baseline, and historical retention tests | SQLite and MariaDB 10.4.32 each passed 103 tests and 1,440 assertions. |
| Final overlap, local custody day, supplementary credit, and signed print regressions | SQLite and MariaDB each passed 4 tests and 127 assertions after the final locking change. |
| `npm.cmd test -- --pool=forks --maxWorkers=2` | 187 files and 819 tests passed. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed. |
| `php vendor/bin/pint --test`, `php vendor/bin/pint --test --dirty`, `git diff --check`, and Markdownlint | Passed. |

The full SQLite run started before the final custody timezone and lock ordering edits. The focused runs covered the custody timezone change. The final four regression tests covered both edits. The focused backend filter included `TwoStageInvoicingTest`, `RentalBillingDocumentTest`, `UsageChargeBillingTest`, `RentalQuotationPreviewTest`, `AuthenticatedRentalJourneyTest`, `InvoicePrintServiceTest`, `ModuleMigrationBaselineTest`, and `HistoricalRetentionMigrationTest`. MariaDB used `phpunit.mysql.xml` and the dedicated `autoerp_customer_invoice_20261201_test` database. Physical printing and simultaneous operator acceptance remain open.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
