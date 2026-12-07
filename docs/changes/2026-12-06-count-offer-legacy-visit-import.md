# Count offer legacy visit import

## Context & Objectives

Existing customers may have paid visits recorded on an old card before AutoERP. A promotion manager can carry a partial old count into an already assigned standalone Count Offer. The import is recorded once per assignment with an actor, recording time, and reason. The imported count joins invoice qualification events for progress and reward calculation; future paid invoices continue the count. A completed cycle cannot receive an import, and an import must leave at least one paid visit before the reward threshold.

## Modified & Created Files Summary

| Files | Change |
| --- | --- |
| `app/Modules/Promotion/Database/Migrations/2026_12_06_000001_create_promotion_legacy_visit_imports_table.php` | New tenant-scoped, one-import-per-assignment history table. |
| `app/Modules/Promotion/Models/Promotion*.php` | Eloquent models for the assignment, offer, qualification events, and immutable legacy import. |
| `app/Modules/Promotion/Services/PromotionLegacyVisitService.php` | Version-guarded atomic import and threshold validation. |
| `app/Modules/Promotion/Services/PromotionRuntimeService.php` | Include imported visits in count progress and reward eligibility. |
| `app/Modules/Promotion/Http/Controllers/PromotionController.php`, `app/Modules/Promotion/Routes/api.php` | Manager-only import API. |
| `resources/js/modules/promotion/promotionApi.ts`, `resources/js/modules/promotion/components/PromotionJobStrip.tsx` | Import form in assigned Count Offer tile and refreshed progress. |
| `app/Modules/VehicleService/Tests/VehicleServiceEngineTest.php`, `resources/js/modules/promotion/components/PromotionJobStrip.test.tsx` | Backend integration and UI tests. |

## Verification & Quality Gate Results

- `npm run typecheck`: passed.
- `npx eslint` on changed promotion frontend files: passed.
- `npx vitest run resources/js/modules/promotion/components/PromotionJobStrip.test.tsx`: 12 passed.
- `php vendor/bin/pint --test` on changed PHP files: passed.
- `php artisan test --filter ModuleMigrationBaselineTest`: 1 passed, 3 assertions.
- `php artisan test --filter HistoricalRetentionMigrationTest`: 1 passed, 22 assertions.
- `php artisan test --filter test_old_visits_are_imported_once_and_next_paid_invoice_completes_count_offer`: 1 passed, 7 assertions.
- `git diff --check`: passed.
- MySQL migration rehearsal: not run in this local workspace.

## Author & Maintainer Signature

- Lead Architect & Developer: Kasun Vimarshana
- Email: kasunvmail@gmail.com
- Phone: +94713525253
- Repository: https://github.com/kasunvimarshana/AutoERP
