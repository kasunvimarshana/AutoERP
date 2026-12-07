# Rental payment posting, corrections, and print verification

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

This audit started at `5e61b8e27` and followed Receive Customer Payment and Disburse Owner Payment from agreements, customer invoices, owner bills, and the Invoice register. It covered settlement eligibility, tenders, cross-agreement allocation, approval and posting, unapplied funds, refunds, reversals, Finance journals, and receipt and voucher output. The changes use the existing schema.

| Finding | Resolution |
| --- | --- |
| The payment form's conditional could enable creation after a common validation check failed. | Apply date, document, loading, and allocation checks before distinguishing a new payment from an allocation of existing funds. A document-specific entry requires a positive allocation to that document. |
| Party-level recording could attach a payment to a closed agreement using only another agreement's documents, or attribute a different currency to the selected agreement. | Require an outstanding document on the selected closed agreement and match the payment currency to a specifically selected agreement. Party-wide payments can settle documents across agreements in the same currency. |
| Future dates for new payments and refunds could fail late in posting. Allocation requests accepted non-list input. | Validate those business dates at the rental workflow boundary and require list-shaped allocations. Keep version checks and rollback behavior. |
| The Invoice register described its draft handoff as an immediate payment. An automatic text reference could satisfy a method's required-reference check. Editing a draft could drop recorded instrument details. | Name the draft step, collect the actual payment reference, and preserve cheque payee, number, date, bank and branch, the recorded cash tender, line notes, and existing allocation dates and methods during draft editing. |
| Mobile allocations were hidden in a horizontally scrolling table. Opening a payment over billing details could handle Escape in both dialogs and lose the launcher's focus. Refund and reversal feedback could be hard to find. | Stack allocations on narrow screens, keep submission visible, give the top dialog keyboard control, and restore focus when it closes. Show refund and reversal failures in their respective dialogs and clear the reason when opening a different reversal. |
| Rental and Payment screens rounded recorded amounts in some registers, and the general Payment list assumed a currency. | Keep significant recorded digits in lists, balances, and totals and use the payment's currency. Use customer receipt, owner voucher, and direction-specific refund labels. |
| Receipt and voucher output could count superseded allocations, give drafts an official title, or omit refunds from the summary. The issuer was hardcoded and some A4 content ran against the paper edge. | Print current applied allocations and their allocation dates, label the actual posting state, show refunds and their original payment reference, and give both outputs printable margins. Snapshot the issuer at posting. Legacy payments use the workspace issuer fields available at reprint time. |

## Changed files

| Files | Change |
| --- | --- |
| `app/Modules/VehicleRental/Http/Controllers/RentalPaymentController.php`, `app/Modules/VehicleRental/Services/RentalPaymentService.php` | Validate rental dates, allocation shape, currency, and closed-agreement association. |
| `app/Modules/Payment/Constants/PaymentPostingMetadata.php`, `app/Modules/Payment/Services/PaymentPostingService.php`, `app/Modules/Payment/Services/PaymentReceiptService.php` | Capture the issuer during posting and reconcile the rendered payment, allocations, and refunds. |
| `app/Modules/Payment/Http/Controllers/PaymentController.php`, `app/Modules/Payment/Http/Resources/PaymentResource.php`, `resources/views/payment/receipt.blade.php` | Name exports by document type, expose the recorded cheque payee, and lay out receipt and voucher information for print. |
| `resources/js/modules/invoice/pages/InvoiceDetailPage.tsx`, `resources/js/modules/payment/pages/PaymentEntryPage.tsx`, `resources/js/modules/payment/paymentApi.ts`, `resources/js/modules/payment/paymentLineInput.ts` | Clarify draft settlement and round-trip tender and allocation evidence. |
| `resources/js/modules/payment/components/PaymentLineTable.tsx`, `resources/js/modules/payment/components/PaymentMethodFields.tsx` | Improve tender entry on smaller screens and expose optional card and bank details. |
| `resources/js/modules/payment/pages/PaymentDetailPage.tsx`, `resources/js/modules/payment/pages/PaymentListPage.tsx`, `resources/js/shared/utils/formatMoney.ts` | Show the actual document type, currency, and recorded precision. |
| `resources/js/modules/vehicle-rental/AgreementPaymentModal.tsx`, `resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.tsx`, `resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx` | Correct payment and correction dialogs, reconcile totals, and keep focus and print actions available. |
| `resources/js/modules/vehicle-rental/CustomerInvoicesPage.tsx`, `resources/js/modules/vehicle-rental/SupplierBillsPage.tsx`, `resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.tsx`, `resources/js/modules/vehicle-rental/RentalBillingSummaryMoney.tsx` | Display exact financial amounts in rental billing lists and summaries. |
| `resources/js/shared/components/Modal.tsx`, `resources/js/shared/hooks/useDialogAccessibility.ts` | Constrain modal width and height and handle nested dialog keyboard focus. |
| `app/Modules/Payment/Tests/PaymentAllocationReversalServiceTest.php`, `app/Modules/VehicleRental/Tests/RentalMultiAgreementPaymentTest.php`, `app/Modules/VehicleRental/Tests/RentalPaymentTest.php` | Cover scope, dates, issuer history, allocation history, and rollback. |
| `resources/js/modules/invoice/pages/InvoiceLifecycleHandoff.test.tsx`, `resources/js/modules/payment/pages/PaymentEntryInvoiceSettlement.test.tsx`, `resources/js/modules/payment/paymentLineInput.test.ts` | Verify draft labels, required tender references, and cheque detail round trips. |
| `resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.test.tsx`, `resources/js/modules/vehicle-rental/AgreementPaymentModal.test.tsx`, `resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.test.tsx`, `resources/js/shared/hooks/useDialogAccessibility.test.tsx` | Cover dates and amounts, billing entry in both directions, retry, print actions, and nested keyboard focus. |
| `docs/changes/2026-12-05-rental-payment-posting-and-print-verification.md` | Record findings and verification. |

## Browser and ledger evidence

Authenticated Chrome sessions used a disposable MariaDB tenant with posted customer and owner documents. The desktop customer workflow received and allocated 75.001234 and left 25.000000 due. The mobile owner workflow disbursed 150.000001, applied 125.000001, and left 25.000000 unapplied and 125.000000 still payable. The owner advance was then topped up against the same bill, a 5.000000 refund was recorded, and the refund and both original payments were reversed. The customer and owner documents returned to their original balances of 100.001234 and 250.000001 before the second posting run. A read-only check after the second run found 18 balanced Finance journals and 36 matching journal and ledger lines. The two original allocations for the owner disbursement remained in history.

The browser checks also covered future-date feedback, switching to the posted result, refreshing the billing detail, Escape on the topmost dialog, and focus returning to the payment launcher. Both browser prints and both downloaded PDFs rendered as single A4 pages. The rasterized pages and extracted text confirmed the amounts, dates, references, and margins on both sides. A 65-allocation voucher retained every reference and readable margins on all six A4 pages. Production balances and physical printing were outside the evidence collected.

## Automated verification

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite suite passed with 1,688 tests and 17,400 assertions. The focused receipt, reversal, and multi-agreement tests also passed after the final print layout adjustment with 13 tests and 134 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` with the focused rental payment, billing, authenticated journey, allocation, foreign currency, receipt, settlement, Finance, and schema integrity tests | 66 tests and 1,146 assertions passed on MariaDB 10.4.32 using `autoerp_payment_review_20261205_test`. |
| `npm.cmd test -- --maxWorkers=1 --shard=N/4` for shards 1 through 4 | 189 test files and 831 tests passed. |
| `npm.cmd run typecheck` and `npm.cmd run lint` | Passed. |
| `npm.cmd run build` | Passed. Vite transformed 813 modules. |
| `php vendor/bin/pint --test` and `git diff --check` | Passed. |
| `npx.cmd --offline --yes markdownlint-cli2 --no-globs docs/changes/2026-12-05-rental-payment-posting-and-print-verification.md` | Passed. |

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
