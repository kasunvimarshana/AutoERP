# Invoice lookup during payment preparation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

A posted supplier invoice could fail payment preparation when the request omitted the optional currency. The shared payable-invoice lookup interpreted the missing currency as a requirement for an invoice with no currency. The Vehicle Service receipt preparation path had the same issue.

Purchase now infers an omitted payment currency from the first selected invoice and requires that currency for subsequent allocations. Vehicle Service infers it from the invoice linked to the job. The lookup applies the tenant, organization unit, party, and payable-status checks. An explicitly supplied currency must match the invoice, and existing-payment allocations use exact currency matching.

Laravel wraps a failed model lookup in an HTTP 404 exception before invoking the render callbacks. The exception handler now recognizes the wrapper and returns the standard `RESOURCE_NOT_FOUND` error with the message “Resource not found.”

## Files changed

| File | Change |
| --- | --- |
| [InvoiceBalanceProviderInterface.php](../../app/Modules/Invoice/Contracts/InvoiceBalanceProviderInterface.php) | Added an option to infer omitted currency when preparing a payment. |
| [InvoiceBalanceProvider.php](../../app/Modules/Invoice/Services/InvoiceBalanceProvider.php) | Applied exact matching for supplied currencies and permitted inference when selected by the caller. |
| [PurchasePaymentIntegrationService.php](../../app/Modules/Purchase/Services/PurchasePaymentIntegrationService.php) | Enabled currency inference on the first invoice allocation. |
| [VehicleServicePaymentIntegrationService.php](../../app/Modules/VehicleService/Services/VehicleServicePaymentIntegrationService.php) | Enabled currency inference from the linked service invoice. |
| [app.php](../../bootstrap/app.php) | Rendered wrapped model lookup failures as standard API 404 responses. |
| [PurchaseEngineTest.php](../../app/Modules/Purchase/Tests/PurchaseEngineTest.php) | Verified inferred currency in supplier payment preview and posting. |
| [VehicleServiceEngineTest.php](../../app/Modules/VehicleService/Tests/VehicleServiceEngineTest.php) | Verified a service receipt inherits the invoice currency and settles the balance. |
| [RentalBillingDocumentTest.php](../../app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php) | Verified the error code and message on an invoice lookup outside the active tenant. |
| [Change record](2026-11-30-invoice-lookup-payment-currency.md) | Recorded the fixes and verification. |

## Verification

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit --filter 'test_supplier_payment_creation_persists_payment_and_allocation\|test_supplier_payment_preview_is_non_persistent_and_preserves_invoice_balance\|test_payment_creation_allocates_invoice_and_updates_job_status' --do-not-cache-result` before the currency fix | All three tests reproduced the exact invoice lookup exception. |
| `php vendor/bin/phpunit app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php --filter test_multi_tenant_isolation_rejects_cross_tenant_billing_access --do-not-cache-result` before the handler fix | One test reproduced the raw Laravel model error in the JSON response. |
| `php vendor/bin/phpunit --filter 'PurchaseEngineTest\|VehicleServiceEngineTest\|InvoiceBalanceProviderTest\|RentalBillingDocumentTest\|PaymentForeignCurrencyAllocationTest' --do-not-cache-result` | SQLite passed 144 tests and 964 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'test_supplier_payment_creation_persists_payment_and_allocation\|test_supplier_payment_preview_is_non_persistent_and_preserves_invoice_balance\|test_payment_creation_allocates_invoice_and_updates_job_status\|InvoiceBalanceProviderTest\|RentalBillingDocumentTest\|PaymentForeignCurrencyAllocationTest' --do-not-cache-result` | MariaDB passed 28 tests and 249 assertions on `autoerp_test`. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'RentalBillingDocumentTest\|InvoiceLayoutManagementTest\|InvoiceSettlementEligibilityFilterTest' --do-not-cache-result` after the handler fix | MariaDB passed 31 tests and 360 assertions on `autoerp_test`. |
| `php vendor/bin/phpunit --do-not-cache-result` | SQLite passed 1,648 tests and 16,294 assertions in a fresh process. |
| `php vendor/bin/pint --test` | Passed on the final PHP changes. |
| `npx --yes markdownlint-cli2 --no-globs docs/changes/2026-11-30-invoice-lookup-payment-currency.md` and `git diff --check` | Passed. |

A read-only check against the local MariaDB database reproduced the payment failure with a posted supplier bill. After the fix, payment preparation succeeded with omitted and matching currencies and rejected an explicit mismatch. A separate read confirmed that all three local invoice details resolved in their billing scope and every nonempty billing-cycle invoice reference resolved. An HTTP kernel probe verified the standard missing-resource message and an explicit 404 message.

The first full SQLite run began while the fixes were being developed and produced seven `Unknown named parameter $inferCurrency` errors after loading different versions of the provider and its callers. A fresh process ran the full suite after the PHP changes were complete.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** [kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
