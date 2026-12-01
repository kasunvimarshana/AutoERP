# Base rent overlap recovery

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objective

The base-rent form reported overlaps without identifying the recorded charges. The agreement's paginated history could show a different period. The creation API now includes the matching charges and their linked document numbers and statuses in the HTTP 409 response. The lookup uses the same agreement lock and inclusive dates that protect against double billing.

The panel shows the matching periods with links to the Customer Invoice or Owner Payable Voucher. After any active linked documents are released, the operator can reissue the original calculation or void the charge before billing corrected dates. Charge and invoice history are retained through the existing lifecycle actions.

## Files changed

| File | Change |
| --- | --- |
| `app/Modules/VehicleRental/Exceptions/OverlappingBaseRentCharge.php` | Carry matching charge summaries with the conflict. |
| `app/Modules/VehicleRental/Http/Controllers/BaseRentBillingController.php` | Return `error.details.overlapping_charges` in the standard HTTP 409 response. |
| `app/Modules/VehicleRental/Services/BaseRentBilling.php` | Load overlapping charges and their scoped Invoice sources under the agreement transaction. Reuse the history summary fields. |
| `app/Modules/VehicleRental/Tests/AuthenticatedRentalJourneyTest.php` | Verify the authenticated response contains the original charge period and document link. |
| `app/Modules/VehicleRental/Tests/BaseRentBillingTest.php` | Verify matching periods across an inclusive boundary and confirm the conflict creates zero additional charges or invoices. |
| `resources/js/modules/vehicle-rental/BaseRentBillingPanel.tsx` | Show the conflicting charges and their available recovery actions without requiring history pagination. |
| `resources/js/modules/vehicle-rental/BaseRentBillingPanel.test.tsx` | Verify the panel links to an off-page active invoice and reissues a released match with the original charge. |

## Verification

| Command | Result |
| --- | --- |
| `php vendor/bin/phpunit --do-not-cache-result --filter 'BaseRentBillingTest\|AuthenticatedRentalJourneyTest'` | SQLite passed 26 tests and 467 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result --filter 'BaseRentBillingTest\|AuthenticatedRentalJourneyTest'` | MariaDB 10.4.32 passed 26 tests and 467 assertions on `autoerp_base_rent_overlap_20261201_test`. |
| `npm.cmd test -- resources/js/modules/vehicle-rental --pool=forks --maxWorkers=2` | Passed 193 tests in 39 files. |
| `npm.cmd test -- resources/js/modules/vehicle-rental/BaseRentBillingPanel.test.tsx` | Passed all 10 billing panel tests after the final panel edit. |
| `php vendor/bin/pint --test` with the five changed PHP files | Passed. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, `git diff --check` | Passed. |
| `markdownlint-cli2 --no-globs docs/changes/2026-12-01-base-rent-overlap-recovery.md` | Passed for this record. The repository-wide scan reported 3,720 existing issues in 280 files before this record was added. |

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
