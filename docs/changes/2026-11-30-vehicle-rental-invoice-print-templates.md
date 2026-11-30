# Customer Rental Invoice and Vehicle Owner Bill templates

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>

## Context and design

The generic Invoice print path omitted several financial details that matter in Rental documents. The billing detail screen also read line totals from fields Invoice does not persist and used figures from the entire billing cycle when showing an individual document.

The two templates display the seller and buyer roles, agreement and supply references, itemized charges, allowances, tax, and the current balance. Displayed settlements come from the selected invoice's applied payments and credits. This follows the industry practice of distinguishing line allowances, header charges, and the amount remaining due. [OASIS UBL invoice model](https://docs.oasis-open.org/ubl/prd4-UBL-2.1/mod/summary/reports/UBL-Invoice-2.1.html) · [Oracle Payables](https://docs.oracle.com/cd/E48434_01/doc.1118/e49612/F1011878AN100C1.htm) · [Stripe invoice reference](https://docs.stripe.com/api/invoices/object?api-version=2024-10-28.acacia)

## Implementation

- Vehicle Rental contributes a default A4 layout for recognized rental source records. Direction and counterparty type select Customer Rental Invoice or Vehicle Owner Bill. Explicit layout requests, printer assignments, and saved invoice layouts take precedence. The existing authenticated, signed and shared print/PDF routes all use the same resolver.
- Both layouts use frozen organization, counterparty and document snapshots, and actual Invoice lines. The breakdown separates discounts included in each line, signed document adjustments, tax, posted payments, and applied credits. A credit note is labelled separately and shows its remaining credit.
- New billing-cycle discounts preserve the amount and description of each applied deduction in invoice line metadata. Older invoices can display their recorded line discounts. Individual names depend on what was captured when those invoices were created.
- Rental credit adjustments now validate the target agreement, direction, counterparty type, and posted status before any write. Allocation uses the posted credit note total and the target's remaining balance. A posting failure aborts the existing adjustment transaction.
- Billing details use the stored line, tax, and document totals. Payment history is scoped to the invoice's counterparty and direction, while the printed document includes settled allocations.

## Files changed

| Files | Changes |
| --- | --- |
| `Invoice/Contracts/InvoiceDefaultPrintLayoutProviderInterface.php`, `Invoice/Services/InvoiceLayoutResolver.php`, `VehicleRental/Providers/VehicleRentalServiceProvider.php`, `VehicleRental/Services/Invoice/RentalInvoicePrintLayoutProvider.php` | Trusted module-specific default layout selection. |
| `Invoice/Services/InvoicePrintService.php`, `Invoice/Contracts/InvoicePaymentMethodProviderInterface.php`, `Payment/Services/InvoicePaymentMethodProvider.php` | Invoice-scoped print data for lines, document adjustments, posted allocations, applied credits, and balances. |
| `VehicleRental/Services/RentalBillingDocumentService.php`, `VehicleRental/Services/RentalChargeDocuments.php`, `VehicleRental/Services/TwoStageInvoicingService.php` | Correct document details, credit targeting safeguards, and preserved deduction attribution. |
| `resources/views/invoice/print.blade.php`, `layouts/rental-customer.blade.php`, `layouts/rental-owner.blade.php`, `partials/rental-financial-document.blade.php`, `partials/rental-style.blade.php` | Role-specific print and PDF layouts with shared financial presentation. |
| `resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx`, `rentalBillingApi.ts` | Document totals and itemization for the selected invoice. |
| `VehicleRental/Tests/RentalBillingDocumentTest.php` | Signed Customer and Owner HTML/PDF, role isolation, applied settlement totals, and rejected cross-party credits. |

PHP module paths are relative to `app/Modules/`. Short view paths are relative to `resources/views/invoice/`, and the short frontend path is relative to `resources/js/modules/vehicle-rental/`.

## Verification

| Check | Result |
| --- | --- |
| SQLite Unit and Feature suites | 416 tests and 4,262 assertions passed. |
| SQLite Modules, split by namespace | 315 tests with 4,544 assertions, 546 tests with 4,312 assertions, and 374 Vehicle Rental tests with 3,285 assertions passed. |
| Final SQLite focus on signed templates, Payment provider, and Finance dependencies | 4 tests and 54 assertions passed. |
| MariaDB focus on rental billing, print routes, finance contracts, and migration history | 77 tests and 669 assertions passed on a disposable database. |
| `npm test` | 185 files and 804 tests passed. |
| `npm run typecheck`, `npm run lint`, and `npm run build` | Passed. |
| `php vendor/bin/pint --test` | Passed. |

The first architecture gate caught a Payment implementation dependency on an Invoice model. The final contract passes scoped identifiers and direction to Payment and the gate passes.

The signed routes rendered both templates as HTML and generated PDFs. An interactive print dialog and a physical printer were outside this verification.
