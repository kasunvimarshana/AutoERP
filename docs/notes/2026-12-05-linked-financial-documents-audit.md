# Linked Financial Documents audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope

The review started at `1a3d428c8`. It followed Financial Position & Notes on customer and owner agreements through the scoped summary API, document association, Invoice lifecycle and balances, adjustment posting, Payment allocations and deposits, and the Rental document detail and statement. The source review included charge assessments, billing-cycle links, owner settlements, expenses and recoveries, adjustment evidence, frozen document snapshots, and the original creation migrations.

## Findings

| Status | Finding | Correction |
| --- | --- | --- |
| Resolved | Draft and approved charges increased the amount due. Draft and approved credits appeared available for use. | The agreement totals use posted settlement statuses and the agreement currency. Unposted charges and credits have distinct totals. The history still shows each document and its state. |
| Resolved | Agreement links could confuse a chart or expense reference with an agreement reference. Detail could infer an agreement from an unrelated prefix. Source rows from a different operating unit could contribute to matching. | Use typed source IDs and scoped cycle links first. The legacy lookup uses the full agreement reference and excludes typed evidence sources. Detail checks the source scope, agreement side, and document party. |
| Resolved | The table called owner documents standard invoices and sent users to a separate Invoice route that requires Invoice view permission. It showed credit as if it were a balance due and omitted applied credit and document currency. | Open the scoped Rental detail from the agreement. Use frozen document classification with the Rental Owner Payable Voucher title. Show currency, applied credit, and open amounts, with the same recorded balance used by the detail and statement. |
| Resolved | The credit target chooser included drafts, closed balances, and other currencies, and stayed visible on debit notes. The API could return a targeted credit with its pre-allocation status and amount. | Limit targets to open posted documents in the agreement currency and users with posting authorization. Validate the document's date, status, current locked balance, and association through the API. Return the current credit after applying it. |
| Resolved | A retry after an interrupted adjustment response could issue a second document. | Reuse the same request key for an identical retry. Record the key, adjustment, invoice, and any credit application in one transaction. Replays return the existing document and changed payloads with the same key are rejected. |
| Resolved | The agreement counted unposted deposits as collected. Changing the selected receipt or invoice could leave a suggested allocation above the available amount. | Show posted collections and unposted receipts separately. Keep deposit receipt reservation rules in Payment. Recalculate the allocation cap from both available funds and the open balance, with server-side validation under locking. |
| Resolved | Payment actions could appear while the Payment feature was disabled. The financial tab could appear without Invoicing. Expense allocations were displayed in the agreement currency even when recorded in another currency. | Honor module entitlements and permissions. Display the recorded expense currency and sum confirmed expense allocations in the matching agreement currency. |
| Verification gap | Production records and browser acceptance for real tenant roles require an environment and role accounts. | Automated verification uses disposable databases, authenticated API journeys, and frontend interaction tests. |

The changes use the existing database schema and Invoice and Payment lifecycle contracts. The audit used fixtures for financial records and made no production data changes.
