# Customer rental receipts and owner payment disbursements

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and findings

The audit started at `33eb52fb6`. It followed the agreement and billing document actions, the Invoice-to-Payment handoff, the authenticated agreement and party APIs, and the shared Payment, Invoice, and Finance services for creation, allocation, posting, refunds, reversals, and receipt output. It checked the current models, creation migrations, permissions, reporting and automated fixtures. The implementation uses the existing schema.

| Status | Finding | Resolution |
| --- | --- | --- |
| Resolved | The party payment route handled an explicit draft or closed agreement differently from the agreement route. Party reads could also return a master record assigned to another organization unit. | Use the same agreement state rules and the Customer and Supplier organization scopes. Customer receipts with no allocations use the advance type in both routes. |
| Resolved | Generated notes could count as an operator's explanation for backdating a cash receipt. | Preserve operator notes as entered. The existing Payment policy requires the operator's reason and backdate permission, and rejected rental requests roll back. |
| Resolved | The document chooser in the general Payment form could offer drafts that the allocation service would reject. The filtered list could fill balances on other agreements. | Both pickers request posted or partially paid documents with positive balances. The general form fills balances only for the visible agreements and eligible dates. The existing API option for non-posted documents and authorized lifecycle transitions remains available to its callers. |
| Resolved | Rental payment entry assumed an exchange rate of one and could submit an advance after the invoice allocation was cleared. Tender editing was limited to two decimal places. | Start with the earliest selected document's recorded exchange rate and allow the operator to edit it. Require the originating document on document-specific entry and preserve the six-place payment precision. |
| Resolved | Allocation and reversal accepted future dates in the rental API. A top-up could attempt to supersede an allocation with an earlier date or treat a pending allocation as active. | Validate the rental business date and reject top-ups dated before the existing allocation. Detect pending allocations by their model enum. |
| Resolved | Billing details closed the payment form on success and removed the print action. Receipt output could lose agreement references and round away recorded precision. | Refresh billing balances while retaining the posted result and permission-gated receipt or voucher action. Preserve references on late and superseding allocations. Print the recorded precision in amounts and wording. |
| Resolved | Security deposit funds could reduce the displayed ordinary rental balance before being applied. History could display the agreement currency for a payment in another currency, offer correction actions through inactive associations, and report the allocation date as the payment date. | Exclude held deposits from ordinary rental advance totals. Display each payment's recorded currency, distinguish the dates, and align correction controls with the active payment association. |
| Resolved | Malformed idempotency keys and associative payment line payloads could fail before normal validation. | Validate the original key value and require list-shaped creation input. |
| Verification gap | The configured local database contains zero customer agreements, owner agreements, invoices, payments and allocations. The Windows browser bridge could not connect. | The same scenarios ran through authenticated HTTP and rendered React component tests using isolated fixtures. Production reconciliation, a live browser session and physical cheque acceptance have no new evidence from this audit. |

## Modified and created files

| File | Change |
| --- | --- |
| `app/Modules/Payment/Services/PaymentAllocationService.php` | Protect allocation top-up chronology and preserve agreement references. |
| `app/Modules/Payment/Services/PaymentReceiptService.php` | Print all recorded digits and preserve the primary agreement reference. |
| `app/Modules/Payment/Tests/PaymentAllocationReversalServiceTest.php` | Verify rollback of a top-up dated before an existing allocation. |
| `app/Modules/Payment/Tests/PaymentReceiptTest.php` | Verify exact figures and wording on an owner voucher. |
| `app/Modules/VehicleRental/Http/Controllers/RentalPaymentController.php` | Forward the settlement-only document filter. |
| `app/Modules/VehicleRental/Http/Requests/RentalPaymentRequest.php` | Validate list shapes and idempotency keys. |
| `app/Modules/VehicleRental/Services/AgreementFinancialSummaryService.php` | Exclude held deposits from ordinary advances and provide the recorded invoice exchange rate. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` | Publish payment eligibility, print permission, exchange rates and separate dates. |
| `app/Modules/VehicleRental/Services/RentalPaymentService.php` | Align state and scope rules, validate dates, and reconcile allocation and payment history. |
| `app/Modules/VehicleRental/Tests/AuthenticatedRentalJourneyTest.php` | Verify held deposits stay out of the ordinary balance through the API. |
| `app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php` | Supply an explicit backdate reason in the printed document fixture. |
| `app/Modules/VehicleRental/Tests/RentalMultiAgreementPaymentTest.php` | Cover settlement eligibility and explicit backdate reasons. |
| `app/Modules/VehicleRental/Tests/RentalPaymentTest.php` | Exercise both authenticated payment directions, agreement status, rejected input, idempotent replay and print access. |
| `resources/js/modules/payment/components/PaymentLineTable.tsx` | Allow callers to enter the stored decimal precision. |
| `resources/js/modules/payment/pages/PaymentEntryPage.tsx` | Align document date and filtered bulk filling, preserve precision and submit the operator's own notes. |
| `resources/js/modules/vehicle-rental/AgreementFinancialSummaryPanel.tsx` | Apply the correct eligibility and currency to payment actions and history. |
| `resources/js/modules/vehicle-rental/AgreementPaymentModal.tsx` | Validate targeting and dates, retain tender precision, suggest the recorded exchange rate, and show the posted result. |
| `resources/js/modules/vehicle-rental/AgreementPaymentModal.test.tsx` | Cover exchange rate, target allocation and retry behavior. |
| `resources/js/modules/vehicle-rental/RentalBillingDocumentDetailModal.tsx` | Refresh balances without dismissing the posted result, and show the allocation date. |
| `resources/js/modules/vehicle-rental/RentalInvoicesAndBillsPage.test.tsx` | Exercise both billing entry points through the print action and verify the precise tender payload. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Type the agreement fields and request documents eligible for settlement. |
| `resources/js/modules/vehicle-rental/rentalBillingApi.ts` | Type the exchange rate, print permission and distinct business dates. |
| `resources/js/shared/components/MoneyDisplay.tsx` | Let payment and billing views retain significant digits beyond the normal currency display precision. |
| `docs/changes/2026-12-05-rental-receipts-and-owner-disbursements.md` | Record the audit and verification. |

## Verification

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit --do-not-cache-result` | Full SQLite suite passed with 1,688 tests and 17,353 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'RentalPaymentTest\|RentalMultiAgreementPaymentTest\|RentalBillingDocumentTest\|AuthenticatedRentalJourneyTest\|PaymentAllocationReversalServiceTest\|PaymentForeignCurrencyAllocationTest\|PaymentReceiptTest\|PaymentSettlementServiceTest\|FinancePostingContractTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest' --do-not-cache-result` | 66 tests and 1,099 assertions passed on MariaDB 10.4.32 using the disposable `autoerp_rental_payments_20261205_test` database. |
| `npm.cmd run typecheck` and `npm.cmd run lint` | Passed. |
| `npm.cmd test -- --maxWorkers=1` | Full frontend suite passed with 188 files and 826 tests. |
| `npm.cmd run build` | Production build passed. Vite transformed 813 modules. |
| `php vendor/bin/pint --test`, `php vendor/bin/pint --dirty --test`, and `git diff --check` | Passed. |
| `npx.cmd --offline --yes markdownlint-cli2 --no-globs docs/changes/2026-12-05-rental-receipts-and-owner-disbursements.md` | Passed. |

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
