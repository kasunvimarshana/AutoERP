# Sequence CRUD follow-up

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

This follow-up reviewed the seven authenticated Sequence routes on top of the [previous numbering audit](2026-12-05-sequence-audit-and-remediation.md). It traced the frontend permission catalogue, API validation, tenant and organization scope, Eloquent model writes, and database constraints. The frontend currently exposes Sequence permissions through the tenant permission catalogue. Sequence definitions are managed through the API.

| Status | Finding and resolution |
| --- | --- |
| Resolved | Create dropped `at_date` before it reached period resolution. Create, update, preview, and generation now accept the same date format. Draft period transitions resolve a valid bucket while retaining a compatible historical bucket. Advanced counters retain their scope. |
| Resolved | Create applied configured affixes even when a caller explicitly cleared them. Omitted affixes still use defaults. Create responses now include the same fields as the corresponding reads. |
| Resolved | Laravel's non-strict integer rule admitted booleans and integral floats. Sequence validates numeric inputs before casting them, retains integer strings, and rejects conflicting version fields. Boolean scope filters with malformed values now return field-level validation errors. |
| Resolved | Update and delete performed an additional nonlocking read after locking the scoped row. Both now validate and mutate the same model instance under the lock, so an earlier transaction snapshot cannot supply stale attributes to the write. |
| Resolved | A blank idempotency header silently disabled replay protection. The header remains optional, and a supplied key must be nonempty. |
| Verification gap | Installed tenant data and external API consumers were unavailable for rollout validation. |

## Changed files

| Files | Change |
| --- | --- |
| `app/Modules/Core/Http/Requests/QueryRequest.php` | Normalize valid boolean query values for GET and HEAD and leave malformed values for validation. |
| `Sequence/Http/Requests/{SequenceScope,UpsertSequence,DeleteSequence,ListSequence,PreviewSequenceNumber,GenerateSequenceNumber}Request.php` | Validate dates, positive integers, versions, and the idempotency header. |
| `Sequence/Http/Resources/SequenceResource.php` | Return consistent fields on create and read. |
| `Sequence/Models/SequenceModel.php`, `Sequence/Repositories/{EloquentSequenceRepository,SequenceRepositoryInterface}.php` | Reuse the tenant and organization predicates for Sequence reads and writes. |
| `Sequence/Services/Contracts/SequenceDomainServiceInterface.php`, `Sequence/Services/Rules/SequenceDomainService.php` | Share period matching and distinguish omitted from explicitly cleared affixes. |
| `Sequence/Services/Sequences/{UpdateSequenceService,DeleteSequenceService}.php` | Apply mutations to the locked, version-checked model and preserve model guards. |
| `Sequence/README.md` | Document period selection, clearable affixes, version aliases, and retry keys. |
| `tests/Feature/Sequence/SequenceTenantIsolationTest.php` | Exercise the authenticated API across date selection, period transitions, validation, pagination, archived scope conflicts, permission enforcement, and retry keys. |

Paths starting with `Sequence/` are relative to `app/Modules/`.

## Verification

| Check | Observed result |
| --- | --- |
| SQLite baseline for Sequence and schema | 18 tests and 160 assertions passed. Five newly added regression tests reproduced failures in the baseline. |
| Final SQLite focused run using `php vendor/bin/phpunit --do-not-cache-result --filter 'Sequence\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | 25 tests and 272 assertions passed. |
| Full SQLite run using `php vendor/bin/phpunit --do-not-cache-result --stop-on-failure --stop-on-error` | 1,702 tests and 17,615 assertions passed. |
| Full MariaDB run using `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result --stop-on-failure --stop-on-error` | 1,702 tests and 17,615 assertions passed. |
| MariaDB two-connection probe | At repeatable read, update rejected a stale version and preserved a peer's newer fields. Delete removed a draft committed by the peer after the original snapshot. |
| `npm test` | 189 test files and 833 tests passed. |
| `npm run typecheck`, `npm run lint`, and `npm run build` | Passed. |
| `php vendor/bin/pint --test` with a disposable cache file, `git diff --check`, and Markdown lint for the changed documents | Passed. Repository-wide Markdown lint reported 3,713 existing issues in unrelated files. |
| `php artisan route:list --path=api/v1/sequence --except-vendor` | Seven routes registered. |

The first MariaDB attempt hit an InnoDB disk-space error during migration setup. The checks continued on a separate disposable MariaDB 10.4.32 instance.

## Maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
