# Linked Financial Documents payment and reconciliation audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

Audited Linked Financial Documents for customer and owner agreements from `f1ac3ae14`. The corrections align settlement status and eligibility, make payment and allocation evidence consistent, close the balances of voided drafts, and reconcile the deposit and agreement summaries with their scoped records. The configured local database was inspected read-only. It held nine linked documents, one posted receipt with two active allocations, and ten referenced Finance journals. [Audit findings and local reconciliation](../notes/2026-12-06-linked-financial-document-reconciliation-audit.md)

## Changed files

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Payment/Enums` | `PaymentSourceType.php` | Share the source identities used to recognize held rental deposits. |
| `app/Modules/Payment/Services` | `PaymentDocumentLifecycleService.php`, `PaymentReversalService.php`, `PaymentUnappliedBalanceService.php` | Close voided pending allocations and cancel unapplied balances in the owning transaction. Reuse balance cancellation for reversals. |
| `app/Modules/VehicleRental/Services` | `AgreementFinancialSummaryService.php`, `DepositReceipts.php`, `RentalDepositAllocationPolicy.php`, `RentalPaymentService.php` | Align deposit dates, party and currency scope, collection and unapplied amounts, historical deposit handling, and authorized net account figures. |
| `app/Modules/VehicleRental/Services` | `RentalBillingDocumentService.php`, `RentalChargeDocuments.php`, `RentalDocumentSettlement.php`, `RentalInvoiceQuery.php` | Resolve agreement links consistently, classify overdue partial settlements, share open-charge eligibility, and use the same scoped payment evidence in detail and statements. |
| `app/Modules/VehicleRental/Tests` | `AgreementFinancialAdjustmentsTest.php`, `AuthenticatedRentalJourneyTest.php`, `RentalBillingDocumentTest.php` | Verify conflicting agreement sources, future deposit dates, actual deposit balances, settlement and payment evidence, historical deposit isolation, and payment voids. |
| `resources/js/modules/vehicle-rental` | `AgreementFinancialSummaryPanel.tsx`, `AgreementPaymentModal.tsx`, `CustomerInvoicesPage.tsx`, `DepositPanel.tsx`, `RentalBillingDocumentDetailModal.tsx`, `RentalDocumentStatusBadge.tsx`, `RentalInvoicesAndBillsPage.tsx`, `SupplierBillsPage.tsx` | Display the same settlement label across Rental views, distinguish payment dates and print actions, and show collectible and unapplied deposits with permission-scoped agreement figures. |
| `resources/js/modules/vehicle-rental` | `agreementApi.ts`, `depositApi.ts`, `rentalBillingApi.ts`, `RentalInvoicesAndBillsPage.test.tsx` | Type the updated responses and verify settlement labels, payment dates, and receipt or payment record actions. |
| `resources/views/reports/vehicle-rental` | `billing-cycle-statement.blade.php` | Print the payment date, application date, and tender references. |
| `docs/notes` | `2026-12-06-linked-financial-document-reconciliation-audit.md` | Record the accounting evidence, findings, and local reconciliation. |

## Verification

- The original focused SQLite suite passed 54 tests and 1,219 assertions. The original Vehicle Rental frontend suite passed 208 tests in 39 files.
- Fresh focused SQLite runs passed 3 tests and 306 assertions across document linking, payment evidence, and deposit handling, then 18 tests and 505 assertions across the Rental payment flows and authenticated document and deposit journeys.
- `php vendor/bin/phpunit --do-not-cache-result` passed all 1,713 tests and 18,230 assertions on SQLite.
- `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` passed all 1,713 tests and 18,230 assertions on disposable MariaDB 10.4.32.
- `php vendor/bin/phpunit --do-not-cache-result --filter 'ModuleMigrationBaselineTest|HistoricalRetentionMigrationTest'` passed 2 tests and 25 assertions.
- `npm test -- --pool=threads --maxWorkers=1` passed all 843 tests in 189 files.
- `npm run typecheck`, `npm run lint`, `npm run build`, `php vendor/bin/pint --test`, targeted `markdownlint-cli2 --no-globs`, and `git diff --check` passed.
- The configured local customer invoice and owner voucher produced matching detail and statement statuses and valid one-page A4 PDF statements. The customer statement included its applied receipt. The owner statement had zero cash disbursements and showed its applied credits.
- The compiled Rental route returned HTTP 200 with its built assets. The browser bridge reported a closed transport and the Windows native pipe was unavailable. Browser acceptance therefore remains a verification gap. Authenticated API tests and React interaction tests cover the affected workflows.

The initial long-running PHP suites loaded different source revisions while edits were in progress. The initial frontend suite lost a worker under concurrent load. The passing full runs used the final source.

## Author and maintainer

- **Lead Architect and Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
