# Linked Financial Documents audit and corrections

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Reviewed the customer and owner agreement workflows from `1a3d428c8`. The summary now reconciles posted charges, receipts, disbursements, applied credits, and open balances in the agreement currency. Unposted amounts remain visible as pending. The linked-document table opens the scoped Rental detail and uses the recorded document type, with Owner Payable Voucher as the Rental title. The work also covers credit target validation and retry safety, scoped source searches, deposit settlement, and module entitlements. The existing database schema supports these changes. [Findings and coverage](../notes/2026-12-05-linked-financial-documents-audit.md)

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Invoice/Services` | `InvoiceFinancialPresentation.php`, `InvoicePrintService.php` | Reuse frozen document classification and the historical print fallback. |
| `app/Modules/VehicleRental/Http/Controllers` | `AgreementController.php` | Delegate agreement adjustment issuance to the owning service. Return the current invoice representation on issuance and replay. |
| `app/Modules/VehicleRental/Services` | `AgreementFinancialSummaryService.php` | Reconcile posted balances, pending charges and credits, posted and unposted deposits, currencies, and authorized actions. |
| `app/Modules/VehicleRental/Services` | `RentalBillingDocumentService.php`, `RentalInvoiceQuery.php` | Align agreement association, document details, statements, and searches with scoped source evidence and invoice balances. |
| `app/Modules/VehicleRental/Services` | `RentalChargeDocuments.php` | Validate adjustment inputs and current targets. Record the adjustment and optional idempotency key in the same transaction. |
| `app/Modules/VehicleRental/Tests` | `AgreementFinancialAdjustmentsTest.php`, `AuthenticatedRentalJourneyTest.php`, `RentalBillingDocumentTest.php` | Cover posted and unposted amounts, source and search scope, adjustment retries, deposits, and Owner voucher reconciliation. |
| `resources/js/modules/vehicle-rental` | `AgreementsPage.tsx`, `AgreementFinancialSummaryPanel.tsx`, `RentalBillingDocumentDetailModal.tsx` | Render scoped document actions and balances, enforce eligible credit targets, and cap deposit allocations. |
| `resources/js/modules/vehicle-rental` | `agreementApi.ts`, `rentalBillingApi.ts` | Align client types with document title, status, currency, and adjustment request fields. |
| `resources/js/modules/vehicle-rental` | `AgreementFinancialSummaryPanel.test.tsx`, `AgreementsPage.test.tsx`, `CustomerInvoicesPage.test.tsx`, `RentalInvoicesAndBillsPage.test.tsx`, `SupplierBillsPage.test.tsx` | Verify interactions, retry behavior, and updated document responses. |
| `docs/notes` | `2026-12-05-linked-financial-documents-audit.md` | Record findings, scope, resolutions, and verification gaps. |

## Verification

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite suite passed 1,703 tests and 17,657 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` with Rental, Invoice, Payment, migration baseline, and history retention filters | MariaDB 10.4.32 passed 571 tests and 5,015 assertions in the disposable test database. |
| Final focused SQLite and MariaDB runs | Each passed 70 tests and 1,242 assertions. The filter covered `AgreementFinancialAdjustmentsTest`, `AuthenticatedRentalJourneyTest`, `RentalBillingDocumentTest`, `RentalReportsTest`, `InvoicePrintServiceTest`, `ModuleMigrationBaselineTest`, and `HistoricalRetentionMigrationTest`. |
| `npm test -- --pool=threads --maxWorkers=1` | Passed all 189 files and 837 tests. |
| `npm run typecheck`, `npm run lint`, and `npm run build` | Passed. |
| `php vendor/bin/pint --test`, `git diff --check`, and targeted `markdownlint-cli2 --no-globs` | Passed. |

The first parallel frontend run exceeded the Windows host's available memory. The single-worker retry completed the full suite. Preliminary PHP runs that overlapped edits loaded mixed source revisions. The final full SQLite run and focused runs on both engines used stable source. The audit used disposable databases and automated browser-component tests. Production record reconciliation and manual browser acceptance remain outside this verification.

## Author and maintainer

- **Lead Architect and Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
