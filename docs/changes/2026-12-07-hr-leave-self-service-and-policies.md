# HR leave self-service and policy validation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

| Finding | Change | Files |
| --- | --- | --- |
| A staff member using self-service could read coworkers' leave reasons, balances, and compensatory claims within the workspace. | Apply employee ownership to lists and details using the same manager exception as evidence downloads. Preserve workspace scoping for managers. Remove employee filters from the self-service lists. | `HrLeaveController.php`, `LeaveRequestsTab.tsx`, `CompOffClaimsTab.tsx` |
| The leave-type selector stopped after the first 100 records. The comp-off status control and several policy and claim fields lacked associated labels. The claim form blocked fractions accepted by the API. | Use the shared paginated lookup and labeled form controls. Allow claimed days between 0.50 and 1.00 with two decimal places. Cancel obsolete comp-off list requests and offer a retry on fetch failure. | `HrLeaveController.php`, `hrApi.ts`, `HrLeaveTypeSelect.tsx`, `CompOffClaimsTab.tsx`, `LeaveTypesTab.tsx`, `LeavePoliciesTab.tsx`, `LeaveRequestsTab.tsx` |
| A workspace policy could reference configuration local to another workspace. Partial date updates compared input strings and could reject a valid civil date. Oversized counts could pass validation on SQLite and fail at the storage boundary on MariaDB. A `null` count on update could silently change a threshold. | Validate and lock the leave type, department, or employment type available to the policy. Normalize effective dates before checking the range under the version lock. Validate the maximum count supported by storage and retain the stored count when a patch supplies `null`. | `HrLeaveController.php`, `LeaveManagementService.php`, `hrConstants.ts`, `LeaveTypesTab.tsx`, `LeavePoliciesTab.tsx` |

`hr.leaves.view` still allows personal records and workspace policy configuration to be read. `hr.leaves.manage` is required to read other employees' operational leave records. This uses the same role distinction already applied to leave evidence.

## Verification

- Automated regressions exercise ownership, manager scope, filtered lists, details, paginated type search, workspace policy references, effective dates, and day count boundaries. `LeaveManagementPhase2Test.php`, `LeaveManagementPage.test.tsx`
- Chrome used a synthetic SQLite fixture and separate staff and manager sessions. It created an employee, a searchable leave type, and a policy. The manager submitted a leave request for the coworker and the employee submitted their own request at 320 CSS pixels. The employee's response contained only their own records. The comp-off form accepted a 0.75-day input.
- The focused HR, payroll, and migration suites passed 125 tests with 1,861 assertions on SQLite and MariaDB. The HR and shared tab suites passed 36 frontend tests. Type checking, HR lint, Pint, the production build, and the Git whitespace check passed. The mobile policy and comp-off dialogs were reviewed visually.
