# Payroll basic salary overlap check

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Finding and change

A supplementary draft prepared after the regular run was paid still contained the employee's entire basic salary. After the loan safeguard removed the duplicate loan deduction, payment of the second run could post the same employee's basic salary again.

`PayRunExecutionService.php` now locks the employees in the calculation and reads paid payslips with a locking query. Payment stops before Finance posting when an employee has a positive basic salary amount in both the approved run and an overlapping paid run. This covers independently created pay periods with overlapping dates. A reversed payslip does not count as a paid salary. The existing paid payslip and ledger journal are retained.

## Verification

`PayrollEngineTest.php` reproduced a successful second payment and now verifies the 409 response for an additional run in the same pay period and a different pay period with overlapping dates. Both checks preserve the original Finance posting context. The focused SQLite and MariaDB runs each passed 20 tests with 292 assertions.

## Nonstandard calculation research

The API accepts standard, supplementary, correction, and bonus types. The audit found that the calculation applies the same earnings rules to each type. A replacement should point to the reversed run whose results it corrects. Additional payments should use explicitly selected earnings and their applicable withholding rules. Oracle separates additional payments from adjustments to finalized payroll. Sri Lanka's published APIT guidance distinguishes regular monthly earnings from lump-sum payments and uses different calculation inputs. [Oracle off-cycle payroll](https://docs.oracle.com/cd/F17865_02/hcm92pbr30/eng/hcm/hgpy/concept_UnderstandingOffCycleProcessing-e332ac.html), [Oracle payroll corrections](https://docs.oracle.com/en/applications/peoplesoft/human-capital-management/9.2.055/peoplesoft-global-payroll/correcting-or-reversing-finalized-results.html), [Sri Lanka APIT tables](https://www.ird.gov.lk/en/publications/SitePages/apit_tax_tables.aspx)
