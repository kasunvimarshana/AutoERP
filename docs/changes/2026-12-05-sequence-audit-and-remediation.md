# Sequence audit and remediation

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

The audit traced Sequence through the authenticated API, permission catalogue, period and formatting rules, seeders, persistence, and document owners. The [audit findings](../notes/2026-12-05-sequence-audit.md) record the defects and verification boundaries.

Invoice, Payment, Payment Reversal, Finance journal, and Expense numbers had tenant-wide uniqueness constraints backed by branch-local counters. The application now allocates from a tenant-wide counter with the highest relevant legacy branch value as a floor. Existing branch definitions still supply their formats. The owner checks for occupied references, including retained records where applicable. Existing branch definitions and document references are preserved in place.

The administrative API defaults to the authenticated unit and accepts an explicit tenant-wide selection. Updates and deletes require the caller's version. Prefixes and suffixes remain editable, while advanced counters cannot be rewound or moved. The generation endpoint accepts an optional idempotency key for safe HTTP replay.

## Changed files

Paths in grouped entries are relative to the directory shown.

| Directory | Files | Change |
| --- | --- | --- |
| `app/Modules/Core` | `Contracts/TransactionManagerInterface.php`, `Support/LaravelTransactionManager.php` | Expose transaction retry attempts to the Sequence services. |
| `app/Modules/Sequence` | `Database/Seeders/SequenceSeeder.php`, `Models/SequenceModel.php`, `Providers/SequenceServiceProvider.php` | Preserve seed state, govern model writes, and wire repository dependencies. |
| `app/Modules/Sequence/Http` | `Controllers/SequenceController.php`, `Requests/DeleteSequenceRequest.php`, `Requests/GenerateSequenceNumberRequest.php`, `Requests/ListSequenceRequest.php`, `Requests/PreviewSequenceNumberRequest.php`, `Requests/SequenceScopeRequest.php`, `Requests/UpsertSequenceRequest.php` | Apply trusted scope selection, version checks, validation, HTTP statuses, and retry keys. |
| `app/Modules/Sequence/Repositories` | `EloquentSequenceRepository.php`, `SequenceRepositoryInterface.php` | Lock authoritative rows, preserve archived scopes, recover unique races, page deterministically, and calculate the branch high-water mark. |
| `app/Modules/Sequence/Services` | `Contracts/SequenceDomainServiceInterface.php`, `Rules/SequenceDomainService.php`, `Sequences/CreateSequenceService.php`, `Sequences/DeleteSequenceService.php`, `Sequences/GenerateSequenceNumberService.php`, `Sequences/GetSequenceService.php`, `Sequences/ListSequencesService.php`, `Sequences/PreviewSequenceNumberService.php`, `Sequences/SequenceAllocationConflict.php`, `Sequences/UpdateSequenceService.php` | Unify civil period resolution and formatting, reserve built-in tokens, handle exhaustion and contention, and make versioned writes atomic. |
| `app/Modules/Customer` | `Database/Seeders/CustomerSeeder.php`, `Services/CustomerNumberService.php` | Preserve live counter configuration and reserve the seeded customer reference. Recover from occupied references safely. |
| `app/Modules/Supplier`, `app/Modules/Vehicle` | `Services/SupplierNumberService.php`, `Services/VehicleNumberService.php` | Retain default-series drift recovery and handle occupied custom formats and exhausted values. |
| `app/Modules/Invoice`, `app/Modules/Payment`, `app/Modules/Finance`, `app/Modules/Expense` | `Services/InvoiceNumberService.php`, `Services/PaymentNumberService.php`, `Services/PaymentReversalNumberService.php`, `Services/JournalNumberService.php`, `Services/ExpenseNumberService.php` | Allocate tenant-wide within each document family and keep existing branch formatting and history. |
| `app/Modules/Purchase/Services` | `PurchaseNumberService.php`, `PurchaseOrderWriteService.php`, `PurchaseDebitNoteService.php` | Check all four Purchase document types for occupied references and include allocation in the document transaction. |
| `app/Modules/VehicleRental/Services` | `AgreementNumberService.php`, `BillingCycleNumberService.php`, `RentalReservationService.php`, `RunningChartNumberService.php` | Use the owning document's availability check and the workspace civil date for omitted dates. |
| `tests` | `Feature/Sequence/SequenceTenantIsolationTest.php`, `Unit/Sequence/GenerateSequenceNumberServiceTest.php` | Cover isolation, scope selection, period rollover, replay, exhaustion, versions, reseeding, and cross-unit invoice allocation. |
| Documentation | `app/Modules/Sequence/README.md`, `database/schema-docs/tables.md`, `docs/architecture/dual-timestamp-and-backdated-crud-architecture.md`, `docs/notes/2026-12-05-sequence-audit.md` | Document the API, schema, period syntax, deployment review, and findings. |

## Verification

| Check | Observed result |
| --- | --- |
| SQLite baseline `php artisan test --compact` | 1,689 passed, 17,431 assertions. |
| Final SQLite `php vendor/bin/phpunit --do-not-cache-result --stop-on-failure` | 1,695 passed, 17,503 assertions. |
| MariaDB 10.4.32 `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result --stop-on-failure` | 1,695 passed, 17,503 assertions on a disposable database. |
| Focused Sequence and schema checks on SQLite and MariaDB | 18 passed, 160 assertions on each engine. |
| MariaDB contention probe with independent PHP processes | The committed holder allocated 1 and four blocked contenders allocated 2–5. When the holder rolled back, the contenders allocated 1–4. With a shared retry key, the holder and four blocked contenders all received the same allocation and version. |
| `npm test` | 189 files and 833 tests passed. |
| `npm run typecheck`, `npm run lint`, `npm run build` | Passed. |
| `php vendor/bin/pint --test`, `git diff --check` | Passed. |
| Markdown lint | Sequence documentation, schema documentation, and both audit records passed. The architecture document went from 59 findings to 57. The remaining findings predate this audit. |
| `php artisan route:list --path=api/v1/sequence --except-vendor` | Seven routes registered. |

An initial disposable MariaDB instance encountered a Windows InnoDB tablespace error and then stalled in checkpointing. A fresh disposable instance with native AIO disabled completed the checks. Installed data and external API consumers still need rollout validation, especially historical period definitions and clients that manage shared counters.

## Maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
