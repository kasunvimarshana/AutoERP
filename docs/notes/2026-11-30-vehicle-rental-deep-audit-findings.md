# Vehicle Rental deep audit findings

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The audit started on `2b7505257`. It reviewed the project wiring and shared tenancy, authorization, exception handling, and migration rules, then traced the Vehicle Rental API and React workspaces. The Rental review covered agreements and successors, reservations, vehicle assignment and replacement, Running Charts, incidents and evidence, expenses, billing cycles and owner settlements, payments and deposits, vehicle finance, and reports. It followed the shared Invoice, Payment, Finance, HR, Vehicle, Sequence, and Reporting services where the Rental module uses them.

## Resolved

- Agreement payment allocation, reversal, and refunds now bind the payment to the selected agreement and party. Allocation and reversal submit the version shown on screen and return a conflict for a stale write. Customer and Owner direct payment lists match the party and Rental source type even when agreement IDs overlap.
- Party receipts check a supplied agreement against the selected party and version. They attribute allocations using the Invoice sources and scoped Rental billing records. Invoice approval or posting errors abort the payment transaction.
- Vehicle replacement reuses the custody transition and lock order. It persists the requested end time and notes, keeps unrecorded odometers empty, and records the actual handover time in the audit history. Reassignment history is organization-scoped, paginated, and limits employee and user fields.
- Running Chart reports and exports distinguish Customer and Owner agreement IDs. Selected dispatches must belong to that agreement. An Owner report uses the dispatch relationship, and toll totals use decimal arithmetic and include dated tolls on days without charts.
- Report deep links use the report permission, and Dashboard shortcuts check destination permissions. Billing-cycle filters and decimal exchange rates are validated before use. Agreement and billing-cycle sequences check references through tenant-scoped models.

## Decision required

- The prior audit records unresolved accounting decisions for finance installment posting roles, legacy installment bills, partial owner deductions, statutory withholding, and mixed-currency reporting. Those changes require approved accounting rules and reconciliation of existing records. [Prior audit findings](2026-11-30-vehicle-rental-audit.md)

## Verification gaps

- The verification uses automated Laravel HTTP and React tests. Staging browser acceptance, physical printing, concurrent operator contention, populated-database upgrade rehearsal, backups, and restore validation require the corresponding environments and data.
- The project-wide work covers shared architecture and automated regression gates. Per-file source review was concentrated on Vehicle Rental and its integration points.

[Change record and verification](../changes/2026-11-30-vehicle-rental-deep-audit-remediation.md)
