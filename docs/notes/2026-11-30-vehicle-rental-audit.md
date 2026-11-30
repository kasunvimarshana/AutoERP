# Vehicle Rental audit findings

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The review traced the active provider and routes, React workspaces, request validation, services, model lifecycles, and the 28 Rental creation migrations. It covered reservations, customer and owner agreements, vehicle custody and replacement, running charts, incident evidence, expenses, billing and deposits, payment integration, vehicle finance, and report exports. The related Invoice, Payment, Finance, HR, and Reporting entry points were followed where Rental delegates behavior to them.

## Resolved

- Reservation conversion now requires the operation that creates the customer agreement and records both records in a single transaction. Reservation timestamps use UTC storage, conversion uses workspace civil dates, and confirmation shares the vehicle lock used by dispatch.
- Agreement-only running chart creation now requires an unambiguous vehicle use matching all supplied agreements. It keeps the caller’s expected version. Driver reassignment uses organization-scoped employee lookup and preserves reversed records.
- Billing views and summaries respect customer and owner permissions separately. Billing updates and cancellation are restricted to Rental documents. Stale draft edits return a conflict, and agreement attribution uses scoped source IDs and party identity.
- Expense reversal locks its allocations and rejects reversal while linked bills are live. Reversed allocations cannot be billed. Expense and allocation links are validated against the owning organization and physical use. Owner settlement selects and locks eligible owner deduction allocations during generation.
- Finance installments use the Invoice balance for reconciliation. Cancelling a payable restores the installment and records history. New payables use the active purchase invoice type. Automatic schedule generation uses the selected installment frequency, preserves month-end dates, and requires an explicit lender schedule for reducing-balance or residual-value terms.
- The invoice listing uses recorded, posted Rental invoices. Historical lessee balances use dated payment allocations and journal reversals, and reports reject historical calculations when required evidence is missing. Fleet reports apply organization scope and workspace dates. Owner statements attribute payments through invoice allocations, and licence status uses the positive days remaining.
- The reports workspace uses the dedicated report permission and hides links whose destination requires a separate permission.

## Decisions required

- Finance posting roles for installment principal, interest, fees, and recoverable tax need an approved posting profile. Legacy installment bills created with the retired Rental invoice type also need a governed remediation plan.
- Owner settlement caps can consume only part of an expense deduction or agreement adjustment. The existing allocations track a single invoice link. Preserving the unapplied amount across later bills requires an approved partial-application design and a reconciliation of any existing capped settlements.
- The legacy WHT worksheet uses estimated amounts and synthetic references. Moving to a statutory ledger requires reconciliation against posted Finance and Tax records. Cross-currency report totals also need a confirmed presentation and conversion policy.

## Verification gaps

- Interactive browser smoke and business acceptance remain open. The browser connection was unavailable, and automatic approval review rejected the headless browser launch as blocked by policy. Authenticated HTTP checks used a disposable local tenant.
- Historical reservations stored by the old path may contain wall-clock times without the original offset. Correcting populated records requires source evidence. The audit preserved existing migration history and did not rewrite stored dates or financial records.
- Parallel dispatch and billing contention, populated upgrades, backup and restore, and staging infrastructure were outside the executed verification.

The change record contains the file inventory and test results. [Vehicle Rental remediation and verification](../changes/2026-11-30-vehicle-rental-end-to-end-audit.md)
