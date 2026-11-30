# Vehicle Rental invoice, billing, and payment reconciliation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Context

Rental had different rules for choosing an agreement invoice, settling a party balance, and applying a deposit. The payment retry protected creation without protecting allocation. Credit notes could post in the charge direction, and billing totals could include unposted or mixed-currency amounts. The changes preserve the existing Invoice, Payment, Finance, and Tax responsibilities and use the current database schema.

The configured local database had zero invoice or payment records. The [financial audit](../notes/2026-12-01-vehicle-rental-financial-audit.md) records the reconciliation scope and the remaining populated-data checks.

Rental payment creation and deposit allocation now require `expected_version`. Payment and billing workflows that perform several lifecycle actions check the permission for each action. A summary with multiple currencies provides `by_currency` totals and returns null for combined monetary totals.

## Files changed

| Location and files | Changes |
| --- | --- |
| Invoice `Http/Controllers/InvoiceController.php`, `Services/InvoiceBalanceProvider.php`, `Services/InvoiceBalanceUpdater.php` | Exclude credit notes from cash settlement. Enforce credit document scope, currency, party, and status. Load payable balances together. |
| Invoice `Services/InvoiceCreationService.php`, `Services/InvoicePostingPlanService.php`, `Services/TaxedSourceInvoiceFactory.php`, `Services/Tax/InvoiceTaxDocumentMapper.php` | Build signed credit plans and tax snapshots, and prevent a legacy charge-direction credit draft from posting. |
| Payment `Contracts/PaymentAllocationPolicyInterface.php`, `Validators/PaymentValidationService.php`, `Services/PaymentReversalService.php` | Enforce owning-module allocation restrictions through shared Payment workflows. Verify reversal dates against active allocations. |
| Tax `Data/TaxableDocumentData.php`, `Services/TaxDocumentIntegrationService.php`, `Services/TaxSnapshotService.php`, `Tests/TaxEngineTest.php` | Carry credit direction into tax evidence and cover tax reductions and reversals. |
| Vehicle Rental `Http/Controllers/DepositReceiptController.php`, `Http/Controllers/RentalPaymentController.php`, `Http/Requests/RentalBillingDocumentRequest.php`, `Http/Requests/RentalPaymentRequest.php`, `Models/Agreement.php`, `Providers/VehicleRentalServiceProvider.php` | Check version, amount, date, and duplicate inputs. Use consistent currency identifiers and register the rental allocation policy. |
| Vehicle Rental `Services/RentalInvoiceQuery.php`, `Services/RentalChargeDocuments.php`, `Services/RentalExpenseService.php`, `Services/RentalDepositAllocationPolicy.php` | Resolve agreement membership from scoped source records and validate linked credits and security deposit settlement. |
| Vehicle Rental `Services/AgreementFinancialSummaryService.php`, `Services/DepositReceipts.php`, `Services/RentalAuthorization.php`, `Services/RentalBillingDocumentService.php`, `Services/RentalPaymentService.php`, `Services/TwoStageInvoicingService.php` | Reconcile live balances, gate financial actions, make payment retries and consolidation transactional, and separate currencies and unposted amounts. |
| Vehicle Rental `Tests/AgreementFinancialAdjustmentsTest.php`, `Tests/AuthenticatedRentalJourneyTest.php`, `Tests/RentalBillingDocumentTest.php`, `Tests/RentalMultiAgreementPaymentTest.php`, `Tests/RentalPaymentTest.php`, `Tests/TwoStageInvoicingTest.php` | Cover real API scope and version errors, same-party agreement isolation, replay protection, linked posting entries, and statement totals. |
| Rental UI `AgreementFinancialSummaryPanel.tsx`, `AgreementFinancialSummaryPanel.test.tsx`, `AgreementPaymentModal.tsx`, `AgreementPaymentModal.test.tsx`, `agreementApi.ts`, `depositApi.ts` | Preserve payment form input and retry identity. Show eligible documents, appropriate actions, and refund exchange rate and instrument details. |
| Rental UI `CustomerInvoicesPage.tsx`, `RentalBillingDocumentDetailModal.tsx`, `RentalBillingSummaryMoney.tsx`, `RentalInvoicesAndBillsPage.tsx`, `RentalInvoicesAndBillsPage.test.tsx`, `SupplierBillsPage.tsx`, `SupplierBillsPage.test.tsx`, `rentalBillingApi.ts`, `reports/OwnerDisbursementReportPage.tsx` | Show per-currency totals, link to invoice review, and label recorded withholding. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Show posted and unposted balances on the same statement. |

PHP module paths are relative to their directory under `app/Modules/`. Rental UI paths are relative to `resources/js/modules/vehicle-rental/`.

## Verification

The starting revision's preceding audit recorded 1,656 passing SQLite tests and 808 passing frontend tests.

| Check | Result |
| --- | --- |
| Full SQLite, `php vendor/bin/phpunit --do-not-cache-result --stop-on-error --stop-on-failure` | 1,657 tests and 16,562 assertions passed. |
| Final focused SQLite for quotation, rental documents, authenticated rental journeys, adjustments, and shared Vehicle Service settlement | 125 tests and 1,311 assertions passed. |
| MariaDB 10.4.32 with `php vendor/bin/phpunit -c phpunit.mysql.xml`, filtered to Vehicle Rental, related Invoice, Payment and Tax paths, architecture, and schema retention | 425 tests and 3,754 assertions passed against a disposable database. |
| MariaDB on the final quotation code, filtered to `RentalQuotationPreviewTest` and `test_quotation_preview_endpoint_returns_itemized_preview_without_creating_database_records` | 5 tests and 103 assertions passed. |
| `npm.cmd test -- --maxWorkers=3` | 186 files and 809 tests passed. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed. The production build transformed 809 modules. |
| `php vendor/bin/pint --test` and final `php vendor/bin/pint --dirty --test` | Passed. |
| `php artisan route:list --path=api/v1/vehicle-rental --except-vendor` | 143 routes. |
| Markdown lint and `git diff --check` | Passed. |

The broad backend runs started before the last quotation changes. Fresh focused runs on both engines covered the final quotation code. The earlier broad verification exposed a shared print view that also needed the unposted balance field and a SQLite date comparison that treated same-day allocation timestamps as later dates. Both were corrected and covered by the passing runs.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- Repository <https://github.com/kasunvimarshana/AutoERP>
