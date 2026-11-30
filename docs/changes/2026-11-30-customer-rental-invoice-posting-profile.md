# Customer rental invoice posting profile

## Context and objectives

Customer rental invoice posting failed because the Finance seeder omitted the `customer_rental_invoice` profile requested by Vehicle Rental. The profile was also missing from the local AUTOERP root organization.

The Finance seeder now provisions the active profile with Accounts Receivable (`1100`), Rental Revenue mapped to the existing Sales Revenue account (`4100`), output tax payable (`2200`), and withholding receivable (`1300`). The mappings match the existing rental posting fixture.

## Files changed

| File | Change |
| --- | --- |
| [FinanceSeeder.php](../../app/Modules/Finance/Database/Seeders/FinanceSeeder.php) | Added the customer rental invoice profile and its four semantic account mappings. |
| [FinanceSeederTest.php](../../app/Modules/Finance/Tests/FinanceSeederTest.php) | Verified root organization scope, active rules, and the Rental Revenue account assignment. |
| [Change record](2026-11-30-customer-rental-invoice-posting-profile.md) | Recorded the local configuration repair and verification. |

## Local configuration repair

Ran the Finance seeder in the local MariaDB control-plane context inside a transaction. The repair added one posting profile, four rules, one account role, and one account assignment. A before-and-after comparison confirmed that the existing Finance configuration rows matched exactly. Finance validated a balanced customer rental posting plan containing output tax and withholding in the AUTOERP tenant context. A separate read after commit confirmed the profile and all four rules were active.

## Verification

| Check | Result |
| --- | --- |
| `php vendor/bin/phpunit app/Modules/Finance/Tests/FinanceSeederTest.php --do-not-cache-result` before the fix | Reproduced the missing profile with two failing assertions. |
| `php vendor/bin/phpunit --do-not-cache-result` | SQLite passed 1,648 tests and 16,287 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'FinanceSeederTest\|TwoStageInvoicingTest' --do-not-cache-result` | MariaDB passed 34 tests and 235 assertions on `autoerp_test`. |
| `php vendor/bin/pint --test app/Modules/Finance/Database/Seeders/FinanceSeeder.php app/Modules/Finance/Tests/FinanceSeederTest.php` | Passed. |
| `php vendor/bin/pint --test` | Passed. |
| `git diff --check` | Passed. |

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** kasunvmail@gmail.com
- **Phone** +94713525253
- **Repository** https://github.com/kasunvimarshana/AutoERP
