# Linked Financial Documents status audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope and evidence

The audit started from `55a98ab37` and revisited the [December 5 financial documents audit](2026-12-05-linked-financial-documents-audit.md). It traced customer and owner agreement review, the summary API, Invoice status and balance models, Rental document and statement endpoints, payment and deposit allocation, adjustment histories, billing cycle and owner settlement selection, and the associated creation migrations. The Invoice module owns lifecycle transitions and recorded balances. The Rental module owns agreement association and display of settlement state. The Eloquent relationship existence and eager loading rules inform the branch and balance predicates. [Laravel relationship documentation](https://laravel.com/docs/12.x/eloquent-relationships)

## Findings

| Classification | Finding | Correction |
| --- | --- | --- |
| Resolved | The agreement table displayed generic invoice status. Detail could call a partially applied credit available and call a fully applied credit paid. | Use one settlement classification in the agreement, register, document detail, and single-document statement. Retain the recorded lifecycle status in the API. |
| Resolved | The browser's statement action could open JSON because the API client's default Accept header took precedence over the requested print format. | Give an explicit export format precedence over default content negotiation. Retain JSON for existing requests that accept JSON and omit a format. |
| Resolved | Register filters used the invoice header amount, while detail used the balance record. Draft amounts and overdue status could also disagree across views. Legacy records without a balance row could still be offered for settlement. | Filter by the same balance relationship used for display, with the invoice header serving as a read-only fallback. Determine overdue from the workspace business date. Add all supported balance filters and require a balance row for settlement. |
| Resolved | Overpayments reduced the displayed total of open receivables or payables. | Sum positive balances and overpayments separately. Apply the overpayment once in net account standing. |
| Resolved | Standalone notes could be returned to the billing queue on cancellation or reversal. Rental cancellation also re-ran the Invoice balance cancellation. | Void standalone adjustments with an audit event and retain the linked document. Exclude historical standalone adjustments from billing queues using their original Draft-to-Applied history. Continue to restore independent authorized adjustments when their billing document is released. Let Invoice perform the balance transition once. |
| Resolved | The Rental detail offered editing and cancellation on retired invoice types, and its draft edit could bypass the lifecycle restriction. | Enforce the Invoice module's read-only rule in the draft edit guard and reflect it in the Rental detail actions. |
| Resolved | A legacy source reference could associate a document with a second agreement for the same party despite specific source evidence. The allocations section could display a separate, unchecked invoice reference. | Give direct billing-cycle and typed sources priority. Require an unambiguous legacy agreement reference and use the scoped linked-document record for expense allocation navigation. Scope adjustment listing and attachment to the selected agreement side. |
| Resolved | Rental document detail and the statement included individual payment evidence for users who could view Rental but lacked Payment access. | Apply Payment entitlement and view permission to receipt and disbursement detail. Keep the recorded aggregate settlement figures available to Rental viewers. |
| Verification gap | Live tenant records, installed historical data, and production role configurations require access to their deployment. | The audit uses disposable SQLite and MariaDB databases and a synthetic authenticated browser workspace. No correction modifies previously posted financial evidence. |

The change uses the current schema. An adjustment historically rebilled under the old behavior requires review against its posted financial records before any governed correction.
