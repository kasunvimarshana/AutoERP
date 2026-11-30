# Vehicle Rental billing and Running Chart integrity

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Context and approach

This review started at `613426393`. The current module already uses one physical chart for combined entries and independent receivable and payable documents for each agreement. The changes concentrate on the handoff from chart to charge, draft review, repeat billing, and financial history. Invoice and Payment remain the systems of record for balances and settlement, and Finance owns posting.

The design follows source-level grouping and duplicate detection, a reviewable draft, and linked corrections for posted documents. [Oracle Receivables transaction validation](https://docs.oracle.com/cd/E26401_01/doc.122/f10570/T355475T382065.htm) · [Oracle Payables duplicate review](https://docs.oracle.com/cd/A60725_05/html/comnls/us/ap/duplinv.htm) · [Stripe invoice lifecycle](https://docs.stripe.com/invoicing/overview) · [Stripe credit notes](https://docs.stripe.com/invoicing/dashboard/credit-notes)

## Findings and changes

- **Resolved. Running Chart lifecycle.** One record can cover the Customer, the Owner, or both. Draft saves under the vehicle lock reject identical active entries that cover the same commercial side. A separate version-checked discard action keeps draft history and permits re-entry. The register takes suggested odometer and driver values from finalized records. Internal fleet entries use the dispatch's operating context. An edit that omits dates preserves the original offset inputs.
- **Resolved. Chart to billing.** Billing candidates and attachment validation use half-open windows in the workspace timezone. A chart must fit completely within the billing period for automatic pricing. Open billing cycles require detaching charts and recalculating before reversal. Direct Owner settlements retain links to the charts they consume. Existing assessed documents and overlapping live settlement sources block competing charges.
- **Resolved. Customer invoice review.** Cycle preview calculates current authorized adjustments in memory and leaves persisted draft items untouched. Finalization locks and links the adjustments it actually includes. Versioned draft overrides record an explicit addition or deduction with the original amount, replacement amount, and reason. Preview fingerprints detect changes to financial inputs before finalization. Overtime multiplies recorded minutes by the agreement rate before dividing by 60.
- **Resolved. Owner bill review.** The settlement screen shows itemized charges, formula details, adjustments, and net payable before the draft is saved. Charge overrides retain the source amount and reason in Invoice. Withholding uses the entered rate, agreement currency precision, and the updated gross amount. Source line identities distinguish billing months. When deductions exceed available payable, generation reports the shortage and preserves the pending deductions for review.
- **Resolved. Credit settlement.** Supplementary credit reduces the cycle tax total. An automatic credit allocation against a posted invoice requires a posted credit note and uses its actual total capped at the open invoice balance.

## Files changed

PHP files are under `app/Modules/VehicleRental/`. Frontend files are under `resources/js/modules/vehicle-rental/`.

| Files | Changes |
| --- | --- |
| `Enums/RunningChartAction.php`, `Enums/RunningChartEntryType.php`, `Enums/RunningChartStatus.php`, `Models/RunningChart.php` | Chart coverage, discard lifecycle, and immutable retention. |
| `Routes/api.php`, `Http/Controllers/RunningChartController.php`, `Services/RunningChartService.php`, `Services/RunningChartValidation.php`, `Services/RunningChartNumberService.php`, `Services/VehicleDriverReassignmentService.php` | Scoped actions, duplicate protections, scoped numbering, preserved date inputs, and exclusion of discarded charts from driver changes. |
| `Http/Controllers/BillingCycleController.php`, `Http/Controllers/OwnerSettlementBillController.php`, `Http/Requests/BillingCycleRequest.php`, `Http/Requests/OwnerSettlementBillRequest.php`, `Http/Requests/RentalBillingDocumentRequest.php` | Validated chart selection, amount changes, preview fingerprints, and bill inputs. |
| `Services/OvertimeCalculator.php`, `Services/OwnerSettlementBillingService.php`, `Services/RentalBillingDocumentService.php`, `Services/RentalChargeDocuments.php`, `Services/TwoStageInvoicingService.php` | Exact arithmetic, itemization, source links, draft reviews, and posting and reversal guards. |
| `Tests/OwnerSettlementBillingTest.php`, `Tests/RentalBillingDocumentTest.php`, `Tests/RunningChartFlexibleEntryTest.php`, `Tests/RunningChartTest.php`, `Tests/TwoStageInvoicingTest.php`, `Tests/VehicleRentalCrudAuditAndEdgeCasesTest.php` | Regression coverage for duplicate and stale writes, out-of-coverage periods, read-only draft previews, financial overrides, and safe reversal. |
| `BillingCycleWizardModal.tsx`, `OwnerSettlementModal.tsx`, `RentalBillingDocumentDetailModal.tsx`, `RentalOwnerBillPreviewModal.tsx`, `agreementApi.ts`, `rentalBillingApi.ts` | Itemized review, formula details, amount overrides, and conflict feedback. |
| `RunningChartRegisterPage.tsx`, `RunningChartsPanel.tsx`, `runningCharts.ts` | Audited draft discard and finalized chart defaults. |
| `OwnerSettlementModal.test.tsx`, `RentalOwnerBillPreviewModal.test.tsx`, `RunningChartRegisterPage.test.tsx` | Reviewed bill creation, deduction limits, stale input handling, and commercial and internal chart entry coverage. |

## Deployment and open decisions

- **Decision required.** Finance must agree how to carry forward part of a deduction and reconcile past capped settlements. An expense allocation or agreement adjustment still has a single invoice link. Cases above the available amount stay pending.
- **Decision required.** Confirm the applicable withholding policy and reconcile legacy estimates against posted tax records. The draft screen accepts an explicit percentage.
- **Decision required.** Combined charts share the recorded usage quantities across the two agreements. Where agreements require distinct overtime or mileage quantities, use separate Customer and Owner entries. A combined entry with different quantities on each side requires an approved measurement and override rule.
- **Historical evidence.** Older standalone Owner settlements can lack links to the Running Charts used to create them. Reconcile those bills before reversing historic chart evidence.
- **Verification gap.** Authenticated browser acceptance, simultaneous-writer contention, and populated staging verification remain open. Both local computer-use entry points returned a native pipe error.
- Existing migrations and records are preserved. Any rollback after operators discard charts must retain support for the stored `discarded` status so historical rows remain readable.

## Verification

The pre-change SQLite Vehicle Rental filter passed 374 tests and 3,258 assertions. The initial broader runs identified two fixture periods outside the Owner agreement coverage. The corrected billing-document tests then passed on SQLite and MariaDB with 19 tests and 196 assertions each.

| Check | Result |
| --- | --- |
| SQLite `php vendor/bin/phpunit --testsuite Unit,Feature --do-not-cache-result` | 416 tests and 4,262 assertions passed. |
| SQLite Modules with `--filter '/^Modules\\[A-K]/'` | 315 tests and 4,542 assertions passed. |
| SQLite Modules with `--filter '/^(?!Modules\\(?:[A-K]\|VehicleRental\\))/'` | 546 tests and 4,312 assertions passed. |
| SQLite Modules with `--filter '/^Modules\\VehicleRental\\/'` | 373 tests and 3,249 assertions passed. |
| MariaDB 10.4.32 with `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'VehicleRental\|HistoricalRetentionMigrationTest\|ModuleMigrationBaselineTest\|CoreModuleArchitectureTest' --do-not-cache-result` | 383 tests and 3,375 assertions passed against a disposable database. |
| `npm test` | All 185 test files and 804 tests passed. |
| Focused `npx vitest run OwnerSettlementModal` and `npx vitest run RunningChartRegisterPage` | 4 Owner bill tests and 9 Running Chart register tests passed. |
| `npm run typecheck`, `npm run lint`, and `npm run build` | Passed after the final Running Chart register change. |
| `php vendor/bin/pint --test` and final `php vendor/bin/pint --dirty --test` | Passed. |
| Markdown lint of this record | Passed. The root glob also reported existing Markdown issues outside this change. |
