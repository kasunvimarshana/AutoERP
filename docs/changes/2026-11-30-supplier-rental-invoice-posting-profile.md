# Supplier rental invoice posting profile

## Context and objectives

Supplier rental invoice posting failed because Finance could not find an active `supplier_rental_invoice` profile in the local AUTOERP root organization. The Finance seeder omitted the profile even though Vehicle Rental supplied it in owner billing posting plans.

The Finance seeder now provisions the profile with the rental expense, supplier payable, input tax receivable, and withholding payable rules. The default maps Rental Expense to the existing Purchase Expense account (`5100`), matching the current rental posting fixture.

## Files changed

| File | Change |
| --- | --- |
| [FinanceSeeder.php](../../app/Modules/Finance/Database/Seeders/FinanceSeeder.php) | Added the supplier rental invoice profile and its four semantic mappings. |
| [FinanceSeederTest.php](../../app/Modules/Finance/Tests/FinanceSeederTest.php) | Extended coverage for the active profile in the root organization, its complete rule set, and the rental expense assignment. |
| [Change record](2026-11-30-supplier-rental-invoice-posting-profile.md) | Recorded the local configuration repair and verification. |

## Local configuration repair

Ran the Finance seeder in the local MariaDB database in the control-plane context. The transaction inserted one profile, four rules, one rental expense role, and one account assignment. Finance resolved the stored mappings in the AUTOERP tenant context to Purchase Expense (`5100`), Accounts Payable (`2100`), Tax Receivable (`1300`), and Tax Payable (`2200`). A read-only check validated a balanced supplier rental posting plan containing both input tax and withholding.

## Verification

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit app/Modules/Finance/Tests/FinanceSeederTest.php --do-not-cache-result` before the fix | Reproduced the absent profile in two assertions. |
| `php vendor/bin/phpunit --do-not-cache-result` | SQLite passed 1,648 tests and 16,283 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'FinanceSeederTest\|OwnerSettlementBillingTest' --do-not-cache-result` | MariaDB passed 14 tests and 89 assertions on `autoerp_test`. |
| `php vendor/bin/pint --test app/Modules/Finance/Database/Seeders/FinanceSeeder.php app/Modules/Finance/Tests/FinanceSeederTest.php` | Passed. |
| `git diff --check` | Passed. |

## Author and maintainer

- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** kasunvmail@gmail.com
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP
