# Regular payroll tax and deduction validation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

- `PayrollCalculationEngine.php` calculates taxable income from eligible earnings and subtracts deductions for unpaid time before computing withholding. It rejects excess deductions that would create negative net pay. A failed calculation rolls back the draft update and its related writes.
- `PayrollStatutoryService.php` calculates contributions from the employee's workspace and shared rules. `PayrollTaxService.php` selects the latest active schedule through the payout year and prefers the workspace schedule when both schedules have the same effective year.
- `PayrollEngineTest.php` reproduces a different branch's contribution rule leaking into the calculation. The regression verifies the employee's applicable contribution and withholding, the effect of unpaid time and non-taxable allowances, and rejection of negative net pay.

## Verification

The focused payroll and architecture suite passed 20 tests with 350 assertions on SQLite. The broader HR, payroll, and architecture suite passed 133 tests with 2,067 assertions on MariaDB. The full SQLite application suite passed 1,736 tests with 18,821 assertions. These results exercise the configured tax schedules and contribution rules in the test database.
