# Vehicle Rental Reports audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The review started at `e9fa190b5` and covered the nine specialized Rental reports, the seven shared Rental registers, the dashboard, and customer and owner billing statements. The [previous audit](2026-12-05-vehicle-rental-reports-follow-up-audit.md) records corrections already present at that revision.

| Area | Finding and correction |
| --- | --- |
| Fleet Utilization | Parallel customer and owner charts could count the same physical movement twice when their timestamps differed. Overlapping chart windows now combine recorded odometer ranges and count each part of that movement once. Recorded distance components cover chart windows without overlapping odometer evidence. |
| Vehicle Profitability | Commercial distance on parallel owner and customer charts could inflate aggregate mileage and reduce revenue and cost per kilometre. The calculation follows the existing customer and combined chart precedence across overlaps and keeps separate owner trips. |
| Owner Disbursements | A reversed allocation with no business date could block the bill summary, bill breakdown, and withholding report. These views return independently verified bill evidence and flag incomplete settlement coverage in the response. Settlement activity still requires a recorded reversal date. |
| Lessee Outstanding | Cancelled or void drafts and zero-value reversals could fail historical coverage checks even though they contributed no receivables. Historical coverage now checks invoices that could produce a receivable. |
| Aging date and exports | An initial browser request could send a date ahead of the workspace's business date and fail validation. The screen now takes its initial cutoff and date limits from the report response. Exports use the cutoff shown on screen. |
| Historical payment reversals | Older allocations recorded in the original payment journal had no separate allocation reversal. Historical aging now uses the recorded whole-payment reversal date for those allocations. The Payment workflow also records the authoritative reversal date on each allocation it reverses. |
| Document attribution | Invoice listings and reconciliation could display source evidence from another branch. Standalone documents with conflicting agreement evidence could inherit the first agreement reference. Reports now use sources from the active branch and preserve ambiguities. Historical billing items retain archived vehicle links, and owner bills use the registration recorded in the agreement. |
| Reconciliation | A reversal journal could be treated as an original posting. A mismatched balance record principal could escape detection when the stored remaining amount agreed with the document. Reconciliation checks both discrepancies and displays its scope and counts on screen and in exports. |
| Running Chart Sheet | Cancelled assignments could make an owner sheet appear ambiguous, and a replacement-only period could carry the original vehicle in the heading. The report resolves the eligible assignments, displays the charted vehicle when the period identifies one, and includes both dispatch notes and driver observations. The screen follows assignment changes within the report route and allows correction of invalid dates on a linked report. |

## Evidence still required

Older settlements with missing business dates require source records. Ambiguous invoices require documentary support before amounts can be assigned to an agreement or vehicle. Commercial distance for an owner chart that overlaps customer or combined evidence cannot be split by time from the recorded total. The reports use the customer or combined distance in that overlap and preserve the original chart records. Production data and physical printer output require verification in their respective environments.
