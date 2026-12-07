# HR leave cancellation history

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

Cancelling an approved leave request replaced its approval note with the cancellation reason. The cancelling user's ID was supplied to the service and discarded. The API could confirm the new status but could not identify who made that change or when.

| Files | Change |
| --- | --- |
| `2026_12_07_130007_create_hr_leave_cancellations_table.php`, `HrLeaveCancellation.php`, `HrLeaveRequest.php` | Add a retained cancellation record with the previous status, author, time, and reason. Same-tenant foreign keys preserve the link to the request and actor. One cancellation per request is enforced by a unique key. |
| `LeaveManagementService.php`, `HrLeaveController.php` | Record the cancellation in the same transaction as the status, balance, and attendance updates. Keep the approval note. Return the cancellation with the existing scoped API resources. |
| `LeaveRequestsTab.tsx`, `hrTypes.ts`, `docs/hr-user-guide.md` | Show cancellation details on request rows. Use civil dates for the leave period and the workspace timezone for the cancellation time. Show the cancel action to leave managers with the permission required by the endpoint. |
| `LeaveManagementPhase2Test.php` | Verify approval notes and evidence survive cancellation. Check the previous status, author, and timestamp, reject a stale retry, and retain the actor in authorized history after archiving their account. |

Apply the forward migration before deploying this application version. It adds the history table and keeps existing request data. Existing cancellations can still show their legacy reason. A legacy request has no separate author or timestamp unless the source records recorded those facts elsewhere.

## Verification

- The isolated SQLite upgrade rehearsal applied, rolled back, and reapplied the new migration. All three existing requests kept their identifiers, status, approval notes, and row versions.
- Chrome used the production build and separate manager and employee sessions to approve and cancel a request at 320 CSS pixels. The stored approver and approval timestamp remained intact, and the employee could open the cancellation details from the refreshed list.
- With cancellation history included, the focused HR, payroll, and migration suites passed 125 tests with 1,882 assertions on both SQLite and MariaDB. Pint and the Git whitespace check passed.
- The HR and shared tab suites passed 37 frontend tests. Type checking, HR lint, and the production build passed.
