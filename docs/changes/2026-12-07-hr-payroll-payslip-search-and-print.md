# Payroll payslip search and printing

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

The payslip workspace filtered only the first page, required access to the separate pay-run list, and used pointer-only controls. Selecting a statement caused an extra list request and could leave stale results on screen. Printing included the browser workspace controls and used a fixed issuer name.

- `PayrollPayslipController.php` and `payrollApi.ts` search and paginate inside the tenant scope. The query matches payslip numbers, pay runs, and employee names and numbers. Existing endpoint filters remain available. Payslip-only users can load the workspace through the payslip API.
- `PayrollPayslip.php` retains employee identity on an authorized historical lookup after an employee is soft-deleted. `PayrollPayslipController.php` and `PayrollPayRunController.php` return the three identity fields used for payslips.
- `EmployeePayslipPage.tsx` and `components/PayslipStatement.tsx` support keyboard selection, focus the loaded statement, show the recorded status, and print the selected statement without the surrounding workspace. The statement uses recorded values and does not assign a legal issuer to historical data lacking a captured issuer.
- `PayrollApiTest.php` and `EmployeePayslipPage.test.tsx` cover historical search, paginated selection, statement status, and the employee payload. Interaction and reflow were assessed using the W3C reference. [WCAG keyboard operation](https://www.w3.org/WAI/WCAG22/Understanding/keyboard.html), [WCAG reflow](https://www.w3.org/WAI/WCAG22/Understanding/reflow.html)

## Verification

- The payslip pass completed 20 focused SQLite tests with 245 assertions, plus 10 focused frontend tests across payroll and HR civil-date behavior. The production build, TypeScript check, and ESLint passed.
- Chrome against a disposable Laravel instance verified pay-run search, the employee identity payload, keyboard selection and statement focus, the paid status, 320 CSS pixel reflow, and print mode with only the selected statement visible.
