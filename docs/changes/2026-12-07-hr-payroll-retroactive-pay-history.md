# Retroactive payroll entitlement and payment history

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

Retrying an arrears calculation could queue the same salary difference again. The service also selected the first active salary assignment regardless of its effective dates. A historical pay run could be reversed after a dependent arrears payment had posted.

- `PayrollRetroactivePayService.php` uses the single salary assignment effective in the open target period. It serializes calculation on the employee and records each historical payslip supplying the incremental adjustment. The historical day fraction uses civil dates and exact decimal arithmetic. Pending and paid amounts already attributable to the same payslip reduce the new adjustment. Cancellation releases the allocation and keeps its history.
- `2026_12_07_160001_create_payroll_retroactive_pay_sources_table.php`, `PayrollRetroactivePaySource.php`, and the owning Eloquent relationships preserve each source and amount with restrictive same-tenant foreign keys.
- `PayRunExecutionService.php` checks that each referenced historical payslip is still paid when approving or posting the adjustment. A historical pay run with a posted dependent adjustment can be reversed after the dependent payment is reversed. A pending adjustment citing a reversed source must be withdrawn and recalculated.

## Upgrade behavior

Apply the additive migration before deploying this application version. Existing adjustment values and paid payslips stay intact. Older adjustments do not contain an authoritative link to the payslip that generated their amount. Review potentially overlapping historical arrears using the original payroll records before generating a new one for the same coverage.

## Verification

`PayrollEngineTest.php` reproduced the duplicate adjustment with identical input. The regression covers an exact retry, an additional salary increase, cancellation, the posted reversal dependency, and rejection of a pending adjustment after its source was reversed. The focused SQLite gate passed 20 tests with 302 assertions.
