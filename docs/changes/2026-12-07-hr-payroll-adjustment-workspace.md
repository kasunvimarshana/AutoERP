# Payroll adjustment workspace

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

Payroll could record and cancel manual additions, deductions, and reimbursements through the API, but the application had no screen for those operations. Invalid employee or pay-period references could reach the database. The existing HR employee lookup also returned directory fields that payroll forms did not need.

- `PayrollAdjustmentPage.tsx`, `payrollApi.ts`, and the payroll route and navigation configuration add a paginated adjustment history, a form to enter a manual adjustment, and cancellation using the displayed version. Payroll viewers can read the list. Payroll adjustment managers can create and cancel pending adjustments.
- `PayrollAdjustmentController.php` checks employee, salary component, and open pay period references in the applicable workspace before saving. The list exposes the employee identity fields needed to recognize the adjustment and keeps access to authorized historical identities.
- `PayrollEmployeeLookupController.php`, `EmployeeQueryService.php`, and `PayrollEmployeeSelect.tsx` add a workspace-scoped lookup limited to active employee names and numbers. The lookup is shared by loan, manual adjustment, and retroactive pay forms and requires payroll loan or adjustment management permission.

## Verification

`PayrollApiTest.php` verifies the employee lookup response and its permission boundary, out-of-scope references, manual adjustment creation, stale cancellation, and cancellation with the current version. `PayrollAdjustmentPage.test.tsx` verifies the form and cancellation through the payroll HTTP client. The focused SQLite gate passed 20 tests with 286 assertions.

- The equivalent HR, payroll, and architecture MariaDB gate passed 133 tests with 2,003 assertions.
- Chrome verified adjustment creation, employee lookup, versioned cancellation, the cancelled filter, and a 320 CSS pixel viewport using a disposable Laravel instance.
