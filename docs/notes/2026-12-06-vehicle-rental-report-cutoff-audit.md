# Vehicle Rental report cutoff and export audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The audit started at `c070e63da` and traced the specialized reports, the shared Rental registers, the dashboard, and the customer and owner billing statements. It used the active routes and permissions, model and migration definitions, documented business dates, and populated local fixtures.

| Status | Area | Finding and correction |
| --- | --- | --- |
| Resolved | Owner statements and settlement activity | A voucher's reversal date could be used for an independently posted allocation. Both reports now check the allocation's scoped Finance journal and reserve the voucher fallback for legacy allocations posted with that voucher. Missing, invalid, or conflicting dates mark the affected figures as incomplete. |
| Resolved | Owner statement rollforward | An allocation could disappear if its business date preceded the bill's recorded posting date. The report now records each movement on its own business date. An unverified allocation reversal affects the opening balance only when the original allocation could affect that opening. |
| Resolved | Owner statement detail | Header adjustments were included in the document total but omitted from its detail. Owner and vehicle statements now show the recorded adjustment and its signed effect. The settlements summary shows the net allocations by currency or the reason those totals require reconciliation. |
| Resolved | Lessee Outstanding | The current balance could include settlements, rental credit postings, or reversals after the selected cutoff when the report date was today. When dated evidence indicates future activity, the report reconstructs the cutoff balance from business dates. |
| Resolved | Vehicle Profitability | An in-scope bill could fall out of every total when its recorded vehicle was assigned to a different branch. Its value now appears in unattributed amounts in the unfiltered report. |
| Resolved | Reconciliation | A stale or out-of-range page could produce an empty result with matching records elsewhere. The response now returns the last available page. |
| Resolved | Dashboard | The fallback for charts without odometer readings omitted garage distance and displayed an unknown distance as zero. It now uses the same recorded physical-distance calculation as Fleet Utilization. |
| Resolved | Screen and exports | Binary exports could hide structured validation messages. The export client now preserves the server's response and the financial form shows the date error at the affected input. Financial screens and printouts show when the report was generated. |
| Resolved | Portrait statements | The server PDF could clip the closing balance and balance status at the right edge. Portrait tables now keep the page width and wrap long headers and values. |

## Evidence still required

Historical rows with insufficient source evidence require the original documents. Production data, high-volume output, and physical printer output were outside the local verification environment. No historical transaction records were amended by these report changes.
