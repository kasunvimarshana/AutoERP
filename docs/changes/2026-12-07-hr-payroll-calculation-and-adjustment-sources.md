# HR attendance in payroll calculations and adjustment sources

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

| Finding | Change | Files |
| --- | --- | --- |
| The pay-period boundary was passed as a timestamp. SQLite omitted attendance on the first day, and the leave-day comparison omitted the first civil day independently of the database. | Pass both period bounds as civil dates. Keep the first and last dates inclusive when loading attendance, leave, and active assignments. | `PayrollCalculationEngine.php`, `PayRunExecutionService.php` |
| Normal overtime used the two-decimal display hours to calculate pay. In the regression, 241 minutes at 1,875 per hour paid 7,518.75 instead of 7,531.25. | Keep the recorded minutes through overtime pricing and present the actual minutes in the calculation explanation. Use the shared decimal arithmetic for the rates and minute calculation. | `PayrollAttendanceIntegrationService.php`, `PayrollCalculationEngine.php` |
| An organization-specific run paid other workspaces' employees through local or shared salary assignments. Multiple effective salary assignments for one employee could cause a duplicate-payslip database error. | Limit workspace runs to that workspace's employees and compatible assignments. Detect ambiguous salary assignments and report the employee number. Preserve the existing draft if recalculation fails. | `PayRunExecutionService.php` |
| Payment marked all eligible pending adjustments applied, including adjustments absent from the approved payslip. Cancelling an adjustment could also race with payment. | Save the included adjustment IDs and versions with each payslip. Validate and lock those exact sources before approval and payment. Keep later adjustments pending. Reversal releases the applied adjustments and keeps their calculation history. Cancellation requires a current version and takes the same adjustment row lock. | `2026_12_07_140001_create_payroll_payslip_adjustment_sources_table.php`, `PayrollPayslipAdjustmentSource.php`, `PayrollPayslip.php`, `CalculatedPayslipDTO.php`, `PayrollCalculationEngine.php`, `PayRunExecutionService.php`, `PayrollAdjustmentController.php`, `payrollApi.ts` |
| Pay-run actions could omit the version of the record being acted on. | Calculation, approval, payment, and reversal require the displayed version. The screen announces a conflict and offers to refresh the results. | `PayrollPayRunController.php`, `payrollApi.ts`, `payrollTypes.ts`, `PayRunManagementPage.tsx` |
| The pay-run screen filtered only the first page of results, and the period picker omitted older periods. Summary cards totaled incomplete results, included reversed runs, and displayed a fixed dollar sign. | Search periods by name across pages, filter pay runs on the server, and keep access to every results page. Display recorded gross and net amounts per run. Use the shared controls and dialogs for payroll forms. Keep the run number, status, and actions visible together on narrow screens. | `PayrollPeriodController.php`, `PayrollPayRunController.php`, `payrollApi.ts`, `PayPeriodSelect.tsx`, `PayRunManagementPage.tsx` |
| Both new tenant-owned audit tables lacked the composite tenant identity required by the architecture gate. | Add the `[id, tenant_id]` candidate key to each new creation migration. | `2026_12_07_130007_create_hr_leave_cancellations_table.php`, `2026_12_07_140001_create_payroll_payslip_adjustment_sources_table.php` |
| Retroactive pay reported that an adjustment had been queued when the API returned no salary difference. | Present the actual calculation outcome. | `payrollApi.ts`, `PayRunManagementPage.tsx`, `PayrollApiTest.php` |

Tenant-wide pay periods retain their existing ability to include multiple workspaces. Where more than one active salary assignment applies to an employee in the same run, the engine reports the conflict without choosing a rate or inventing a split.

## Upgrade behavior

Apply the additive source-table migration before deploying this application version. Existing payroll and adjustment rows require no data rewrite. Legacy draft calculations with adjustment lines can be recalculated to capture the sources. An approved legacy run with adjustment lines and no source records must be reversed and replaced before payment. Posted payroll history keeps its existing values and links.

## Verification

- `PayrollEngineTest.php` reproduced the first-day omission, minute-rate error, cross-workspace selection, and late adjustment posting before remediation. The regressions also cover duplicate assignments, draft recalculation, source retention on reversal, and a payment conflict before the Finance posting call.
- The pay-run changes passed 20 focused SQLite tests with 236 assertions and 133 MariaDB HR, payroll, and architecture tests with 1,953 assertions. The earlier full SQLite run passed 1,736 tests with 18,681 assertions after the tenant identity correction. The pay-run frontend pass completed 190 files with 853 tests.
- The SQLite migration rehearsal applied, rolled back, and reapplied the new payroll table while preserving the values of two existing pay runs, payslips, and adjustment records. Chrome verified the current-version payment check, adjustment conflict, list refresh, keyboard focus return, historical period search, and a 320 CSS pixel viewport.
- Civil date handling and decimal division were checked against the framework and language documentation. [Laravel date query methods](https://api.laravel.com/docs/12.x/Illuminate/Database/Query/Builder.html#method_whereDate), [PHP decimal division](https://www.php.net/manual/en/function.bcdiv.php)
- Modal interaction and narrow layouts were checked against W3C guidance. [WCAG reflow](https://www.w3.org/WAI/WCAG22/Understanding/reflow.html), [WAI modal dialog pattern](https://www.w3.org/WAI/ARIA/apg/patterns/dialog-modal/)
