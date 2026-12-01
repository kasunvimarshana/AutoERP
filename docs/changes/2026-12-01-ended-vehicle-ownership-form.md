# Save ended vehicle ownership as non-current

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objective

Customer and supplier vehicle ownership forms defaulted to current and kept that selection when the user entered an end date. The Vehicle API rejected the contradictory request. The shared create form now disables the current checkbox and submits `is_current: false` whenever an end date is present. Clearing the end date restores the user's previous selection. The Vehicle command service continues to enforce the ownership invariant.

## Modified and created files

| File | Change |
| --- | --- |
| `resources/js/modules/party-vehicle/PartyVehicleFormPage.tsx` | Derive the current status from the end date and the user's selection. Explain how a dated relationship will be saved. |
| `resources/js/modules/party-vehicle/PartyVehicleFormPage.test.tsx` | Exercise end-date entry, removal, and submission for customer and supplier relationships. |
| `docs/changes/2026-12-01-ended-vehicle-ownership-form.md` | Record the fix and verification. |

## Verification

| Command | Result |
| --- | --- |
| `npm.cmd test -- resources/js/modules/party-vehicle/PartyVehicleFormPage.test.tsx` | Both cases reproduced the checked checkbox before the fix. Both passed after the fix. |
| `php vendor/bin/phpunit --do-not-cache-result --filter VehicleEngineTest` | All 14 tests passed with 150 assertions. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed. |
| `npm.cmd test -- --maxWorkers=4` | 810 passed and 2 failed across 187 files. The two failures were Quick Access shortcut add and edit tests. |
| `npm.cmd test -- resources/js/modules/settings/QuickAccessSettingsPage.test.tsx` | 13 passed and the same 2 failed. Both expected the shortcut dialog to close after saving. |
| `git diff --check` | Passed. |

## Author and maintainer

- **Lead Architect and Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
