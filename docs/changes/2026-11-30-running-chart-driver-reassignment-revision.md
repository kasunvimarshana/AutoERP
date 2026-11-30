# Running chart creation after driver reassignment

## Context and objectives

Support reference `01M8NST07SY7183ZHMP6RAVGX3` identified a running chart creation failure in Vehicle Rental. Driver reassignment advanced the vehicle assignment to revision 3 without recording the corresponding `vehicle_rental_use_history` row. The `vrc_revision_fk` constraint rejected the chart because it referenced that missing revision.

Driver reassignment now records the vehicle assignment history in the same transaction that advances its version and saves the reassignment. The history includes the actor, reason, and assignment snapshot.

## Files changed

| File | Change |
| --- | --- |
| [VehicleUseAction.php](../../app/Modules/VehicleRental/Enums/VehicleUseAction.php) | Added the driver reassignment history action. |
| [VehicleUseService.php](../../app/Modules/VehicleRental/Services/VehicleUseService.php) | Centralized the version increment and history write for an existing assignment. |
| [VehicleDriverReassignmentService.php](../../app/Modules/VehicleRental/Services/VehicleDriverReassignmentService.php) | Used the shared revision write inside the reassignment transaction. |
| [VehicleDriverReassignmentTest.php](../../app/Modules/VehicleRental/Tests/VehicleDriverReassignmentTest.php) | Extended the reassignment test to verify chart creation, chart finalization, and the recorded revision. |
| [Change record](2026-11-30-running-chart-driver-reassignment-revision.md) | Documented the incident, local data recovery, and verification. |

## Local data recovery

Restored revision 3 for vehicle assignment 1 in the local MariaDB database. Reassignment record 1 supplied the original actor and reason, and its creation timestamp matched the assignment's update timestamp. The current assignment matched the revision 2 snapshot except for the version and update timestamp. The recovery appended the missing snapshot with the actual recovery time as its recording timestamp. A subsequent scan found zero assignment history gaps.

## Verification

| Check | Result |
| --- | --- |
| Extended regression test on SQLite before the fix | Reproduced `FOREIGN KEY constraint failed` when creating a chart against revision 3. |
| `php vendor/bin/phpunit --filter 'Modules\\VehicleRental\\Tests\\' --do-not-cache-result` | SQLite passed 371 tests and 3,176 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'Modules\\VehicleRental\\Tests\\' --do-not-cache-result` | MariaDB 10.4.32 passed 371 tests and 3,176 assertions on `autoerp_test`. |
| `php vendor/bin/pint --test` for the four changed PHP files | Passed. |
| `git diff --check` | Passed. |
| Running chart creation against the repaired local assignment | The original chart values with a verification reference created a draft linked to revision 3 and wrote one chart history entry. The verification transaction was rolled back. |

## Author and maintainer

- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** kasunvmail@gmail.com
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP
