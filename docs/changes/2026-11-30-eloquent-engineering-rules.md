# Eloquent engineering rules for AutoERP

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

The core rules explained schema design and transaction history but gave little guidance on day-to-day Eloquent queries. The review covered the module layout, model and migration inventory, query patterns, and architecture tests. It compared the installed framework at `laravel/framework v12.74.0` with official Laravel 12 documentation. The resulting rules cover model query entry points, tenant and soft-delete boundaries, relationship filters and eager loading, relationship counts and sums, local scopes, large reads, bulk operations, and transaction boundaries. [Laravel 12 Eloquent](https://laravel.com/docs/12.x/eloquent) · [Relationships](https://laravel.com/docs/12.x/eloquent-relationships) · [Transactions](https://laravel.com/docs/12.x/database#database-transactions)

## Repository findings

| Evidence | Guidance added |
| --- | --- |
| `TenantOwnedModel` installs `TenantScope`, which requires trusted execution context. `Invoice` uses casted attributes and intentionally includes deleted parties in historical relationships. | Start from the owning model or an existing relationship. Require trusted tenant context and apply organization-unit restrictions alongside policy checks. Use historical exceptions deliberately. [Tenant scope](../../app/Modules/Core/Database/Scopes/TenantScope.php) · [Invoice model](../../app/Modules/Invoice/Models/Invoice.php) |
| Inventory batch lookup already uses `whereHas()`, nested eager loading, and constrained stock sums. Purchase order queries use relationship sums. | Use relationship APIs for related rows and per-parent aggregates. Preserve matching keys and filter semantics when projecting columns or replacing joins. [Batch lookup](../../app/Modules/Inventory/Services/SellableBatchLookupService.php) · [Purchase orders](../../app/Modules/Purchase/Http/Controllers/PurchaseOrderController.php) |
| The vehicle service history report builds its read index from scoped current and legacy models before hydrating report details. | Keep model scopes on each branch of a report and use `toBase()` for read-only projections that do not need model casts or relationships. The guide requires fluent composition for new queries. [Vehicle service history report](../../app/Modules/Reporting/Services/VehicleServiceHistoryReportService.php) · [Laravel builder API](https://api.laravel.com/docs/12.x/Illuminate/Database/Eloquent/Builder.html#method_toBase) |
| The running chart schema references a specific vehicle assignment revision. Driver reassignment locks the assignment and writes the new version and its history in one transaction. | Keep required revision writes atomic with their source update. Keep governed records on model write paths that execute events and lifecycle hooks. [Driver reassignment](../../app/Modules/VehicleRental/Services/VehicleDriverReassignmentService.php) · [Running chart migration](../../app/Modules/VehicleRental/Database/Migrations/2026_09_08_000003_create_vehicle_rental_running_charts_table.php) |
| The migration contract enforces a create-only module baseline. Existing installations require a forward schema change to upgrade. | Preserve shared and deployed migrations. Reconcile the forward migration and rollback path with the baseline contract when an installation needs an upgrade. [Migration baseline test](../../tests/Unit/Database/ModuleMigrationBaselineTest.php) |

## Files changed

| File | Change |
| --- | --- |
| [AGENTS.md](../../AGENTS.md) | Updated the twelve engineering rules, including detailed Eloquent standards in section 7 and transaction and versioning guidance in section 6. |
| [RULES.md](../../RULES.md), [docs/AGENTS.md](../AGENTS.md), and [docs/RULES.md](../RULES.md) | Synchronized the existing copies of the root rules. |
| [Change record](2026-11-30-eloquent-engineering-rules.md) | Recorded the research and verification. |

## Verification

| Check | Observed result |
| --- | --- |
| `php vendor/bin/phpunit --filter 'TenantIsolationArchitectureTest\|TenantExecutionContextTest\|LedgerAndHistoryImmutabilityTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest\|VehicleRowVersionTest\|VehicleDriverReassignmentTest' --do-not-cache-result` | Passed on SQLite with 34 tests and 139 assertions. |
| `php vendor/bin/phpunit --filter 'InventoryBatchManagementTest\|PurchaseOrderApiTest' --do-not-cache-result` | Passed with 50 tests and 442 assertions across Inventory batch and Purchase order tests. |
| In-memory SQLite probe using the locked Eloquent builder | Five checks passed. The probe confirmed scope application and unhydrated decimal results with `toBase()`, event bypass with bulk writes, the effect of a unique conflict on a soft-deleted row, and preservation of its creation timestamp when excluded from the update columns. |
| `php vendor/bin/phpunit --do-not-cache-result` | The full SQLite suite passed with 1,648 tests and 16,287 assertions. |
| `npx --yes markdownlint-cli2 --no-globs AGENTS.md RULES.md docs/AGENTS.md docs/RULES.md docs/changes/2026-11-30-eloquent-engineering-rules.md` | Five files passed with zero issues. |
| `git diff --check` and file checks | Passed. The four rules files are byte-identical. All repository-relative links in this record resolve. |

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** [kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
