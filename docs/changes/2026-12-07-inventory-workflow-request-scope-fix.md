# Inventory workflow request scope fix

## Reason

Posting an inventory adjustment returned HTTP 500 before entering the posting service. `InventoryQueryController::scope()` accepted only lookup and release quantity requests, while adjustment posting supplies `InventoryWorkflowActionRequest`. The same scope method is used by other inventory workflow actions.

## Changes

- `app/Modules/Inventory/Http/Controllers/InventoryQueryController.php`: accept the shared `TenantScopedRequest` base class. Tenant and organization unit filters remain unchanged.
- `tests/Feature/Api/CoreModulesApiTest.php`: cover adjustment posting through the HTTP API with a workflow action request.

## Verification

- `php artisan test tests/Feature/Api/CoreModulesApiTest.php --filter=test_inventory_adjustment_posts_through_workflow_api` — passed (1 test, 3 assertions).
- `php -l` on both changed PHP files — passed.
- `vendor/bin/pint --test` on both changed PHP files — passed.
- `git diff --check` — passed.

Production deployment and a live retry of the affected draft adjustment remain to be verified separately.
