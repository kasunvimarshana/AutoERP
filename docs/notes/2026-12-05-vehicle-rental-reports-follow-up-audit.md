# Vehicle Rental Reports follow-up audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The review started at `72136b861` and rechecked the nine reports in the Rental workspace, the seven Rental registers in the shared Reporting catalogue, the Rental dashboard, and billing statements. The [earlier audit](2026-12-05-vehicle-rental-reports-audit.md) records the corrections already present at this revision.

| Status | Area | Finding and result |
| --- | --- | --- |
| Resolved | Lessee Outstanding | Original invoices could enter historical aging before the posting plan's business date. The as-of cutoff now applies to the recorded posting date as well as the invoice date. Legacy posted invoices without a plan retain their invoice-date treatment. |
| Resolved | Rental Revenue, Owner Disbursements, and Vehicle Profitability | Report calculations treated tax adjustments as ordinary deductions and could count withholding as tax or ignore its recorded direction. Reports now use Invoice's tax presentation and signed withholding calculation. Invoice listings use the recorded document title. Expense groups retain the expense's currency snapshot. Per-kilometre rates round with a guard digit at the currency's precision. |
| Resolved | Rental Document Reconciliation | Payment and journal amount checks could pass when credit allocations or journal and ledger source identities differed. The report now compares those records and checks the posting plan state. |
| Resolved | Fleet Utilization and dashboard | Fleet Utilization could omit mileage from vehicles archived during a period and drop the driver when the latest completed chart was before the start date. It preserves earlier period activity, uses the latest recorded driver for an assignment in custody at the cutoff, and displays the cutoff on screen. The dashboard prefers the assignment's recorded vehicle label. |
| Resolved | Mileage | Reports truncated recorded six-decimal mileage to three decimal places. Fleet distance uses physical odometer movement first and uses recorded distance components if either reading is absent. Profitability retains its commercial-distance basis with an odometer fallback. Running Charts and billing statement output display the significant digits. |
| Resolved | Running Chart Sheet | Current master names could replace agreement snapshots. An owner sheet could be requested from a company-supplied customer assignment. Deep links guessed the agreement kind in a separate request. The sheet now uses snapshot names, validates owner scope, and returns the authoritative agreement selection for the screen. A zero allowance is distinct from missing terms, and the mileage comparison identifies distance above the recorded allowance. |
| Resolved | Reports and print | Preview links on Fleet Utilization, Rental Incident, and Running Chart exports requested HTML again. The expiry, aging, and billing statement print previews lacked a visible print action. The previews now provide working print controls, and the authenticated report screens provide PDF downloads. The revised owner sheet fits its 31 days, recorded garage distance, overtime totals, and signature block on one A4 landscape page for the rendered fixture. |
| Resolved | Billing statements | Standalone customer and owner documents inherited billing-cycle strategy and stage labels. The templates now show their actual document types, supply or issue dates, and receivable or payable headings. The timestamp uses the workspace time zone, and the export omits a hardcoded page count. Amounts retain significant digits. |
| Decision required | Historical source data | Older payment or credit activity without a business date still requires source records to reconcile. The reports do not infer transaction dates from recording timestamps. |
| Decision required | Commercial attribution | Amounts lacking unique vehicle evidence remain visible as unattributed. Incident liability and statutory profitability require separately governed settlement and cost rules. |

Production records and physical printer output were outside this local audit. See the [change record](../changes/2026-12-05-vehicle-rental-report-follow-up.md) for test and rendering evidence.
