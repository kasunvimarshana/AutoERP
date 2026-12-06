# Vehicle Rental report coverage audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The audit starts from `73a5d8ea5` and follows the active Rental and Reporting routes, owning records, state transitions, workspace calendar, report queries, and print paths. Earlier audits establish the statement, allocation, ledger, and compliance rules. Current source takes precedence. [Prior report audit](2026-12-06-vehicle-rental-reports-audit.md) · [Report cutoffs and exports](2026-12-06-vehicle-rental-report-cutoff-audit.md)

## Report inventory

| Workflow | Available report and business question | Owning evidence |
| --- | --- | --- |
| Reservation and dispatch | Reservation Pipeline, Vehicle Dispatch Schedule, Open Vehicle Returns, Vehicle Availability, and Rental Reservations. See demand, assignments, vehicles due back, and what can be dispatched. | Reservation pickup and return requests, VehicleUse plans and recorded custody, and the availability blocker. |
| Customer and owner agreements | Customer and Owner Agreement Renewals and agreement registers. See expiring contracts, successor drafts, and source vehicles. | Agreement civil dates, agreement status, immutable party snapshots, and successor relationships. |
| Fleet supply and usage | Fleet Utilization, Running Chart Sheet, Daily Running Chart, and Driver Overtime and Night-Out. See recorded fleet exposure, use, distance, and trips. | Company ownership, owner agreements, VehicleUse events, and finalized Running Charts. The shared chart registers retain their status column for lifecycle review. |
| Compliance and incidents | Revenue Licence Expiry, Insurance Expiry, and Rental Incident and Damage Risk. See renewal deadlines, missing evidence, and incident disposition. | Vehicle documents and Rental incident evidence, reviews, and attachments. Service job history belongs to Vehicle Service. |
| Billing | Customer and Owner Billing Cycle Registers, Rental Revenue, and Invoices and Credits. See work in progress and issued financial documents. | BillingCycle state, chart attachments, invoice links, Invoice source attribution, and recorded financial lines. |
| Collections and deposits | Lessee Outstanding and Security Deposits Held. See cutoff receivables and currently held receipt balances. | Invoice due dates, receipts and allocations, rental credits, and Payment's unapplied balances. |
| Owner payables and payments | Owner bills, bill breakdown, settlements, withholding, owner and vehicle statements, owner payment vouchers. See payables, applied payments, and source history. Tenant-wide payable aging is available in Finance Reporting. | Owner bills, credits, Payment voucher and allocation evidence, and Finance journals. |
| Fleet costs and finance | Fleet Rental Expenses, Expense Recoveries and Owner Deductions, Vehicle Lease Installments, and Fleet Vehicle Profitability. See recorded costs, billing recoveries, lease payments, and vehicle contribution. | Rental expenses and allocations, installment schedules and stored balance, posted invoices and bills, and physical usage. |
| Financial controls | Rental Document Reconciliation. Find document, posting, balance, and settlement inconsistencies that need investigation. | Invoice sources and posting plans, payments, balances, and Finance journals. |

## Implementation design

| Business question | Source and report decision |
| --- | --- |
| What reservations need attention, what vehicles are due out or back, and which returns have no date? | Use the reservation's requested pickup instant and current status, the planned handover on a planned assignment, and the planned return on an assignment still in physical custody. Show undated open returns separately. Convert inclusive workspace dates to half-open UTC intervals for timestamps. |
| Which agreements end and do they have a successor? | Report active customer and owner agreements by recorded civil end date. Include successor reference and status from that branch. Open-ended agreements have no renewal date. |
| What billing work is unfinished? | Report customer and owner cycles by overlapping civil service period, with stage, attached chart count, invoice references and current document statuses. A cycle's completion and a document's posting are distinct. Uncreated cycles and amounts requiring a billing decision cannot be inferred from this register. |
| Which deposits remain held? | Read posted inbound rental deposit receipts and their current unapplied balances from Payment. Filter by original receipt business date. Show receipt, refund, and outstanding unapplied amounts in the receipt currency. This is a current register and balances reflect later posted activity. |
| Which costs are candidates for recovery or deduction? | Report confirmed and invoiced customer and owner expense splits by business expense date. Show the recorded allocation amount in the source currency and the current linked document status. Company costs remain in the expense register. |
| How much of the recorded rental supply is used? | Use unique civil dates with company ownership or effective lease coverage as the denominator. Use custody on those same dates as the numerator. Preserve total observed custody for evidence. Use elapsed dates only and expose unavailable denominator evidence. |

The changes use existing source records and permissions. No persistence changes or backfill are required. Report queries use the active organization and tenant, scope related records, and sort by business date and a stable identifier. Screen results are paginated and exports use the same filters and columns. Rolling back the implementation removes the new reads and restores the previous fleet measure without modifying source records.

The industry filings confirm the importance of defining the utilization denominator and the period of measurement. AutoERP uses local civil dates and recorded supply coverage, so the resulting rates are specific to this system. [Hertz 2025 Form 10-K](https://www.sec.gov/Archives/edgar/data/1657853/000165785326000008/htz-20251231.htm) · [Avis Budget Group operating metrics](https://www.sec.gov/Archives/edgar/data/723612/000072361226000042/a03-pressreleasexq3f26.htm)

## Audit dispositions

| Status | Finding | Resolution or evidence needed |
| --- | --- | --- |
| Resolved | Period utilization gave full-period denominator weight to vehicles acquired late and to unelapsed dates. It could also present a zero rate where supply was unknown. | Use bounded, deduplicated civil supply intervals. Count custody only within those dates for the rate and surface unmatched custody. Preserve total observed custody and mileage. |
| Resolved | Active workflow registers and the Dashboard lacked date-filtered, printable queues for handovers, returns, renewals, billing cycles, deposits, and recoveries. | Add nine permission-aware Rental reports with stable pagination and print, HTML, and PDF output. |
| Resolved | The Rental hub exposed the owner voucher register without checking Reporting entitlement and gave no path to the other shared Rental registers. | Include shared links only when the role has report access and the workspace has Reporting enabled. |
| Decision required | Historical days available for dispatch, utilization net of maintenance and breakdown time, and downtime cost. | Historical operational status intervals and approved downtime attribution are needed. The new rate measures verified rental supply and custody. |
| Decision required | Backlog amounts for billing cycles that were never created, contractual future revenue, and unbilled chart revenue. | The owning workflows require agreement policy, explicit charge assessment, and billing decisions. Current reports expose existing cycle and charge evidence. |
| Decision required | Reservation demand conversion cohorts, incident liability and claim settlements, and fully allocated vehicle profit. | Conversion metrics need an agreed cohort and treatment of cancellations and rebookings. Liability and complete profit require source events, recognized amounts, and allocation policies. |
| Verification gap | Historical rows with missing reversal business dates or ambiguous financial attribution. | Obtain the original business evidence and reconcile through the owning modules. |
