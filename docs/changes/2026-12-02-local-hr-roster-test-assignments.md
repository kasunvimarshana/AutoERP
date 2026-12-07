# Local HR Roster Test Assignments

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objective

Prepare the configured local AutoERP database for a manual shift roster test on 2026-11-03 using two existing active test employees. No attendance punches, leave requests, salary records, or payroll transactions were created.

## Local data added

| Record | Values |
| --- | --- |
| Shift | `DAY_0800_1700_TEST`, 08:00 to 17:00, active, organization unit 1. |
| Break | Mandatory unpaid meal break, 12:00 to 13:00, 60 minutes. |
| Assignment | Service Supervisor (`EMP-000001`), specific date 2026-11-03. |
| Assignment | Auto Technician (`EMP-000002`), specific date 2026-11-03. |

The setup used the HR module's `ShiftRosterService` for the shift and assignments, created the break through the shift relationship, and wrapped the writes in one database transaction. It checked existing records before creating any new ones so the setup could be repeated without duplicate assignments.

## Verification

- The setup transaction completed successfully in the configured local MySQL database.
- Read-back through `ShiftRosterService::resolveShift()` returned `DAY_0800_1700_TEST` for both employees on 2026-11-03, from `specific_date` assignments, with 08:00 to 17:00 timing.
- The resolver reports 540 scheduled minutes for this shift. With an unpaid one-hour meal break, the current attendance calculation does not start overtime immediately after 17:00; this existing behavior remains a manual-test finding.
- No application source files or migrations were changed. Automated test suites were not run for this local data-only setup.
