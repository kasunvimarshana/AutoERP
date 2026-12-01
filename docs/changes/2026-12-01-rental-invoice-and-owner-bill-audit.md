# Customer rental invoices and vehicle owner bills

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Scope and architecture

Starting revision `82d9a2e5a`. The audit traced Rental agreements, running charts, assessed usage, adjustments, expenses and billing cycles into Invoice. Invoice owns document amounts, snapshots, posting and balance state. Payment owns receipts, disbursements and their allocations. Tax and Finance own tax evidence and journal entries. Customer documents use outbound receivables. Owner bills use inbound payables tied to the Owner agreement and supplier. Both use the existing schema and tenant and organization boundaries.

The printable documents distinguish seller and buyer, quantities and rates, line allowances, document adjustments, tax, settlements and remaining balances. Credit notes retain their links to the documents they settle. The design uses established invoicing practices for arithmetic, role separation, supplier duplicate checks and governed corrections. [OpenPeppol billing](https://docs.peppol.eu/poacc/billing/3.0/bis/) · [OpenPeppol self-billing](https://docs.peppol.eu/poacc/self-billing/3.0/bis-sb/) · [Oracle Payables duplicate audit](https://docs.oracle.com/cd/A60725_05/html/comnls/us/ap/duplinv.htm) · [Stripe invoice lifecycle](https://docs.stripe.com/invoicing/overview)

## Findings and changes

| Finding | Correction |
| --- | --- |
| A document could display cycle totals and trips belonging to other documents or to later activity. The combined register could also match a customer document when a supplier with the same identifier matched the search. | Detail and invoice statements use recorded lines and adjustments for the selected document. The detail screen shows chart evidence tied to its source. Party search checks the invoice direction and party type. The cycle export remains available from the billing cycle. |
| Monthly driver proration capped a period at the first month's charge, and Customer estimates used different inputs. | Owner settlement, Customer quotation and billing cycle use a shared driver calculation. Daily rates count inclusive civil days. Monthly driver rates use the covered fraction of each calendar month. Base rent retains its agreement-cycle calendar rules. The quotation can still show explicit estimate inputs. |
| An assessed Owner mileage row suppressed the other charts' and components' charges. | Exclude only assessed chart components from automatic pricing. Keep eligible overtime and night-outs. Block an ambiguous mixture of assessed and unassessed mileage when the same allowance could be consumed twice. An already billed charge continues to block its duplicate. |
| Direct Owner settlement could have tax evidence that disagreed with its net payable or journal. | Preview and bill prepare the same lines using the supplier tax configuration and invoice date. Ordinary tax becomes part of the charge extension and payable. Recoverable tax uses input tax receivable, and nonrecoverable tax remains in rental expense. Configured withholding is deducted once. A conflicting manual rate returns validation feedback. The Owner journal preserves separate expense recoveries. |
| The Customer supplementary and consolidated builders repeated usage, allowance and addition logic. | Use one final charge builder and retain the consolidated base breakdown by vehicle. Persist the original calculation and review reason. Manual additions carry their native quantity and rate when their extension matches the approved amount. |
| Screen and print summaries obscured the difference between ordinary tax and withholding and omitted the destination of used credit. Overpayments reduced the register's outstanding total. | Reconcile stored line totals and signed adjustments the same way in the API and print. Show active posted payments, linked credits and distinct balance labels. Keep pending and reversed allocations visible in the screen history with their status. Keep overpayments available in the register without reducing other outstanding amounts. |

## Invoice and bill lifecycle

Customer and supplier documents share the same Invoice state machine. The direction, party and source determine the accounting and payment path.

| State | Trigger and governing code |
| --- | --- |
| `draft` | `InvoiceCreationService` creates the record and balance. Rental allows a version-checked update to draft dates and notes. Generated financial inputs are reviewed in their source workflow. |
| `approved` | The approve endpoint calls `InvoiceStatusService` with the expected version and records the approver and timestamp. |
| `posted` | The post endpoint advances an approved document and writes the Tax and Finance posting in the same transaction. A posted charge with a positive balance is eligible for authorized settlement. |
| `partially_paid`, `paid` | `InvoiceBalanceUpdater` derives the state from the invoice total, realized cash allocations and applied credits. The Payment allocation service realizes cash on eligible posted payments. A reversal of the cash allocation can move a paid invoice back to partially paid or posted. An overpayment has a negative remaining balance and an `overpaid` balance state. |
| `cancelled`, `void` | `InvoiceStatusService` closes an unposted document and its balance and delegates source restoration. Cancel is the normal API action. Governed flows can use void when withdrawing an unposted document. |
| `reversed` | `InvoiceReversalService` requires a posted, unsettled document, the expected version, a valid business date and a reason. It reverses the journal and tax evidence, closes the balance and restores sources. |

Overdue is a display and filter state for a posted charge whose due date has passed with an open balance. An approved or draft balance is provisional. A credit note shows remaining credit and its allocations to other documents.

## Files changed

| Files | Changes |
| --- | --- |
| Invoice `Models/Invoice.php`, `Services/InvoiceFinancialPresentation.php`, `Services/InvoicePrintService.php` | Credit application relationship, invoice-scope credit references and reconciled print data. |
| Invoice `Services/InvoiceBalanceUpdater.php`, `Services/TaxedSourceInvoiceFactory.php` | Overpayment state and reusable preparation of source lines using the Tax engine. |
| Invoice `Tests/InvoiceSettlementServiceTest.php` | Overpayment balance and reopening after reversing part of a payment. |
| VehicleRental `Http/Requests/RentalBillingDocumentRequest.php`, `Services/RentalBillingDocumentService.php` | Tax business date on Owner previews, status filters, quotation, payment evidence, scoped usage and document statements. |
| VehicleRental `Services/OwnerSettlementBillingService.php`, `Services/RentalDriverPricing.php` | Owner chart reconciliation, configured tax and withholding, posting, and explicit driver proration. |
| VehicleRental `Services/RentalLineReview.php`, `Services/TwoStageInvoicingService.php` | Preserved calculations and one final charge builder for Customer and Owner cycles. |
| VehicleRental `Tests/BaseRentBillingTest.php`, `Tests/OwnerSettlementBillingTest.php`, `Tests/RentalBillingDocumentTest.php`, `Tests/TwoStageInvoicingTest.php` | Regression coverage for both financial directions, calculations, tax and output. |
| Payment `Tests/PaymentHardeningAuditTest.php` | Valid JSON agreement terms and a tenant-owned actor for MariaDB fixture integrity. |
| Rental UI `CustomerInvoicesPage.tsx`, `SupplierBillsPage.tsx`, `RentalInvoicesAndBillsPage.tsx`, `RentalInvoicesAndBillsPage.test.tsx` | Status filter and role-specific receipt history assertion. |
| Rental UI `OwnerSettlementModal.tsx`, `RentalOwnerBillPreviewModal.tsx`, `RentalBillingDocumentDetailModal.tsx`, `rentalBillingApi.ts` | Tax-aware Owner review and invoice totals, credit references and payment history. |
| Invoice views `layouts/rental-customer.blade.php`, `layouts/rental-owner.blade.php`, `partials/rental-financial-document.blade.php`, `partials/rental-style.blade.php` | Party-specific A4 output, itemized reconciliations, status and balance presentation. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Single-document line and credit labels. |

PHP module paths are relative to `app/Modules/`. Rental UI paths are relative to `resources/js/modules/vehicle-rental/`. Invoice view paths are relative to `resources/views/invoice/`.

## Verification

The configured database contained one tenant and zero invoice, Rental billing cycle, or payment allocation records. A tenant-scoped read verified those counts. Financial cases used synthetic fixtures in SQLite and a disposable MariaDB database.

| Command or check | Result |
| --- | --- |
| `php vendor/bin/phpunit --do-not-cache-result` | SQLite passed 1,662 tests and 16,773 assertions. |
| Focused SQLite on billing, settlement, and payment hardening | 105 tests and 848 assertions passed, including recoverable and nonrecoverable Owner tax. |
| Final SQLite on party search, draft detail and signed print | 3 tests and 78 assertions passed. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml` with the Invoice, Payment, Tax, Rental, Invoice engine, migration, and retention filter | MariaDB 10.4.32 passed 587 tests and 4,588 assertions on `autoerp_rental_operational_20261201_test`. |
| Focused MariaDB on Owner tax and usage, cash settlement, party search, and both print paths | 8 tests and 123 assertions passed. |
| Final SQLite and MariaDB on same-identifier party search and overpayment in the register | 2 tests and 20 assertions passed on each engine. |
| `npm.cmd test -- --pool=forks --maxWorkers=2` | 186 files and 810 tests passed. The earlier threaded run could not initialize two workers. Both files also passed individually. |
| Signed HTML and PDF rendering | Both roles rendered from authenticated signed links. Headless Chromium produced one-page PDFs for the two sample documents. Both screen layouts were visually inspected. |
| Routes, style, typecheck and production build | Verified 20 billing routes and 14 Invoice routes. Pint, ESLint, TypeScript, the Vite build, and `git diff --check` passed. The build transformed 812 modules. |

The broad backend runs started before the last tax, search, and overpayment changes. Focused runs exercised those changes.

## Open items

- Reconciliation against populated staging data and a physical printer check require a suitable environment.
- Invoice-credit allocations are immutable and the existing ledger has no governed credit-unapplication command. Corrections to an already allocated credit require approved accounting treatment and an append-only allocation reversal design.
- Local statutory treatment, supplier self-billing authorization where applicable, partial Owner deduction carry-forward, and corrections to historical posted invoices depend on operating policy and source records.
