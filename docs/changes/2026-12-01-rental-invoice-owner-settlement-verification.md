# Rental invoice and Owner settlement audit

## Scope

Reviewed revision `4ed407f4d` from Customer and Owner agreements through physical usage, assessed charges, billing cycles, authorized adjustments, invoice snapshots, Finance posting, payment allocations, credits, and the signed print and PDF routes. Reviewed the Invoice, Rental, and Payment creation migrations and the tenant and organization keys used by those relationships. The implementation uses the existing schema.

Rental produces commercial facts using each agreement's terms. Invoice owns the stored document, approval, posting, correction, and the current balance. Tax supplies applied tax components. Finance uses the posting plan for accounts receivable or payable. Payment owns posted cash allocations and reversals. The recipient layouts use the selected document's own lines, party snapshots, adjustments, and settlements.

The document design uses OpenPeppol guidance on quantities, prices, line allowances, tax, and amounts due, with a distinct recipient identity and settlement heading for each role. [Billing specification](https://docs.peppol.eu/poacc/billing/3.0/bis/) · [Self-billing specification](https://docs.peppol.eu/poacc/self-billing/3.0/bis-sb/)

## Findings and fixes

| Finding | Correction |
| --- | --- |
| The Owner preview could succeed for a period that creation would reject as a duplicate. Changing the selected invoice date could leave an apparently current review. | Preview and creation check the same active settlement month and overlapping coverage, using the stored supply period or the historical description when a complete snapshot is unavailable. The review token covers the selected invoice date and source identities. |
| A settlement wider than an existing Owner cycle could consume the cycle and omit the rest of the selected period. Assessments could also leave unbilled gaps in base rent. | A settlement that adopts an existing cycle matches that cycle's full dates. Recorded base assessments must cover the selected dates without gaps or overlaps. Chart-based cycles require finalized chart evidence. The adopted cycle records the bill total and tax. |
| The Owner settlement had no durable Invoice source link for some recorded assessments and deductions. | Save assessed base and usage source identities, chart references, and adjustment allocations for authorized agreement deductions and expense recoveries. Preserve these through the existing correction and restoration workflows. |
| Standalone Owner settlement omitted an applicable air-conditioning differential that the billing cycle calculated. | Price the differential from the chart distance, recorded AC mode, and the active side's agreement terms in a shared service. Save its calculation alongside the Owner bill line and the Customer cycle line. |
| The shared source-invoice factory posted all supplier tax to input tax receivable. | Use recoverability from the Tax result. Recoverable tax posts to tax receivable, nonrecoverable tax enters expense, and withholding remains separate from the payable. Both standalone and cycle Owner bill tests reconcile the posting plan. |
| Equal Customer additions and deductions could finalize a cycle without a financial document showing them. | Keep an itemized zero-value invoice when there is no provisional bill. With an existing provisional bill and an exact offset, require consolidated finalization so both changes have a document. Chart-based Customer cycles also require attached evidence. |
| The Customer document could show a quantity of one for measured usage or a rounded unit rate that didn't explain the extension. | Persist actual excess kilometres and night counts with their agreement rates when they reproduce the approved amount. Keep reviewed amounts and reasons. Identify the original provisional or adjusted invoice with its recorded number. |
| The bill register could count withholding as a contractual deduction. Both registers could display amounts using the default currency. The statement omitted withholding and ordinary tax. | Separate deductions and withholding in the API and display. Render each document with its recorded currency and configured precision. Show signed tax and withholding in the single-document statement alongside exact rates and formulas. |
| Print could obscure tax already included in a rate, and the Customer PDF could move its entire totals table to a second page. | Mark inclusive tax on the affected lines and use signed, reconciled totals. Distinguish the recipient and charge headings, group cash and applied credits when both exist, and keep the amount due prominent. The screen uses the same totals and respects the print route's authorization. |

## Implementation map

| Files | Responsibility |
| --- | --- |
| `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php`, `RentalAirConditioningPricing.php`, `TwoStageInvoicingService.php` | Rental source eligibility, billing periods, usage pricing, and itemized invoice creation. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php`, `RentalChargeDocuments.php`, `Invoice/RentalInvoicePrintLayoutProvider.php` | Rental document totals, statement data, correction references, and role-specific layouts. |
| `app/Modules/Invoice/Services/TaxedSourceInvoiceFactory.php`, `InvoiceFinancialPresentation.php`, `InvoicePrintService.php` | Recoverable supplier tax, signed reconciliation, exact unit prices, and print data. |
| `resources/js/modules/vehicle-rental/CustomerInvoicesPage.tsx`, `SupplierBillsPage.tsx`, `RentalBillingDocumentDetailModal.tsx`, `rentalBillingApi.ts` | Register currency and deduction display, quantity and rate detail, included tax, and signed print actions. |
| `resources/views/invoice/layouts/rental-customer.blade.php`, `rental-owner.blade.php`, `resources/views/invoice/partials/rental-financial-document.blade.php`, `rental-style.blade.php`, `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Recipient-specific HTML, signed PDF, and single-document statement presentation. |
| `app/Modules/Invoice/Tests/InvoiceCalculationServiceTest.php`, `app/Modules/VehicleRental/Tests/OwnerSettlementBillingTest.php`, `RentalBillingDocumentTest.php`, `TwoStageInvoicingTest.php`, `VehicleRentalCrudAuditAndEdgeCasesTest.php` | Calculation, source coverage, status, isolation, payment, statement, and signed output regression coverage. |

## Verification

The configured database contained one tenant and zero invoices, rental cycles, or payment allocations. The financial cases used synthetic records in SQLite and a disposable MariaDB 10.4.32 database named `autoerp_rental_billing_reaudit_20261201_test`.

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit --do-not-cache-result` | Broad SQLite run passed 1,663 tests and 16,802 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` with VehicleRental, Invoice, Payment, Tax, invoice engine, migration baseline, and retention filters | Broad MariaDB run passed 589 tests and 4,649 assertions. |
| Final focused SQLite and MariaDB runs on Owner settlement, two-stage billing, document detail, print, tax presentation, and chart finalization guards | Each engine passed 88 tests and 842 assertions after the final changes. |
| `npm.cmd test -- --pool=forks --maxWorkers=2` | 186 files and 810 tests passed. The final billing UI files were also checked in a focused set of 22 tests. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, `npm.cmd run build` | Passed. |
| Signed HTML, statement, and PDF | Inspected both signed HTML templates in Chromium. Both application PDFs are one-page A4 documents for the representative cases with payments and credits. The statement test verifies signed Owner withholding and exact Customer unit pricing. |
| `php vendor/bin/pint --dirty`, `git diff --check`, and Rental billing route listing | Changed PHP and whitespace checks passed. The route listing confirmed 20 billing endpoints. |

The broad PHP runs started before the final chart pricing and presentation refinements. The final focused runs covered those changes on both database engines.

## Outstanding verification and business decisions

- Reconciliation against populated staging transactions and physical printing require representative operational data and hardware.
- The aggregate billing workflows apply their included-distance allowance to the selected period. Changing their treatment of trips or charges that span allowance periods requires a confirmed agreement policy. Standalone mileage assessments already use agreement-anchored pools.
- The previous audit's open decision about reversing an already applied invoice credit remains with Finance. A governing policy is also required for partial carry-forward of Owner deductions that exceed the current payable.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
