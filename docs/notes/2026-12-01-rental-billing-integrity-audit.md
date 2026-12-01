# Vehicle Rental billing integrity audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope and ownership

The review started at `b5c3439f7`. It used the registered Rental provider, 147 Rental API routes, the React Rental workspaces, 28 Rental creation migrations, and the existing operational and financial audit records to trace the workflow. The read-only inventory found one local tenant and zero reservations, customer agreements, owner agreements, Running Charts, billing cycles, invoices, payments, and payment allocations. Financial verification uses synthetic transactions.

| Workflow | Authority and behavior reviewed |
| --- | --- |
| Reservations, agreements, and vehicle use | Rental owns booking and agreement lifecycles. VehicleUse links each physical assignment to its applicable commercial parties and preserves custody and replacement history. |
| Running Charts and incidents | Finalized chart evidence supplies mileage, overtime and overnight counts. Customer and Owner assessments use separate source types and agreement rates. Rental keeps operational evidence and governed correction history. |
| Expenses and vehicle finance | Rental authorizes recovery and payable sources. Draft and approved expenses have distinct states. Installments use the shared supplier invoice and payment lifecycles. |
| Customer billing and Owner payables | Customer invoices are outbound receivables. Owner bills are inbound payables. Agreement, cycle, charge and recovery sources govern billing eligibility and overlap. Both produce stored Invoice lines, tax evidence and posting plans, with party and supply-period snapshots. |
| Approval, posting, and settlement | Invoice enforces lifecycle transitions, versions, and balance changes. Tax and Finance post the applicable tax and journal records. Payment owns receipts, disbursements, and cash allocations. Applied credit is separate from cash. Pending or reversed cash remains operational history. |
| Registers, statements, and exports | Rental detail reads the selected document and its sources. Signed HTML and PDF use the same financial presentation. Combined register amounts use each document's currency and configured precision. |

The presentation follows the billing convention of reconciling line extensions, allowances, tax, the document total and amounts already settled. Owner bill labels identify the supplier and the paying party. Source coverage and document history support duplicate prevention beyond document numbering. The draft, posted and settled phases remain explicit. [OpenPeppol Billing](https://docs.peppol.eu/poacc/billing/3.0/bis/) · [OpenPeppol Self-Billing](https://docs.peppol.eu/poacc/self-billing/3.0/bis-sb/) · [Oracle Payables duplicate checks](https://docs.oracle.com/en/cloud/saas/financials/26a/fappp/how-can-i-find-duplicate-invoices-without-considering-the.html) · [Stripe invoicing lifecycle](https://docs.stripe.com/invoicing/overview)

## Resolved findings

| Finding | Correction |
| --- | --- |
| Releasing a provisional invoice while a supplementary document was active could cancel the cycle and release the chart period for billing again. | The shared Invoice restoration handler checks active dependent documents in the same transaction. A rejected action rolls back invoice status and balance changes. |
| Billing Cockpit cancellation could void an adopted Owner assessment or bypass the later-assessment guard on a mileage pool. | Usage and adopted settlement assessments retain their source facts. The governed usage workflow still checks dependent assessments before a void. Standalone base rent retains its cancellation behavior and uses the scoped charge void guard. |
| Standalone usage, Owner settlement and cycle overtime lines could show a quantity of one while the evidence contained kilometres, nights or hours. | Verified rates and quantities appear when their exact extension matches the approved amount. Fractional or reviewed exceptions retain the recorded extension and calculation detail. Standalone source allocation still consumes exactly one assessment. |
| Quotation fields accepted scientific notation or precision unsupported by the calculator. Overtime labels asserted multipliers even though the inputs were already tier rates. Direct Customer quotations omitted applicable air-conditioning charges. | Business dates and decimal inputs use strict validation. Quotation copy identifies selected tier rates. Customer estimates use finalized chart evidence for applicable air-conditioning charges and decimal arithmetic for mileage aggregation. |
| The single-document statement displayed aggregate settlement amounts without the supporting entries. The detail and signed print views lacked ordinary tax components. | Statements list signed adjustments, applied cash, and credit references for the selected party and document. Detail and signed print show snapshotted tax names, rates where applicable, and amounts. Rental detail also shows the recorded supply period and available contact snapshot. |
| The combined register used the default currency in its rows. Deduction and withholding summaries could use unsigned header figures. | Currency precision follows the document or summary bucket. Commercial deductions and withholding use their recorded effects. |

## Open decisions and verification

- **Decision required.** Finance needs to confirm how to carry Owner deductions that exceed the current payable, reverse an applied credit, and handle tax or payable amounts below the currency's minor unit. The shared Tax engine can retain six decimal places and existing documents can contain those amounts.
- **Decision required.** Agreement policy needs to specify allowance treatment for periods spanning multiple allowance windows, and the treatment of replacement, downtime, deposit priority, and other historical cases without confirmed monetary entitlement.
- **Verification gap.** The local database has no operational transactions for historical reconciliation. Populated staging acceptance, physical printing and simultaneous operators exercising the same financial records remain open.

[Operational audit](2026-12-01-vehicle-rental-audit.md) · [Financial audit](2026-12-01-vehicle-rental-financial-audit.md) · [Report audit](2026-12-01-vehicle-rental-report-audit.md)
