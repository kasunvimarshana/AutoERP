# Sequence audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope

The audit started at `c82c86f5f`. It inventoried the repository's application modules, startup providers, routing, frontend registrations, migrations, seeders, and test profiles. It followed direct Sequence calls from Customer, Supplier, Vehicle, Purchase, Invoice, Payment, Finance, Expense, and Vehicle Rental and compared their identifier formats, constraints, dates, and transaction boundaries with Sequence. The React tree contains a Sequence permission definition and no registered Sequence screen or API client. Finance and operational document screens invoke their owning backend workflows.

## Findings

| Status | Finding and correction |
| --- | --- |
| Resolved | By-ID reads and mutations were tenant-filtered but did not match the active unit. All API paths now use the selected organization scope, with an explicit tenant-wide selection for shared counters. |
| Resolved | Update and delete used stale, unlocked reads before writing. Both require a version and lock the scoped row. Advanced counters cannot be rewound, moved, or removed. |
| Resolved | Create and generation disagreed about the bucket for a missing period. Creation, preview, and allocation now resolve the same civil calendar rules and validate explicit values. A legitimate past date uses its own bucket. |
| Resolved | Preview ignored configured affix defaults, accepted caller replacements for reserved tokens, and returned a usable result for unavailable periods and exhausted numbers. Preview and allocation share validation, defaults, formatting, and conflict handling. |
| Resolved | The first-use path locked a missing row and used an insert that could suppress errors unrelated to uniqueness. It now resolves the unique-insert race, locks the authoritative row, and allows transactional concurrency retries. An optional idempotency key protects standalone allocation retries. |
| Resolved | Counter and version increments could overflow. Requests now receive a conflict before incrementing an exhausted counter. Document owners check generated lengths against their columns. |
| Resolved | Sequence and Customer seeders could reset a live sequence and its version. Seeders now create missing entries and reserve the walk-in reference without overwriting live settings. Previously archived entries retain their unique key. |
| Resolved | Invoice, Payment, Payment Reversal, Finance journal, and Expense allocated branch-local counters for tenant-unique columns. A shared counter now honours the highest legacy branch value and each existing branch's formatting. Their owners skip previously used references. |
| Resolved | Purchase could collide with existing manual or retained numbers, and purchase orders and debit notes could consume a number before a failed save. The owning services now check occupied numbers and allocate within the document transaction. |
| Resolved | Customer, Supplier, Vehicle, and Vehicle Rental had fixed collision retry limits and could fail on a run of already assigned references. Their numbering paths now use an owner-supplied availability check. Rental fallbacks use the workspace civil date. |
| Verification gap | Installed data was unavailable for checking malformed historical periods, downstream users of the generic allocation API, and branch-specific formatting at deployment. Synthetic tests cover valid and historical counter values. |
| Outside Sequence | Inventory uses a separate `inventory_number_sequences` table. Vehicle Service has an independent job-number service that starts from the job count. These paths do not invoke this module. The count-based Vehicle Service implementation and Inventory's direct table queries warrant separate review. |

See the [change record](../changes/2026-12-05-sequence-audit-and-remediation.md) for verification results.
