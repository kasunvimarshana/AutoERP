# Agreement-specific rental invoice and bill review

## Context and design

The Customer Rental Invoice and Vehicle Owner Bill already had distinct print layouts. Billing cycles and Owner settlements now offer the same line-by-line review interaction, fed by their own agreements and transactions. The server recalculates the selected amounts before document creation. A review fingerprint covers the candidate lines, amounts, and choices. It rejects a selection if a source changes or belongs to another agreement or side.

This follows line-level review before finalization, matching supplier charges to their own source, and keeping settlement separate from invoiced charges. [OASIS UBL invoice model](https://docs.oasis-open.org/ubl/os-UBL-2.4/mod/summary/reports/UBL-Invoice-2.4.html) · [Oracle Payables invoice structure](https://docs.oracle.com/cd/E26401_01/doc.122/e48760/T295436T366808.htm) · [Stripe draft invoice items](https://support.stripe.com/questions/how-to-add-one-time-items-to-invoices-and-subscriptions-in-the-dashboard)

## Applicability

| Component | Customer invoice | Vehicle Owner bill |
| --- | --- | --- |
| Base rental fee | Derived from the Customer agreement and covered period. An assessed amount or existing Stage 1 document requires its own correction workflow. | Derived from the Owner lease or its assessed source. Existing assessments and base coverage carried in from an Owner cycle must be reconciled through their source workflows. |
| Driver service | The Customer agreement has a positive driver rate or there is an explicit Customer driver charge. | The Owner agreement has a positive driver rate or there is an explicit Owner driver charge. An assessed base lease rent does not absorb a separately priced driver fee. |
| Excess distance, overtime, night-outs | Uses Customer allowance and rates with qualifying usage. Each overtime tier is priced independently using recorded minutes multiplied by its rate divided by 60. | Uses Owner allowance and rates with qualifying usage. Irrelevant or zero-priced usage creates no line. |
| Tolls, additional fees, other reimbursements | Require a party-specific Customer recovery, draft addition, or authorized adjustment. | Require an explicit Owner bill item, Owner deduction allocation, or authorized adjustment. A shared trip and an approved raw expense alone establish no billable entitlement. |
| Discounts, deductions, adjustments | Uses draft allowances and applicable authorized Customer adjustments. Deferred adjustments retain Authorized status and no invoice link. | Uses eligible Owner deductions, discounts and adjustments. Confirmed recoveries and authorized adjustments may be deferred individually. The source amount itself is governed by its own workflow. |
| Tax and withholding | The Invoice and Tax services apply configured tax rules when issuing the invoice. | The direct settlement workflow calculates withholding only at the entered rate, applied to the reviewed gross amount with currency rounding. |
| Payments, credits, balance | Actual receipt allocations and applied credits for this invoice; the balance is the remaining receivable. | Actual disbursement allocations and applied credits for this bill; the balance is the remaining payable. |

The operator can change an eligible draft amount or exclude a line with a reason. Excluding a calculated charge closes it with the current billing period. Existing source-consumption rules prevent a duplicate document for that period. Excluding a pending adjustment or recovery preserves its eligibility for later application. Previously pooled tolls on open cycles must be excluded before issuance and reassigned through the applicable recovery workflow.

Both print layouts omit unused discount, charge and tax columns and absent payment and credit sections. Issued documents use persisted lines and settlement records. The audit reason is preserved in the cycle or Owner bill snapshot. Customer cycle review displays a subtotal before tax. The separate Owner pro forma defaults to 0% withholding and uses the entered rate.

## Files changed

| Files | Changes |
| --- | --- |
| `app/Modules/VehicleRental/Services/RentalLineReview.php`, `TwoStageInvoicingService.php`, `OwnerSettlementBillingService.php` | Scoped candidate selection, audited overrides, separate overtime tiers, deferred source allocations, and validated final calculations. |
| `app/Modules/VehicleRental/Http/Controllers/BillingCycleController.php`, `Http/Requests/BillingCycleRequest.php`, `OwnerSettlementBillRequest.php`, `RentalBillingDocumentRequest.php`, `Routes/api.php` | Validated line choices, read-only review endpoints, confirmation fingerprints, and existing version guards. |
| `resources/js/modules/vehicle-rental/RentalLineReview.tsx`, `BillingCycleWizardModal.tsx`, `OwnerSettlementModal.tsx`, `RentalOwnerBillPreviewModal.tsx`, `agreementApi.ts`, `rentalBillingApi.ts` | Inline controls, reviewed totals, accurate withholding defaults, and API integration. |
| `resources/views/invoice/partials/rental-financial-document.blade.php` | Conditional financial presentation for both document types. |
| `app/Modules/VehicleRental/Tests/OwnerSettlementBillingTest.php`, `RentalBillingDocumentTest.php`, `TwoStageInvoicingTest.php` | Authenticated review and issuance, signed print, agreement-side isolation, actual withholding, and deferred records. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx`, `OwnerSettlementModal.test.tsx`, `RentalOwnerBillPreviewModal.test.tsx` | Inline selection, amount override and renewed review, plus the zero default for withholding. |

Short file paths in each row refer to the directory of the preceding full path, with the HTTP and route paths relative to the Vehicle Rental module.

## Verification

| Check | Result |
| --- | --- |
| SQLite Vehicle Rental, architecture and migration history filters | 385 tests and 3,468 assertions passed. |
| Final SQLite and MariaDB focus on empty-document prevention, signed print, overtime selection, and deferrals | 4 tests and 79 assertions passed on each engine. |
| MariaDB 10.4.32 billing, source coverage and migration history filters | 67 tests and 576 assertions passed on a disposable database. |
| `npm test` | 185 test files and 804 tests passed. |
| Final Vitest focus on the cycle review and Owner bill modals | 3 test files and 8 tests passed. |
| `npm run typecheck`, `npm run lint`, focused ESLint, and `npm run build` | Passed. |
| Full and final scoped Pint, and `git diff --check` | Passed. |
| Scoped Markdown lint | Passed. The repository-wide Markdown configuration also reports existing issues outside this change. |

HTTP integration covers signed HTML and PDF output, actual payment isolation, rejected cross-side and stale selections, and final totals. Manual browser acceptance and physical print checks remain open.

## Author and maintainer

- Lead Architect & Developer: Kasun Vimarshana
- Email: <kasunvmail@gmail.com>
- Phone: +94713525253
- Repository: <https://github.com/kasunvimarshana/AutoERP>
