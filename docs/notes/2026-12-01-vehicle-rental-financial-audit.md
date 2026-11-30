# Vehicle Rental financial audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope and evidence

The review started at `a2c29510e`. It followed rental agreement charges, finalized Running Charts, base and usage billing, two-stage customer and owner billing, direct owner settlements, expense recoveries, and vehicle finance installment bills. It then traced draft review, Invoice and Tax posting, cash receipts and owner disbursements, deposits, allocation, credit, refunds, reversals, aging, printable documents, and the Finance journals behind those workflows.

A read-only audit against the configured local MariaDB database found one tenant, zero invoice headers, zero payment headers, and zero rental credit allocations. The audit checked the financial models under the tenant execution context and included legacy rental invoice types in the record inventory. There were no local transactions to correct. The work made no changes to stored financial records.

## Resolved findings

| Finding | Correction |
| --- | --- |
| Retrying a fully applied rental receipt could fail balance validation, re-enter allocation, or reuse a payment key even when the allocation payload changed. | The rental operation stores a payload fingerprint and completed payment identity in the same transaction as posting and allocation. An exact retry returns the recorded payment. The UI retains the request key after a failed response. |
| Agreement payment writes and lists could accept an unrelated invoice with the same party or infer the wrong agreement from similar references. | Rental queries use scoped billing-cycle links and typed source records for agreement-owned invoices. The compatibility path accepts exact references on legacy rental sources. Party-wide payment remains an explicit workflow with one currency. |
| Taking a payment could approve or post an invoice and post the payment without the matching lifecycle permissions. | Each combined action verifies the relevant Invoice and Payment permissions. Draft review links to the Invoice register. Create and allocate requests validate record versions and duplicate invoice selections. |
| A security deposit could be applied to a different agreement through the shared Payment API. The rental deposit endpoint used a different permission and accepted stale requests. | The Payment allocation policy verifies deposit ownership for every settlement entry point. The rental endpoint requires the deposit version, allocation permission, and a posted document in the deposit currency. |
| Credit notes generated through the taxed source factory posted in the same direction as charges. Tax transactions could increase tax when recording a credit. | New credit plans reverse the accounting sides. Credit tax snapshots and transactions carry negative amounts, and a credit reversal reverses that tax effect. Settlement verifies credit and charge scope, party, currency, and posted status. Existing rental drafts with charge-direction credit plans require cancellation and reissue. |
| Consolidated billing could suppress a posting or void failure. Superseding an unposted provisional invoice also created an adjustment that could re-enter a later billing cycle. | Consolidation propagates failures and rolls back payment transfers and invoice changes together. It voids an unposted provisional invoice through its lifecycle. A posted provisional invoice receives a matching posted credit. Transfers are ordered and capped by the replacement invoice balance. |
| Billing and payable registers counted draft charges and credit balances as collectible or payable, combined currencies, and displayed a fixed withholding rate. Cycle statements could show stale paid totals. | Receivable and payable summaries present posted balances and unposted charges separately by currency. Payment selection excludes credits. Cycle statements derive settlement values from current linked documents. Withholding labels reflect stored adjustments without assuming a rate. |
| Agreement quotations could ignore the requested estimate and select an overlapping saved cycle. Direct estimates included draft and reversed charts and accepted inconsistent period and deduction totals. | A saved cycle is selected explicitly. Agreement estimates use finalized charts in the selected workspace period and validate custody and deduction bounds. |
| Changing the payment view could reset tender input. Refunds lacked an exchange-rate field and method-specific details. | The payment form preserves edits when other agreements load, filters by payable status and currency, and validates amounts and civil dates. Refunds use the shared method selector rules, show the original rate as an editable starting value, and surface validation inside the dialog. |

## Reconciliation and release gaps

- **Verification gap.** Reconcile populated records in an authorized environment against invoice balances, active and reversed allocations, payment method totals, refunds, source documents, posted journal references, and the tax snapshots. The local connection held no transactions. Historical posted credit notes warrant particular attention because the original code could post them in the charge direction.
- **Decision required.** Where a posted provisional invoice already has credit allocations, or its replacement credit would differ in tax, exchange rate, or balance, consolidation stops. The source records and approved accounting treatment are required to choose the correction.
- **Decision required.** The prior audit's questions about partial owner deductions and statutory withholding still require Finance decisions. This change uses the stored or authorized withholding inputs.
- **Verification gap.** The Windows browser connection failed before opening a page. Physical print, multi-operator contention, and populated staging acceptance remain open.
