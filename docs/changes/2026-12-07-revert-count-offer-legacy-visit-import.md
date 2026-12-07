# Revert Count Offer old visit import

- **Author:** Kasun Vimarshana
- **Email:** <kasunvmail@gmail.com>
- **Phone:** +94713525253

## Context and objective

The uncommitted Count Offer old visit import feature was removed at the user's request. The existing Count Offer assignment, qualification, and reward workflows remain at their committed baseline. The 80mm invoice printing changes made afterward remain in place.

## Changes

Restored the Promotion controller, routes, runtime service, API client, job offer strip, and their frontend and Vehicle Service tests to the committed versions. Removed the untracked old visit import service, its four supporting Promotion models, and its untracked creation migration. The earlier change record remains as append-only history.

## Verification

The old visit import migration was `Pending` in the local database before removal. No database migration, data change, or schema rollback was performed. The separate 80mm invoice print files were not changed by this revert.

- `php artisan test --compact --filter 'test_count_offer_uses_matching_posted_paid_units_and_restores_a_reversed_reward|test_count_card_completes_after_one_free_use_and_can_be_assigned_again_from_zero'`: 2 passed, 24 assertions.
- `npx.cmd vitest run resources/js/modules/promotion/components/PromotionJobStrip.test.tsx`: 10 passed.
- `git diff --check`: passed. No old visit import code references remain in `app` or `resources/js`.

## Author and maintainer

- Lead Architect & Developer: Kasun Vimarshana
- Email: <kasunvmail@gmail.com>
- Phone: +94713525253
- Repository: <https://github.com/kasunvimarshana/AutoERP>
