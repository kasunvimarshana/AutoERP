# Vehicle Rental Reports audit and licence expiry findings

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The audit started at `96b2740f0`. It followed the nine Rental report screens, request boundaries, scoped source queries, calculations, and export templates. It also checked the related dashboard, billing statements, and seven Rental registers in the shared Reporting catalogue. The previous [report audit](2026-12-05-vehicle-rental-reports-follow-up-audit.md) records the defects already fixed at that revision.

| Status | Area | Finding and disposition |
| --- | --- | --- |
| Resolved | Licence source selection | The query discarded licences with no expiry and discarded pending, revoked, and future-issued evidence before classification. A single generic missing label hid the corrective action. The report now preserves evidence, shows the reason for review, and distinguishes legacy metadata from structured records. |
| Resolved | Licence scope | A shared vehicle could load a licence document scoped to a different organization unit. Licence evidence now follows the selected workspace and shared-record scope. The prior screen also depended on a separate Vehicle lookup that could fail for a Rental report viewer. Vehicle and licence search now runs through the report itself. |
| Resolved | Licence filters and totals | The screen had only a fixed warning window, date range, and limited filters. The report now supports the warning window, evidence, vehicle lifecycle, ownership, search, and date filters with common validation. Summaries cover the entire filtered set and exports include all matching rows. |
| Resolved | Licence screen and exports | The screen and PDF used different status wording and hid the effective report date when a date filter was selected. A populated Chrome print also put the footer on a page of its own. The screen and exports now share the date format, status and day labels, applied filters, workspace date, and warning window. The landscape print puts generation details in the report header. |
| Resolved | Lessee Outstanding | The report date used the workspace while the generated timestamp used the server timezone. Both now come from the same workspace clock. |
| Decision required | Historical source evidence | Legacy payment and credit entries lacking a recorded business date still require source records. The audit found no basis for assigning those dates automatically. |

See the [report design and acceptance criteria](../vehicle-rental/revenue-licence-expiry.md) and the [implementation and verification record](../changes/2026-12-05-vehicle-rental-licence-expiry.md).
