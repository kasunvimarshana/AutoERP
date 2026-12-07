# Payroll nonstandard runs and workspace enforcement

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Workflow changes

- **Supplementary and bonus runs.** `OffCyclePayRunForm.tsx`, `PayrollOffCycleCalculationService.php`, `PayRunExecutionService.php`, and the payroll API create a draft for one employee from explicitly selected pending adjustments. The run includes the entered reviewed withholding and contribution amounts and their assessment reference. Regular salary, attendance deductions, and loan installments are excluded. A bonus run accepts explicitly designated bonus adjustments. The backend checks the selected versions and available net pay and keeps the usual approval and ledger-posting steps. An unapproved off-cycle draft can be discarded to release its adjustments.
- **Corrections.** `PayrollPayRunReplacement.php`, its one-table migration, and the pay-run workflow create and retain a link to a reversed source. A replacement recalculates its original roster using the current effective inputs for that period. The same request returns the existing un-reversed replacement. Reversed payroll records retain their original values.
- **Workspace resolution.** Payroll HTTP routes now resolve the authenticated organization unit and check the HR entitlement. Payroll periods, pay runs, payslips, adjustments, and loan operations use the current or shared workspace. The browser reproduced a valid off-cycle request without a posting workspace before the middleware correction.

This workflow records a reviewed off-cycle assessment. It does not infer nonperiodic withholding from regular payroll tables. Oracle describes off-cycle additional payments separately from replacement corrections. Sri Lanka's published APIT tables also separate regular monthly income from lump-sum payments. [Oracle off-cycle guidance](https://docs.oracle.com/cd/F17865_02/hcm92pbr30/eng/hcm/hgpy/concept_UnderstandingOffCycleProcessing-e332ac.html), [Oracle correction guidance](https://docs.oracle.com/en/applications/peoplesoft/human-capital-management/9.2.055/peoplesoft-global-payroll/correcting-or-reversing-finalized-results.html), [Sri Lanka APIT tables](https://www.ird.gov.lk/en/publications/SitePages/apit_tax_tables.aspx)

## Upgrade behavior

Apply the replacement-source migration before deploying the linked correction workflow. Existing paid payroll keeps its values and history. An approved legacy nonstandard calculation without the reviewed input can be reversed and replaced through the documented workflow.

## Verification

The focused payroll and architecture gate passed 20 tests with 344 assertions on SQLite. MariaDB passed 133 HR, payroll, and architecture tests with 2,061 assertions before the final workspace routing changes. After adding the workspace middleware, Chrome verified creating a bonus from a selected adjustment, reviewing its recorded withholding and net pay, and creating a linked correction at 320 CSS pixels.
