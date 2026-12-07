# Linked Financial Documents settlement and workflow corrections

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Audited customer and owner Linked Financial Documents from `55a98ab37`. The agreement, Rental registers, document detail, and single-document statement now use the same settlement status. The workflow preserves cancelled documents and their audit history, keeps standalone adjustments out of future billing after cancellation, and shows overpayments separately from open balances. The changes use the existing schema. [Audit findings](../notes/2026-12-06-linked-financial-document-status-audit.md)

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Invoice/Services` | `InvoiceStatusService.php` | Enforce the retired-source lifecycle rule during draft editing. |
| `app/Modules/VehicleRental/Enums` | `RentalDocumentBalanceStatus.php` | Define the Rental settlement states and printable labels. |
| `app/Modules/VehicleRental/Http` | `AgreementAdjustmentController.php`, `RentalBillingDocumentController.php`, `RentalBillingDocumentRequest.php` | Scope adjustment links, honor explicit statement formats, and validate settlement filters. |
| `app/Modules/VehicleRental/Models` and `Services/Invoice` | `AgreementAdjustment.php`, `VehicleRentalInvoiceRestorationHandler.php` | Preserve standalone adjustment history and distinguish it from authorized cycle adjustments. |
| `app/Modules/VehicleRental/Services` | `AgreementFinancialSummaryService.php`, `RentalBillingDocumentService.php`, `RentalDocumentSettlement.php`, `RentalInvoiceQuery.php` | Reconcile status and balances, scope document association and payment evidence, and reuse linked documents for expense allocations. |
| `app/Modules/VehicleRental/Services` | `DepositReceipts.php`, `OwnerSettlementBillingService.php`, `RentalChargeDocuments.php`, `RentalPaymentService.php`, `TwoStageInvoicingService.php` | Require a recorded balance for settlement and share the eligible cycle adjustment scope. |
| `app/Modules/VehicleRental/Tests` | `AgreementFinancialAdjustmentsTest.php`, `AuthenticatedRentalJourneyTest.php`, `RentalBillingDocumentTest.php`, `VehicleRentalCrudAuditAndEdgeCasesTest.php` | Verify status transitions, statement negotiation, balance precedence, history, authorization, and payment reversal. |
| `resources/js/modules/vehicle-rental` | `AgreementFinancialSummaryPanel.tsx`, `AgreementFinancialSummaryPanel.test.tsx`, `AgreementsPage.tsx`, `RentalBillingDocumentDetailModal.tsx` | Render settlement status and eligible actions, link expense documents, and refresh the matching agreement. |
| `resources/js/modules/vehicle-rental` | `CustomerInvoicesPage.tsx`, `RentalInvoicesAndBillsPage.tsx`, `SupplierBillsPage.tsx`, `RentalDocumentStatusBadge.tsx`, `rentalDocumentStatuses.ts`, `agreementApi.ts`, `rentalBillingApi.ts` | Share settlement labels and filters across the Rental registers and type the updated responses. |
| `resources/views/reports/vehicle-rental` | `billing-cycle-statement.blade.php` | Show the settlement label on the single-document statement. |
| `docs/notes` | `2026-12-06-linked-financial-document-status-audit.md` | Record findings and verification scope. |

## Verification

| Check | Result |
| --- | --- |
| Focused SQLite regression run | Passed 7 tests and 446 assertions across Rental status, payment reversal, adjustment cancellation, statement export, and historical read-only handling. |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite suite passed 1,713 tests and 18,177 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` | Full suite passed 1,713 tests and 18,177 assertions on disposable MariaDB 10.4.32. |
| `php vendor/bin/phpunit --filter 'ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | Passed 2 tests and 25 assertions. |
| `npm test -- --pool=threads --maxWorkers=1` | Full frontend suite passed 842 tests across 189 files. |
| Authenticated Chrome with disposable MariaDB data | Verified overdue and partially applied credit across the customer agreement, detail, and statement. Cancelled a draft and verified the table refresh and pending total. Filtered the customer register by partial credit and confirmed the owner's unpaid status in the agreement and detail. |
| `npm run typecheck`, `npm run lint`, and `npm run build` | Passed. |
| `php vendor/bin/pint --test`, `git diff --check`, and targeted `markdownlint-cli2 --no-globs` | Passed. |

Initial concurrent verification exceeded the Windows host's available memory. The completed backend runs and the single-worker frontend run verified the final source. The audit and browser checks used synthetic data. Live tenant balances and deployment-specific roles require separate reconciliation and acceptance.

## Author and maintainer

- **Lead Architect and Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
