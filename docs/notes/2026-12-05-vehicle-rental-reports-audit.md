# Vehicle Rental Reports audit findings

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope

The review started at `4c2ce4e6b` and traced the nine specialized Rental reports from the report hub through their authorized routes, scoped model queries, calculations, screens, and exports. It also checked the dashboard, the seven Rental reports in the shared Reporting catalogue, billing-statement output, and the invoice, allocation, and ledger records behind the financial reports.

| Status | Report | Finding and disposition |
| --- | --- | --- |
| Resolved | Owner Disbursements | The report attributed a cumulative top-up to its replacement date and dropped the superseded amount from its original period. It now shows signed allocation and reversal activity by the recorded business date. Owner totals require consistent vehicle evidence within the group before naming one vehicle. |
| Resolved | Lessee Outstanding | Automatic rental credits made historical aging fail and invoice-time adjustments could trigger the same rejection. Automatically applied credits now take effect on the posting plan date. Invoice-time adjustments are already in the recorded total. The report calculates the remaining amount with decimal arithmetic and retains debit notes as debit notes. |
| Resolved | Rental Revenue and Vehicle Profitability | Withholding reduced reported customer revenue even though it is a settlement adjustment. Revenue and owner costs use the amounts before withholding and excluding tax. The revenue report exposes the recorded deductions, tax, withholding, and document total. Profitability now loads finalized charts through the same relation constraint used to select them. |
| Resolved | Financial reports | Normal currency display precision hid significant recorded digits, including small open balances and settlement adjustments. The report tables and exports retain those digits. Calculated per-kilometre rates still use the currency precision. |
| Resolved | Rental Document Reconciliation | A balanced journal header could hide misdated entries, mismatched currency or exchange rates, extra lines, or ledger conversion discrepancies. The report now checks these against the recorded invoice posting plan and Finance evidence. |
| Resolved | Rental Incident and Damage Risk | A populated report called missing enum methods, and the filter offered unsupported values. The API now returns supported labels and status keys. The screen and exports show the recorded evidence and review outcome without implying a liability decision or settlement. |
| Resolved | Fleet Utilization and dashboard | The report omitted readings before the selected period and rounded away fractional distance. The dashboard denominator excluded vehicles as soon as handover marked them as rented. The report uses the latest recorded reading up to the cutoff, and the dashboard counts supplied vehicles in its operational fleet statuses. |
| Resolved | Revenue Licence Expiry | An explicitly expired document could take precedence over an effective active licence. The report prioritizes an eligible active document and distinguishes missing evidence from documents with no eligible licence. The screen and export both show the licence number, ownership, and days remaining. |
| Resolved | Running Chart Sheet | The matrix rounded odometers and distances to whole kilometres, used zero odometers for idle days, and could label multiple owners with the first owner's name. The company-fleet PDF filename also contained a slash. The report preserves recorded readings, scopes the owner sheet to one owner, and uses an export-safe filename. |
| Resolved | Report screens and print | Tabs could submit edited filters before Generate, Running Chart allowed exporting with unapplied edits, and preview windows could immediately open the operating system print dialog. Report tabs use applied filters, exports use generated results, and previews provide an explicit print action. Printed reports preserve A4 margins, the owner breakdown fits the page width, and the 31-day chart leaves room for its signature block. |
| Decision required | Legacy settlement evidence | Later credit allocations without a recorded business date and allocations with missing reversal evidence require a business date from their source records. Historical reports report the coverage gap instead of assigning a date from a recording timestamp. |
| Decision required | Commercial attribution | Shipping an incident liability report, statutory profitability with allocated overhead, or a financial split across multiple vehicles requires governed business rules and source evidence. Current reports preserve the existing factual scope and expose amounts without a unique vehicle. |

The [change record](../changes/2026-12-05-vehicle-rental-reports-end-to-end.md) contains the verification results and file inventory.
