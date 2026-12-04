# Vehicle Rental billing and recipient invoice audit

## Scope

The review started from revision `47f2b2547`, the registered VehicleRental provider, 147 Rental API routes, and 28 Rental creation migrations. It followed the owner settlement first, then the customer workflow and shared accounting services. The audits from December 1 provided prior findings to verify against current source and tests. [Operational audit](../notes/2026-12-01-vehicle-rental-audit.md) · [Financial audit](../notes/2026-12-01-vehicle-rental-financial-audit.md) · [Report audit](../notes/2026-12-01-vehicle-rental-report-audit.md)

| Workflow | Trace |
| --- | --- |
| Reservation, agreement, and custody | Reservation conversion creates an agreement. Versioned VehicleUse records govern booking, activation, handover, replacement, and return. VehicleUse carries both agreement parties where applicable and preserves replacement lineage. |
| Running Charts and incidents | Finalized Running Charts supply commercial distance, driver identity, separate overtime tiers, and overnight counts. Corrections preserve the original evidence. Incident decisions and approved expense allocations are separate from physical trip facts. |
| Owner settlement | The settlement request checks scope and dates. It reconciles base rent and usage assessments or adopts one matching unbilled Owner cycle. It prices the Owner's lease, driver, and usage terms and reviews authorized deductions and chargebacks. Taxes and recoverability come from Tax. Withholding and owner deductions reduce the payable. The invoice stores quantities, charge extensions, source records, and the Finance posting plan. |
| Customer invoice | Agreement rent, finalized chart evidence, manual items, approved changes, and eligible expense recoveries become the reviewed charges and allowances. The same prepared invoice lines and Tax calculation drive the dated review and issuance. The Invoice service validates the prepared document and supplies the stored draft and posting plan. |
| Settlement and restoration | Invoice owns draft, approval, posting, and correction. The shared Payment and Invoice allocation records supply posted receipts, disbursements, applied credits, and current balances. A governed cancellation restores recoveries and agreement adjustments where applicable. Deposits use the existing payment liability and allocation workflows. |
| Other rental accounting and reports | The review followed vehicle finance installments into the Invoice and Payment lifecycles and traced Rental registers, dashboard, reports, and reconciliation back to their scoped source documents and periods. The billing detail, signed HTML, PDF, and one-document statements present the selected recipient's stored charges and settlements. |

## Findings

| Status | Finding and correction |
| --- | --- |
| Resolved | The Customer cycle review showed an estimate before accounting for the issue date and Tax. Final review now shows the actual proposed line quantities, prices, allowances, included tax, ordinary tax, withholding, and document total. A review token binds dates, finalization strategy, source lines, prepared tax and amounts, and the provisional invoice's version, status, and settlement totals. |
| Resolved | Customer cycle finalization had separate draft builders for consolidated, supplementary, and credit documents. It now uses a shared final document path that verifies that itemized extensions match the reviewed movement before tax. Financial documents use the stored agreement, chart, adjustment, and recovery references available at issuance. |
| Resolved | Supplementary credits could print a lump-sum usage offset. The itemized credit now records the charge descriptions, measured quantities, rates, and allocated offset amounts. A consolidation credit is built from the provisional invoice lines, preserving their quantities and prices. |
| Resolved | An active standalone Customer base rent invoice could block a cycle for the same dates, including when only usage remained. The operator can explicitly use one active base document for exact matching coverage. The cycle keeps its original exchange rate and uses supplementary finalization. Partial coverage and multiple active base sources require reconciliation. |
| Resolved | Customer expense recoveries had a separate bill action but were absent from the cycle review. The cycle can include confirmed, unbilled recoveries within the agreement currency and by the earlier of the period end and invoice date. It uses their recorded net amount and the existing sales tax rules. The same billing and expense permissions apply. Issuance and allocation updates commit together, and the standalone billing path shares the agreement lock. Recovery allocations with markup or withholding remain outside ordinary recovery billing under the existing rules. |
| Resolved | Owner settlements that adopted a cycle showed lump-sum usage where the attached chart measurements explained the amounts. The owner bill retains measured mileage, overtime tiers, night counts, and quantity and rate for adopted manual items when they reconcile to the recorded amount. Independently calculated daily rent and driver charges retain their measured extensions. |
| Resolved | Billing cycles could issue a provisional or final document without the Invoice feature that governs the other Rental billing routes. The document-issuing paths now enforce that entitlement. Manual vehicle and employee attributions are checked against the issuing organization. |
| Resolved | Dated review, detail, statements, and shared owner and customer print layout now preserve named allowances and charge offsets. The customer creation form uses the agreement currency for its draft acknowledgement and also accepts the accounting exchange rate. |

## Files changed

| File | Responsibility |
| --- | --- |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Provide stored allowance reasons and credit offset captions to print. |
| `app/Modules/VehicleRental/Http/Controllers/BillingCycleController.php` | Supply dated preview options and guard provisional document creation by entitlement. |
| `app/Modules/VehicleRental/Http/Requests/BillingCycleRequest.php` | Validate the base invoice selection and dated preview token and reserve generated expense labels. |
| `app/Modules/VehicleRental/Routes/api.php` | Require the Invoice feature when finalizing a cycle. |
| `app/Modules/VehicleRental/Services/Invoice/RentalInvoicePrintLayoutProvider.php` | Recognize valid chart supporting sources and replacement and base invoice references. |
| `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php` | Itemize measured usage and driver services and retain the driver references. |
| `app/Modules/VehicleRental/Services/RentalExpenseService.php` | Serialize standalone and cycle billing on the customer agreement. |
| `app/Modules/VehicleRental/Services/RentalInvoiceQuery.php` | Define role-specific chart source types. |
| `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php` | Resolve existing base rent, confirmed recoveries, itemized charges, review, tax, credits, and finalization. |
| `app/Modules/VehicleRental/Tests/AuthenticatedRentalJourneyTest.php` | Verify the Invoice entitlement at the public billing boundary. |
| `app/Modules/VehicleRental/Tests/OwnerSettlementBillingTest.php` | Compare independently calculated and adopted Owner settlement itemization. |
| `app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php` | Verify the chart reference on signed Customer output. |
| `app/Modules/VehicleRental/Tests/TwoStageInvoicingTest.php` | Verify date-bound tax parity, base invoice coverage, expense restoration, and itemized credit offsets. |
| `app/Modules/VehicleRental/Tests/VehicleRentalCrudAuditAndEdgeCasesTest.php` | Exercise cancelled-cycle validation with Invoice entitlement. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx` | Review dated charges, provisional settlements, and blockers and select an existing base invoice. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx` | Verify review refresh and sending both review tokens. |
| `resources/js/modules/vehicle-rental/RentalCycleDocumentPreview.tsx` | Present the prepared document using the owner bill's identity, line-item, and totals structure. |
| `resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx` | Explain line-level allowances and credit offsets on stored documents. |
| `resources/js/modules/vehicle-rental/RentalInvoiceCreateModal.tsx` | Collect the exchange rate and connect advance billing to later supplementary charges. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Type the dated review and new creation options. |
| `resources/js/modules/vehicle-rental/rentalBillingApi.ts` | Type stored allowance and offset evidence. |
| `resources/views/invoice/partials/rental-financial-document.blade.php` | Present allowances and charges offset against a credit in both printed layouts. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Show stored allowance and offset evidence in the statement. |

## Verification

The implementation uses the existing schema. The read-only local inventory found one tenant, one agreement of each kind, one VehicleUse record, one finalized Customer cycle, two posted Customer invoices, and one posted Owner bill. The two Customer invoices agreed to the cycle total. All three documents matched their recorded balances and GL control movements. The recorded line and document variances were zero, and each journal's ledger entries agreed to its posting plan. The local inventory contained zero Running Charts, expenses, incidents, reservations, vehicle finance agreements, and payment allocations. The automated fixtures provide the usage, recovery, deduction, and settlement evidence missing from this dataset.

The signed HTML, PDF, and statement fixtures checked the recipient boundaries and the handling of computed charges and actual allocations. The Customer PDF displayed 30,746.001234 in charges after allowances, a 10,000.00 receipt, a 100.00 credit, and a 20,646.001234 balance. The Owner PDF displayed a 19,000.00 net bill after withholding, a 5,000.00 disbursement, and a 14,000.00 payable. Both rendered at A4. The Customer example spans two pages and the Owner example fits on one. Every page was rasterized and inspected.

| Command or check | Result |
| --- | --- |
| Baseline SQLite `php vendor/bin/phpunit --do-not-cache-result` with Rental, Invoice print and calculation, migration baseline, and historical retention filters | Passed 411 tests and 4,051 assertions before the changes. |
| Final full SQLite `php vendor/bin/phpunit --do-not-cache-result` | Passed 1,686 tests and 17,213 assertions. |
| Final broad MariaDB 10.4.32 `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` with VehicleRental, Invoice, Payment, Tax, migration baseline, and historical retention filters | Passed 728 tests and 5,986 assertions. |
| Focused final SQLite and MariaDB 10.4.32 | Each passed 137 tests and 1,676 assertions. |
| `npm.cmd test -- --pool=forks --maxWorkers=2` | Passed 188 files and 823 tests. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed. |
| `php vendor/bin/pint --test`, `php vendor/bin/pint --test --dirty`, and `git diff --check` | Passed. |
| `markdownlint-cli2 --no-globs` on this change record | Passed. |
| `php artisan route:list --path=api/v1/vehicle-rental --except-vendor` | Registered 147 Rental routes. |

The final focused backend filter included `AuthenticatedRentalJourneyTest`, `VehicleRentalCrudAuditAndEdgeCasesTest`, `RentalBillingDocumentTest`, `OwnerSettlementBillingTest`, `TwoStageInvoicingTest`, `RentalExpenseTest`, `InvoicePrintServiceTest`, `ModuleMigrationBaselineTest`, and `HistoricalRetentionMigrationTest`. MariaDB runs used `phpunit.mysql.xml` and separate databases ending in `_test`. Initial broad runs started before the final entitlement fixture was loaded and had one cancelled-cycle assertion failure using the previous tenant setup. Fresh runs passed the full SQLite suite and the broad MariaDB selection. The repository-wide Markdownlint configuration picked up existing documentation issues. The scoped command passed for the new entry.

## Outstanding decisions and release checks

- **Decision required.** Existing agreement rules still govern included mileage. Treatment across allowance windows, unapproved charges for incidents or downtime, owner deductions above the available payable, and reversal of applied credits require approved commercial and Finance rules.
- **Decision required.** A historical provisional invoice with external credits or different tax requires the existing governed correction workflow. Finance policy is needed before changing treatment of balances below currency settlement precision.
- **Verification gap.** Populated staging reconciliation, physical printing, concurrent operator acceptance, and operational deployment rehearsal require representative data and the corresponding environment.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
