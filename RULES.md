# AutoERP Agent Core Axioms & Engineering Rules

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

`AGENTS.md` at the repository root is the source for these rules. Keep `RULES.md`, `docs/AGENTS.md`, and `docs/RULES.md` identical to it. Use `DURABLE_RULES.md` and the `autoerp-engineering` skill for supporting procedures. Paths in this document are relative to the repository root.

## 1. Understand the task, then verify the change

- Read recent records in `docs/changes/` before starting. Trace the entry point, owning module, existing data, and tests. Check the model and its migrations before changing persistence behavior.
- Ask for clarification when a missing business rule or deployment fact would affect correctness or data integrity.
- Make the smallest change that solves the requested problem. Run the relevant tests and quality gates and report the results and any remaining verification gaps.

## 2. Fix the root cause

- Correct the behavior in the layer that owns it. Preserve caller contracts and existing data unless the task explicitly changes them.
- Remove a legacy workaround only after tracing its callers and confirming how the replacement preserves the required behavior and data.

## 3. Keep the design simple

- Reuse existing models, relationships, scopes, services, and contracts when their semantics fit. Add abstractions for concrete responsibilities or demonstrated reuse.
- Remove unused code introduced by the change. Keep speculative features and unrelated refactors outside the task.

## 4. Respect module ownership

- Find backend code in `app/Modules/<ModuleName>/` and frontend code in `resources/js/modules/<module-name>/`. Follow `bootstrap/providers.php` and module routes to find the active entry points.
- Keep persistence and business rules with the owning module. Use its established service or contract across module boundaries. Use relationships for navigation and retrieval without duplicating the related module's write rules or tables.

## 5. Keep the backend authoritative

- Enforce validation, authorization, state transitions, calculations, and data integrity on the backend. Use Form Requests or equivalent boundary validation. Use frontend validation for immediate user feedback.
- Use the shared `DecimalMath` service for financial arithmetic and the applicable currency precision for rounding. Reuse shared business rules and configuration.

## 6. Require atomic writes and preserve transaction history

- Wrap multi-step writes in `DB::transaction()` on the connection used by the participating models. Include the state change, dependent writes, and required audit or revision rows in the same transaction. Use `DB::connection(...)->transaction()` when the models use a named connection. Keep the transaction short, allow failures to trigger rollback, and dispatch external side effects after commit. Keep retried operations safe to repeat.
- Require the caller's expected version for updates and deletes of versioned records. Use `expected_version` for new API contracts and respect existing field names on existing endpoints. Compare it with `row_version` under a scoped `lockForUpdate()` inside the transaction before a model write, or include it in the write predicate and check the affected row count for a conflict. Advance the version atomically on successful updates and record any required revision in the same transaction.
- Preserve the original values of posted, approved, and finalized transactions. Use governed lifecycle operations and append linked audit records for adjustments, cancellations, and reversals. Only drafts may be deleted or changed through ordinary update workflows. Keep model lifecycle guards, typically `booted()` hooks that throw `LogicException` on illegal writes, and use write paths that execute them.
- Treat recording timestamps such as `created_at`, `posted_at`, and `deleted_at` as server-owned audit facts. Use civil business dates such as `invoice_date`, `movement_date`, and `payment_date` for period checks, tax, valuation, point-in-time aging, revision lookups, and ledger ordering.
- Allow backdated creation only within an open period where applicable, within the workflow's allowed date range, and after checking downstream chronological consistency. For stock issues, verify that subsequent running balances remain nonnegative. See `docs/architecture/dual-timestamp-and-backdated-crud-architecture.md`.

## 7. Use Eloquent and explicit database constraints

### Query entry points and authorization

- Start standalone application queries with the owning `Model::query()`. Start queries for an existing model's related records from its relationship method, such as `$invoice->lines()`. Continue with the builder supplied to a scope or relationship callback. Use these entry points for application services, repositories, seeders, jobs, and commands.
- Do not introduce `DB::table()`, raw SQL, or direct table queries for application records. Use Eloquent and fluent builder methods. When replacing a legacy query, verify its intended visibility, result shape, and ordering. Migrations use `Schema` and `Blueprint`. Use the `DB` facade where needed for transactions.
- Keep model global scopes in effect. Tenant-owned models use the established `TenantOwnedModel` or mandatory tenant-scoping concern. Establish the trusted `TenantExecutionContext` before executing queries, including in jobs and commands. Tenant-owned queries fail closed outside a trusted context. Use `runAsControlPlane()` for authorized platform work and `runForTenant()` for each tenant-specific operation. Apply organization-unit and policy restrictions separately where required. A caller-supplied `tenant_id` is a filter, never authorization.
- Soft-deleted rows are excluded by default on models using `SoftDeletes`. Use `withTrashed()` or `onlyTrashed()` only when the authorized workflow requires it, such as a historical lookup. Preserve frozen document snapshots. Casts and accessors apply when using model attributes, so verify the returned types when using scalar results, aggregate aliases, or unhydrated rows.

### Relationships, filters, and aggregates

- Define typed relationships on the owning models using the schema's keys and cardinality, such as `BelongsTo`, `HasMany`, or `BelongsToMany`. Reuse those relationships in place of manual joins for related records. Use `whereRelation()` for simple predicates and `whereHas()` for complex constraints. Use `withWhereHas()` when the same predicate should filter parents and constrain the loaded children.
- Prevent N+1 queries by eager loading the relationships consumed by lists, resources, accessors, and exports with `with()`. Use `loadMissing()` on an already retrieved collection if needed. Use already loaded relationship data in per-row loops, including during resource serialization. AutoERP enables Laravel's lazy-loading guard outside production.
- Use `withCount()`, `withSum()`, or `withExists()` for per-parent aggregates. Apply them after a custom `select()`. Preserve tenant and organization-unit filters, business dates, status rules, decimal precision, and the expected meaning of a missing aggregate. For reports whose rows represent actual groups or combinations of datasets, use fluent grouping or model-backed subqueries and verify the result shape and scope.
- Put repeated model predicates in typed local scopes. Follow the owning model's convention, such as `scopeForTenant()` or `scopeForContext()`. Use `when()` for optional filters. Test field presence explicitly when `0`, `false`, or `null` has meaning. Group `orWhere()` predicates so they cannot escape tenant, organization, or status constraints.

### Large reads

- Paginate list endpoints. On large or performance-sensitive reads, select only the columns the consumer needs. Keep the primary and relationship matching keys on both sides and any columns used by accessors, resource serialization, or batch traversal.
- Use `chunk()` or `lazy()` with deterministic ordering for large traversals. Use `chunkById()` or `lazyById()` with a stable unique key when writes may change which rows match during traversal. Select the traversal key and leave it unchanged. Group custom alternatives before ID-based batching adds its cursor predicate.
- Use `toBase()` only for a read-only result that requires no model hydration. Apply model constraints before converting, within the intended tenant context. The conversion applies registered global scopes to the SQL and returns a base builder. Rows returned by its `get()` or `first()` have no model casts, accessors, or eager-loaded relationships. Use scalar operations such as `exists()` and `count()` directly on the Eloquent builder. Never use it to bypass lifecycle or soft-delete behavior on writes.

### Bulk writes

- Use scoped Eloquent builder `update()` for permitted set-based updates. Include ownership and required version or state predicates. Bulk updates and upserts bypass per-model casts and mutators for payload fields, mass-assignment protection, model events, and lifecycle hooks. Build validated, database-ready payloads explicitly. Use model-instance writes with events enabled for records that depend on these protections, including governed financial, operational, and audit records.
- Use Eloquent `upsert()` only when inserting and updating on conflict are both valid. Back the conflict identity with a primary or unique index. Supply trusted tenant identifiers in each tenant-owned row, use tenant-qualified conflict keys, and list the mutable update columns explicitly. MySQL and MariaDB detect conflicts using the table's actual primary and unique indexes. Neither tenant predicates nor soft-delete predicates restrict which existing row an upsert updates. Check every relevant unique index and account for deleted rows. Leave tenant ownership and original recording timestamps out of the update column list. Use a scoped model workflow when version, state, or deletion checks are required.

### Schema and verification

- Use portable Schema Builder APIs and the current one-table-per-file creation baseline. Define columns, named indexes, and constraints explicitly. Keep migrations free of runtime branches, generated schema names, loops, and data writes. Use same-tenant foreign keys where required and `restrictOnDelete()` for retained history. Review the owning migrations and avoid redundant indexes and foreign keys.
- Keep shared or deployed migration history immutable. A fresh baseline edit cannot update an installed database. Fold changes into an unshared creation migration only when safe for every target environment. If an existing installation needs an upgrade, reconcile the forward migration and rollback plan with the repository's baseline policy before editing the schema.
- Verify changed queries against the owning module's behavior, including tenant visibility, soft deletes, eager-loading query counts, and concurrency guards where relevant. For schema, locking, or engine-sensitive queries, run focused SQLite tests and the MySQL/MariaDB profile on a disposable database. See `phpunit.xml`, `phpunit.mysql.xml`, and the testing section in `README.md`.

[Laravel 12 Eloquent](https://laravel.com/docs/12.x/eloquent) · [Relationships](https://laravel.com/docs/12.x/eloquent-relationships) · [Conditional queries](https://laravel.com/docs/12.x/queries#conditional-clauses) · [Builder API](https://api.laravel.com/docs/12.x/Illuminate/Database/Eloquent/Builder.html) · [Transactions](https://laravel.com/docs/12.x/database#database-transactions) · [Migrations](https://laravel.com/docs/12.x/migrations)

## 8. Organize code around responsibilities

- Split files at clear feature or responsibility boundaries when it improves readability. Keep related behavior together and avoid arbitrary fragmentation.

## 9. Name business values and configure environment values

- Use backed PHP enums or TypeScript enums for predefined option sets and named constants for shared fixed values. Use configuration or environment variables for values that change by deployment.

## 10. Keep workflows clear

- Keep primary forms and actions focused on essential fields. Put history, audit trails, reports, and advanced options in secondary views or expandable sections.
- Show human-readable codes, names, and statuses in place of internal keys. Use controlled relationship selectors such as `LookupSelect`. Provide structured related data to the frontend and show actionable validation feedback.

## 11. Protect data and handle errors explicitly

- Enforce authentication, authorization, and input validation at the applicable boundary. Keep secrets out of code, logs, and change records.
- Follow the owning module's error conventions. Surface validation failures and write conflicts with clear responses. Propagate unexpected failures so the caller can handle them and transactions can roll back.

## 12. Keep shared project memory append-only

- Record the reason for the change, affected files, and actual verification results in a new `docs/changes/YYYY-MM-DD-<topic>.md` entry. Preserve existing records.

## Author & Maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** [kasunvmail@gmail.com](mailto:kasunvmail@gmail.com)
- **Phone** [+94713525253](tel:+94713525253)
