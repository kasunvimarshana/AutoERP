# Vehicle Rental recipient invoice rebuild and reconciliation

## Scope

The review started at `69e6f118d`. It traced the registered VehicleRental provider and 147 API routes, the owning models and creation migrations, and the paths that feed customer receivables and owner payables. The earlier [operational audit](../notes/2026-12-01-vehicle-rental-audit.md), [financial audit](../notes/2026-12-01-vehicle-rental-financial-audit.md), [report audit](../notes/2026-12-01-vehicle-rental-report-audit.md), and [billing audit](2026-12-05-rental-invoice-generation-and-audit.md) provide context.

| Workflow | Trace |
| --- | --- |
| Reservations, agreements and custody | Reservations lead to agreements, which supply commercial terms and civil coverage. Scoped VehicleUse records carry dispatch, handover, replacements, returns and the relationship between customer and owner agreements. |
| Running charts and commercial charges | Finalized side-specific and combined charts supply measured distance, overtime by tier, air conditioning and overnight stays. Agreement rates, charge assessments and authorized decisions determine which facts become money. |
| Owner billing reference | The settlement service reconciles its date range, assessed charges and adopted cycles. It prepares itemized charges, confirmed recoveries, authorized adjustments, tax and withholding before creating the payable through Invoice and Finance. |
| Customer generation | The customer billing cycle gathers agreement rent, attached chart evidence, driver services, approved additions and allowances, and eligible expense recoveries. Advance, consolidated and supplementary documents use the same Invoice draft preparation for exact line extensions, sources, tax and Finance posting plans. |
| Settlement and delivery | Invoice owns posting and correction. Payment allocations supply posted receipts, applied security deposits and owner disbursements. Invoice credit allocations supply credits and current balances. Role-specific signed HTML and PDFs share the same recipient layout, financial tables and continuation identity. |
| Other Rental financial workflows | The trace also covered incidents and approved expense allocations, vehicle-finance payables, and the use of scoped invoice and payment data in the Rental registers, reconciliation and reports. |

## Findings and changes

| Status | Finding and correction |
| --- | --- |
| Resolved | Provisional invoices had their own creation builder. Their cycle header could keep estimated, pretax totals or replace an issued value when usage or a manual item changed. Advance and final creation now share itemization checks and tax preparation. The source records the stated charges, allowances and prepared document total. Draft calculations and issued totals have distinct fields. The statement derives its document total from the active documents, including credits, so historical provisional totals also reconcile. |
| Resolved | The customer invoice entry defaulted to issuing advance rent even when creating a complete invoice. It now starts with consolidated draft generation and preselects eligible chart evidence for review. The dated review identifies unattached finalized charts. The operator can still choose the agreement-only, advance and supplementary workflows. |
| Resolved | Usage could lose its measured quantity when converting minutes to six-decimal hours. Customer invoices, owner settlements and standalone usage now use the same exact measurement rules. Overtime uses hours or minutes when the recorded extension can be reproduced at that precision. The original formula and recorded charge explain a flat extension when neither unit reproduces the amount. |
| Resolved | Owner bills now carry assessed usage quantities and rates when they reconcile and preserve measured air-conditioning kilometres. Both sides can explain agreement rent proration. Owner deductions from confirmed expenses use the earlier of the bill date and period end as the cutoff. |
| Resolved | Historical customer invoice detail could show the reopened cycle's current chart selection. It now prioritizes the issued document's own side-specific chart sources. Legacy documents can use cycle evidence while that cycle still identifies the document as its finalized result. Reassignment preview uses the organization scope and the workspace's civil window. |
| Resolved | The dated draft review lacked the actual supply period, billed references and a visible allowance column. Those fields now come from the prepared draft. Both recipient PDFs keep numeric columns aligned and place the invoice or bill number on continuation pages. The payment rows and statement identify applied security deposits. |

## Files changed

| File | Responsibility |
| --- | --- |
| `app/Modules/Invoice/Contracts/InvoicePaymentMethodProviderInterface.php` | Describe the optional recipient-facing payment detail. |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Supply the formatted due date. |
| `app/Modules/Payment/Services/InvoicePaymentMethodProvider.php` | Identify an applied Rental security deposit from the posted payment source. |
| `app/Modules/VehicleRental/Services/BaseRentPreview.php` | Explain recorded agreement-date rent proration. |
| `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php` | Preserve measured usage and driver evidence, and respect the bill-date deduction cutoff. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` | Read document-specific chart evidence and retain the historical fallback. |
| `app/Modules/VehicleRental/Services/RentalChargeDocuments.php` | Apply the shared recorded-usage measurements to standalone documents. |
| `app/Modules/VehicleRental/Services/RentalUsagePricing.php` | Resolve exact quantities, rates and explanatory formulas for usage. |
| `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php` | Share draft preparation, keep issued totals distinct, resolve chart evidence, verify commercial coverage and feed the dated document review. |
| `app/Modules/VehicleRental/Tests/AuthenticatedRentalJourneyTest.php` | Verify a real security-deposit allocation appears in the statement. |
| `app/Modules/VehicleRental/Tests/OwnerSettlementBillingTest.php` | Verify measured air-conditioning lines. |
| `app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php` | Verify exact minute-based overtime, due dates, recipient privacy and signed output. |
| `app/Modules/VehicleRental/Tests/TwoStageInvoicingTest.php` | Verify provisional tax totals, unattached chart disclosure and historical invoice evidence. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx` | Review chart coverage and choose between draft billing workflows. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx` | Verify consolidated defaults and selection of available charts. |
| `resources/js/modules/vehicle-rental/RentalCycleDocumentPreview.tsx` | Show the prepared period, references, overrides and allowances. |
| `resources/js/modules/vehicle-rental/RentalInvoiceCreateModal.tsx` | Default the customer invoice entry to consolidated review. |
| `resources/js/modules/vehicle-rental/RentalOwnerBillPreviewModal.tsx` | Display the units in the owner preview. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Type the customer invoice review additions. |
| `resources/js/modules/vehicle-rental/rentalBillingApi.ts` | Type the owner preview measurement units. |
| `resources/views/invoice/partials/rental-financial-document.blade.php` | Render itemization, settlements and due dates with shared financial labels. |
| `resources/views/invoice/partials/rental-style.blade.php` | Align money columns and keep short settlement groups together. |
| `resources/views/invoice/print.blade.php` | Render the recipient PDF identity on each page. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Display the payment allocation description. |

## Verification

Read-only local verification found one tenant, one agreement of each side, one vehicle assignment, one finalized Customer cycle, two posted Customer invoices and one posted Owner bill. The cycle total agreed to the two invoices. Line, document, balance and control-account variances were zero for all three invoices, and the journal lines agreed to their posting plans. The local database contained zero charts, payment allocations, reservations, expenses, incidents and vehicle-finance agreements. Transactional test fixtures supply those cases.

Signed test output showed 30,746.001234 billed to the customer after a service allowance, a 10,000.00 receipt, a 100.00 applied credit and a balance of 20,646.001234. The owner test bill showed 19,000.00 after withholding, a 5,000.00 disbursement and 14,000.00 payable. The customer PDF spans two A4 pages and the owner PDF fits on one. Every page was rasterized and inspected, and the document identity is present on each page.

| Check | Result |
| --- | --- |
| Full SQLite with `php vendor/bin/phpunit --do-not-cache-result` | 1,686 tests and 17,236 assertions passed. |
| Broad MariaDB 10.4.32 with `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` and Rental, Invoice, Payment, Tax and migration filters | 592 tests and 4,928 assertions passed. |
| Final focused SQLite and MariaDB runs | 130 tests and 1,646 assertions passed on each engine. |
| Full frontend with `npm.cmd test -- --pool=threads --maxWorkers=1 --shard=N/4` for shards 1 through 4 | 188 files and 824 tests passed. |
| Focused frontend billing wizard, owner preview and customer register | Three files and 10 tests passed. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed. |
| `php vendor/bin/pint --test` and `git diff --check` | Passed. |
| `markdownlint-cli2 --no-globs` on this record | Passed. |
| `php artisan route:list --path=api/v1/vehicle-rental --except-vendor` | Registered 147 Rental routes. |

The broad PHP runs started before the last source-snapshot and statement refinements. The final focused filter covers two-stage invoicing, owner settlement, billing documents, authenticated Rental journeys, standalone usage, base rent, Invoice print, migration baseline and history retention. MariaDB runs target separate disposable databases with the `_test` suffix.

Initial concurrent frontend and MariaDB checks hit the Windows paging limit. The successful reruns used smaller, isolated frontend batches and a separate focused MariaDB run.

## Remaining verification and decisions

- **Verification gap.** Populated staging reconciliation, physical printing, live operator contention and release rehearsal require the corresponding environment.
- **Decision required.** The existing rules determine mileage allowance windows and selection, authorized recoveries and discounts, owner deductions greater than the payable, and reversal of a credit that has been applied. Changes to those rules require commercial or Finance approval.
- **Decision required.** The separate retention finding on physical deletion of parents for some historical links requires an installed-database upgrade plan. This invoice implementation uses the current schema.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
