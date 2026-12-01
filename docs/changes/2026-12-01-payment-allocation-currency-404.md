# Payment creation with rental invoice allocations

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

The payment entry form submitted selected rental invoice allocations without a currency. For invoices with a currency, the Payment service's exact-currency lookup returned HTTP 404 even though the invoice was visible to the caller.

The form now submits the currency shared by the selected documents. It starts with the earliest selected invoice's recorded exchange rate and lets the operator edit the payment rate. The form blocks mixed-currency allocations and clears the allocation selection when the party changes.

The Payment service resolves the invoice within the existing tenant, organization unit, party, and direction scope. Its allocation validator returns HTTP 422 for a currency mismatch. An invoice outside that scope still returns HTTP 404. Both failures roll back the payment and its allocations.

## Modified and created files

| File | Change |
| --- | --- |
| `app/Modules/Payment/Services/PaymentAllocationService.php` | Validates currency after resolving the scoped invoice. |
| `app/Modules/VehicleRental/Services/RentalPaymentService.php` | Includes the invoice exchange rate in open rental documents. |
| `app/Modules/VehicleRental/Tests/RentalMultiAgreementPaymentTest.php` | Verifies the returned exchange rate. |
| `resources/js/modules/payment/pages/PaymentEntryPage.tsx` | Sends the allocation currency and editable exchange rate and blocks mixed-currency submissions. |
| `resources/js/modules/payment/pages/PaymentEntryMultiAgreement.test.tsx` | Covers allocation across two agreements, mixed-currency feedback, and the submitted exchange rate. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Types the exchange rate in the open-document response. |
| `resources/js/modules/vehicle-rental/AgreementPaymentModal.test.tsx` | Updates the fixture for the open-document response. |
| `tests/Feature/Api/CoreModulesApiTest.php` | Covers the currency validation error, wrong-party lookup, rollback, and corrected retry with the same idempotency key. |
| `docs/changes/2026-12-01-payment-allocation-currency-404.md` | Records the defect, fix, and verification. |

## Verification

The API regression reproduced the defect before the fix with an expected HTTP 422 and an actual HTTP 404. The payment form regression captured undefined currency and exchange rate values in its request payload.

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit --filter 'Payment\|CoreModulesApiTest\|InvoiceBalanceProviderTest' --do-not-cache-result` | SQLite passed 185 tests and 1,169 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'CoreModulesApiTest\|RentalMultiAgreementPaymentTest\|PaymentForeignCurrencyAllocationTest\|InvoiceBalanceProviderTest' --do-not-cache-result` | MariaDB 10.4.32 passed 22 tests and 177 assertions on `autoerp_test`. |
| `php vendor/bin/pint --test` | Passed. |
| `npm.cmd test -- --maxWorkers=4` | Passed 188 files and 823 tests. The run started before the final simplification of the allocation totals. |
| `npm.cmd test -- resources/js/modules/payment resources/js/modules/vehicle-rental/AgreementPaymentModal.test.tsx --maxWorkers=2` | Passed 8 files and 21 tests. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed on the final frontend. |
| `npx.cmd --offline --yes markdownlint-cli2 --no-globs docs/changes/2026-12-01-payment-allocation-currency-404.md` and `git diff --check` | Passed. |

The Windows browser bridge was unavailable. Verification used API and React regression tests.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
