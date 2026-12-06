# Linked Financial Documents reconciliation audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope and accounting evidence

Reviewed the customer and owner agreement summaries, Rental registers, detail and statement APIs, Invoice balances and credit applications, Payment posting and allocations, deposits, reversals, and the corresponding Finance journals from `f1ac3ae14`. The existing Invoice, Payment, and Finance records are the accounting evidence for the Rental views. A partial settlement leaves a document open. Payment and allocation dates describe different events. Reversal removes the settlement and preserves its history. [Microsoft partial payments](https://learn.microsoft.com/en-us/dynamics365/finance/accounts-receivable/customer-payments-partial-amount) · [Microsoft payment reversals](https://learn.microsoft.com/en-us/dynamics365/finance/accounts-payable/reverse-vendor-payment) · [Oracle Receivables applications](https://docs.oracle.com/en/cloud/saas/financials/25d/faofc/receivables-tables.html)

## Findings and corrections

| Classification | Finding | Correction |
| --- | --- | --- |
| Resolved | An overdue invoice could hide partial settlement. Status compared the recorded remaining balance to the separate invoice header total. A stale paid header could disqualify a record with an open settlement balance. | Show overdue and partial settlement together across the agreement, register, detail, and statement. Compare the remaining amount to the total from the same balance record. Use one open-balance rule for the payment chooser, deposits, and credit application. |
| Resolved | Detail could call a draft payment a receipt, conceal its payment date or tender references, or imply that a viewer without Payment access had no payment history. Statement and detail could report different payment evidence. | Use one scoped read for both Rental outputs. Detail shows allocation history and the appropriate print action. Statements include only current active applications of posted, approved payments. Both show the recorded payment and allocation dates and all available tender references. |
| Resolved | Voiding an unposted payment could leave pending allocations and an available unapplied balance on a terminal payment. | Void the pending rows, release their active identity slots, and cancel the unapplied balance in the transaction that records the payment void. Preserve allocation amounts and references for audit. |
| Resolved | Deposit endpoints could accept future civil dates through Rental. The deposit views used different receipt figures and omitted how much posted cash remained available to apply. | Validate against the workspace business date and use a common, agreement-scoped deposit summary. Show posted collections, unposted reservations, unapplied funds, and remaining collection capacity using the recorded amounts. |
| Resolved | A historical security deposit could appear in the ordinary party advance balance and be allocated without a verified original agreement. | Exclude both security deposit source types from ordinary advances. Keep the historical record and require original agreement evidence before applying funds with the retired source identity. |
| Resolved | A document with conflicting typed sources for two agreements of the same party could count on both summaries even though detail could not resolve one agreement. | Require a single agreement among the strongest recorded associations. Conflicting direct cycle links or typed sources cannot drive agreement balances or agreement-specific settlement. Keep the financial document available in the scoped register. |
| Resolved | A Rental viewer could receive a document-only figure under the same net account field used for viewers who can see unapplied advances. | Expose a named net document balance to Rental viewers and provide net account standing when the user can access the advance evidence. |
| Verification gap | Production tenant payment records, banking evidence, and deployed role configuration were outside the available database scope. | Use the configured local database for read-only reconciliation and disposable SQLite and MariaDB fixtures for tested writes. |

## Configured local records

- Nine linked documents had one verified agreement each and conserved their recorded balances. The two customer invoices were fully settled by LKR 200,000 and LKR 100,000 allocations from one LKR 300,000 posted receipt. Its tender and current allocations matched the recorded total and left zero unapplied.
- The owner voucher had LKR 2,100 applied from four credit notes, zero cash disbursement, and LKR 147,900 remaining. The four credit note balances matched their recorded applications. Two unposted documents remained outside posted exposure.
- All ten referenced Finance journals resolved in the owning organization and had equal debit and credit totals. The reconciliation made no financial data writes. It verified internal consistency within the configured database.
