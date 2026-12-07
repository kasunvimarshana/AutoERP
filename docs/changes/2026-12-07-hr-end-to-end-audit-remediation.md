# 2026-12-07 HR end-to-end audit and remediation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Reason

The HR audit found failures across attendance lifecycle controls, employee records, scheduling, leave balances, biometric processing, and payroll. Several workflows worked in isolation but lost information or allowed an inconsistent state when used across modules. The findings, assumptions, and reference links are recorded in the [HR audit notes](../notes/2026-12-07-hr-end-to-end-audit.md).

## Affected areas

| Files and components | Changes |
| --- | --- |
| HR attendance engine, regularization, anomaly service, capture adapters, and attendance period closure | Serialize employee attendance changes, assign overnight punches to the correct civil date, preserve original evidence and adjustments, reject changes in finalized date ranges, and validate workspace, credentials, and geofences. |
| HR employee endpoints, relation resources and services, organization access audit, and master data | Link sign-in accounts through existing authorization rules, version employee and relation changes, retain supporting documents and historical dependencies, preserve current availability, and reject hierarchy cycles. |
| HR shift and holiday services and roster screens | Apply effective dates, verify workspace and assignment conflicts, protect rotation changes with row versions, scope holiday defaults, and paginate bounded roster requests. |
| HR leave services, scheduler, and balances UI | Store charged leave days at submission, post monthly and quarterly installments after period close, prorate eligible calendar days, carry valid balances forward, and record ordinary and compensatory leave expiry. |
| HR biometric adapters, queue jobs, and device UI | Authenticate inbound devices, restore tenant context, preserve raw-punch idempotency and direction, poll supported devices across pages, avoid exposing credentials, and replace the standalone ZKTeco socket placeholder with a locked SDK. |
| Payroll attendance aggregation and calculation | Respect recorded leave fractions and holiday premium multipliers when calculating deductions and actual overtime amounts. |
| HR database migrations | Add six forward migrations for charged leave days, compensatory-off allocations, worked-holiday rates, periodic leave accrual, ordinary leave carry-forward, and attendance period closures. |
| HR React workspaces and shared route entitlements | Add account linkage and a punch-only QR flow, paginate operational lists, and send server-issued versions on protected writes. |

## Verified behavior

- A Chrome smoke test used the built React application and Laravel against an isolated SQLite database. A synthetic manager linked a sign-in account, the displayed QR decoded to the kiosk form, and a synthetic employee with punch permission alone signed in and recorded a punch.
- The focused HR and route-access frontend suite passed 61 tests in nine files. The production frontend build and TypeScript check passed.
- Composer validated the lockfile and reported no dependency advisories during installation.
- The focused HR, payroll, and architecture PHP suite passed on SQLite and MariaDB 10.4.32, with 103 tests and 1,417 assertions on each engine.
- The upgrade rehearsal applied, rolled back, and reapplied all six migrations on an isolated installation. A finalized attendance record and an approved leave request retained their values, identifiers, and row versions.
- The focused coverage includes monthly and quarterly close, partial-period accrual, carry-forward expiry, cross-year compensatory off, holiday overtime after a rate edit, empty days in finalized attendance periods, device log pagination, and stale mutation conflicts.
- A two-connection MariaDB check verified that an active attendance writer delays finalization and that a committed closure then rejects a late punch.
- The full PHP suite passed with 1,725 tests and 18,416 assertions. Pint, ESLint, and the Git whitespace check passed.
