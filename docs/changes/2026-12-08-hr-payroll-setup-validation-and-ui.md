# Payroll setup validation and workspace

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

- Payroll setup moved to a common workspace for structures, components, assignments, tax tables, and contributions. The React setup tabs use shared dialogs and controls, searchable relationship selectors, pagination, and the existing permissions. Payroll viewers can read setup and authorized operators can edit the sections they manage.
- `PayrollAssignmentController.php` scopes salary assignments to the employee's workspace, locks the employee before changes, and rejects overlapping effective dates. The assignment picker uses the same workspace eligibility. Responses contain the employee identity fields needed by payroll. Bank details are excluded from the list and restricted to salary-assignment managers on the detail endpoint.
- Salary structures accept active scoped earnings and deductions with fixed or percentage calculations. A percentage can refer to an earlier component and the engine uses that component's calculated amount. Existing unsupported calculation modes stop the run with an actionable validation message. Structure and component deletion requires the current version and preserves referenced assignments and payroll history.
- Tax tables validate ordered, non-overlapping brackets and allow one active schedule per workspace and effective year. An active table without brackets or with a duplicate active schedule stops calculations that would use it. Existing shared fallback and effective-year ordering continue to apply.
- Contribution rules support an explicit basic-salary-only basis. Existing rules keep their basic salary plus eligible earnings calculation. Configuration inputs use versioned updates and the applicable workspace.

## Verification

`PayrollApiTest.php` checks employee identity serialization, under-specified and conflicting writes, salary assignment and tax bracket overlap, and preservation of archived structures. `PayrollEngineTest.php` verifies percentage bases and both contribution bases using exact decimals. The broader HR, payroll, and architecture suite passed 134 tests with 2,153 assertions on MariaDB. Chrome at 320 CSS pixels verified creating a component, structure, salary assignment, tax table, and contribution rule, and editing an assignment with its current version.

## Operating assumptions

Assign salary changes at pay period boundaries so each employee has one salary assignment per regular pay period. A payroll operator must correct unsupported legacy calculations and ambiguous active tax schedules before recalculating affected drafts. The application uses the configured rates and documented contribution bases. Tenants must verify the correct rules and thresholds for their jurisdiction and pay cycle.
