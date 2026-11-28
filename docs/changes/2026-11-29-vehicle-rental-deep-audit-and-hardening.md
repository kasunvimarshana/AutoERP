# Vehicle Rental Module Deep Audit, Concurrency, Multi-Tenant Isolation & Lifecycle Immutability Hardening

- **Date:** 2026-11-29
- **Author:** Kasun Vimarshana <kasunvmail@gmail.com>
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP

---

## 1. Context & Objectives

A comprehensive, end-to-end deep audit and architectural inspection of the `VehicleRental` module (`Modules/VehicleRental` and `resources/js/modules/vehicle-rental`) was conducted to evaluate system integrity, concurrency safety, multi-tenant boundaries, error handling, and strict adherence to the 12 Core Axioms in `AGENTS.md`.

### Key Enhancements and Defect Corrections

1. **PSR-4 Autoloader Case Sensitivity Correction**:
   - Fixed incorrect namespace usage referencing `Modules\HR\Models\HrEmployee` instead of `Modules\Hr\Models\HrEmployee` across `BillingCycleItem.php`, `VehicleRentalReassignment.php`, `TwoStageInvoicingService.php`, and `VehicleDriverReassignmentService.php`. On Linux and case-sensitive production environments, this prevented fatal `Class "Modules\HR\Models\HrEmployee" not found` errors.

2. **Strict Multi-Tenant Boundary Scoping in Invoicing Engine**:
   - Hardened `TwoStageInvoicingService` to eliminate unscoped queries on `Vehicle`, `HrEmployee`, and `Invoice`. Replaced bare `find($id)` calls with `forTenant($context->tenantId)` and `where('tenant_id', $context->tenantId)` scoping, ensuring complete isolation and preventing cross-tenant leakage.

3. **Optimistic Concurrency Control for Owner Settlement Billing**:
   - Added `expected_version` concurrency verification to `OwnerSettlementBillingService::generateOwnerSettlementBill()` and `OwnerSettlementBillRequest`. If the provided `expected_version` does not match `$agreement->row_version`, a `409 ConflictHttpException` is thrown to prevent race conditions during settlement generation.
   - Atomically incremented and saved `$agreement->row_version += 1;` upon settlement bill creation to guarantee version advancement and prevent stale concurrent billings.
   - Updated frontend TypeScript API contract (`agreementApi.ts`) to allow passing optional `expected_version` in `generateOwnerSettlementBill`.

4. **Lifecycle Immutability & Deletion Guardrails (Axiom 6)**:
   - Added and hardened Eloquent `booted()` lifecycle hooks on transaction and operational records:
     - `AgreementAdjustment`: Prohibits record deletion (`LogicException: Rental agreement adjustments cannot be deleted to preserve financial audit history. Void the adjustment instead.`) and enforces fact immutability (`adjustment_type`, `amount`, `category`, `reason`, etc.) on `Authorized` and `Applied` adjustments.
     - `BillingCycle`: Prohibits record deletion (`LogicException: Billing cycles must be preserved for financial audit history. Cancel the cycle instead.`) and enforces immutability on core terms while allowing legitimate draft document cancellations and state reversals. Strictly blocks modifications to cancelled cycles.
     - `BillingCycleItem`: Prohibits deletion or modification of cycle line items when parent billing cycle is finalized or cancelled.
     - `BillingCycleChart`: Prohibits deletion or modification of attached charts when parent billing cycle is finalized.
     - `RentalReservation`: Prohibits mutating converted or cancelled reservations in place, strictly blocking status alterations after terminal state.
     - `VehicleFinanceAgreement`: Prohibits modifying cancelled or settled finance agreements, strictly blocking status alterations after terminal state.
     - `RentalExpense`: Prohibits modifying reversed rental expenses, strictly blocking status alterations after reversal.
     - `VehicleRentalReassignment`: Prohibits deleting or updating reassignment audit logs (`LogicException: Vehicle rental reassignment audit logs are permanent and must be preserved.`).

5. **Universal Invoice Reversal & Cancellation Source Restoration (Axioms 4 & 5)**:
   - Created `VehicleRentalInvoiceRestorationHandler` implementing `InvoiceSourceRestorationHandlerInterface` tagged in `VehicleRentalServiceProvider`.
   - When a posted invoice generated from Vehicle Rental is reversed via `InvoiceReversalService::reverse()` or cancelled via `InvoiceStatusService`, the handler automatically restores:
     - Billing cycles (reverts finalized cycle back to `Stage2Attached` or `Draft`, unlinks supplementary/final invoice, recalculates cycle totals).
     - Rental expense allocations (resets status to `Confirmed` and clears `invoice_id`).
     - Agreement adjustments (resets status to `Authorized`, clears `invoice_id`, and writes `AgreementAdjustmentHistory` audit record).
     - Vehicle finance installments (clears `invoice_id`).
   - Removed duplicate, out-of-sync private restoration logic in `RentalBillingDocumentService`, unifying invoice lifecycle handling into a single source of truth.

6. **Universal 405 Method Not Allowed Controller Signatures**:
   - Aligned `destroy(?int $id = null): JsonResponse` method signatures across `RentalReservationController`, `VehicleFinanceController`, `RentalExpenseController`, `AgreementAdjustmentController`, `BillingCycleController`, and `RentalIncidentController` to ensure consistent route parameter handling when returning `405 Method Not Allowed`.

7. **UI/UX Modal Prefilling & Context Preservation (Axiom 10)**:
   - Updated `RentalInvoiceCreateModal.tsx` to accept an optional `initialAgreementId?: number` prop, keying on `selectedLookup?.id` to eliminate redundant duplicate network fetches.
   - Handled error states gracefully to display API error banners if invalid agreement IDs are passed.
   - Connected `initialAgreementId` in `CustomerInvoicesPage.tsx` when opening the modal from agreement-specific workflows.

8. **End-to-End Test Suite Hardening**:
   - Added comprehensive feature tests in `VehicleRentalCrudAuditAndEdgeCasesTest.php` verifying:
     - Concurrency conflict handling and atomic row version increment during owner settlement billing.
     - Eloquent model deleting and updating immutability lifecycle hooks across `AgreementAdjustment`, `BillingCycle`, `BillingCycleItem`, `RentalReservation`, `RentalExpense`, `VehicleFinanceAgreement`, and `VehicleRentalReassignment`.
     - Central ERP invoice reversal via `InvoiceReversalService::reverse()` automatically restoring vehicle rental billing cycles and sources.
     - Universal 405 Method Not Allowed enforcement across all deletion endpoints.

---

## 2. Modified & Created Files Summary

| File | Action | Purpose |
|---|---|---|
| `app/Modules/VehicleRental/Services/Invoice/VehicleRentalInvoiceRestorationHandler.php` | Created | Handles `InvoiceSourceRestorationHandlerInterface` to restore billing cycles, adjustments, expense allocations, and installments on invoice cancellation/reversal. |
| `app/Modules/VehicleRental/Providers/VehicleRentalServiceProvider.php` | Modified | Registered `VehicleRentalInvoiceRestorationHandler` tagged with `InvoiceSourceRestorationHandlerInterface::TAG`. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` | Modified | Removed redundant private restore logic, letting central `InvoiceStatusService` invoke `VehicleRentalInvoiceRestorationHandler`, and preserved explicit charge voiding for cockpit cancellations. |
| `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php` | Modified | Added optimistic concurrency check (`expected_version` vs `row_version`) and atomically incremented `$agreement->row_version += 1`. |
| `app/Modules/VehicleRental/Models/BillingCycleItem.php` | Modified | Fixed PSR-4 casing (`Modules\Hr`); added `booted()` deleting/updating hooks guarding finalized and cancelled cycles. |
| `app/Modules/VehicleRental/Models/BillingCycleChart.php` | Modified | Added `booted()` deleting/updating hooks guarding finalized billing cycles. |
| `app/Modules/VehicleRental/Models/BillingCycle.php` | Modified | Added `booted()` deleting hook and strict immutability guard for cancelled cycles (`['row_version', 'updated_at']`). |
| `app/Modules/VehicleRental/Models/VehicleRentalReassignment.php` | Modified | Fixed PSR-4 casing; added `booted()` deleting and updating hooks throwing `LogicException`. |
| `app/Modules/VehicleRental/Models/RentalReservation.php` | Modified | Removed `'status'` from `$allowed` in updating hook on converted/cancelled reservations. |
| `app/Modules/VehicleRental/Models/VehicleFinanceAgreement.php` | Modified | Removed `'status'` from `$allowed` in updating hook on cancelled/settled agreements. |
| `app/Modules/VehicleRental/Models/RentalExpense.php` | Modified | Removed `'status'` from `$allowed` in updating hook on reversed expenses. |
| `app/Modules/VehicleRental/Models/AgreementAdjustment.php` | Modified | Added `booted()` deleting hook and updating immutability guard for Authorized/Applied states. |
| `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php` | Modified | Fixed PSR-4 casing; enforced tenant scoping on queries for `Vehicle`, `HrEmployee`, and `Invoice`. |
| `app/Modules/VehicleRental/Services/VehicleDriverReassignmentService.php` | Modified | Fixed PSR-4 casing (`Modules\Hr`). |
| `app/Modules/VehicleRental/Http/Requests/OwnerSettlementBillRequest.php` | Modified | Allowed optional `expected_version` integer validation rule. |
| `app/Modules/VehicleRental/Http/Controllers/RentalReservationController.php` | Modified | Standardized `destroy(?int $id = null): JsonResponse` signature. |
| `app/Modules/VehicleRental/Http/Controllers/VehicleFinanceController.php` | Modified | Standardized `destroy(?int $id = null): JsonResponse` signature. |
| `app/Modules/VehicleRental/Http/Controllers/RentalExpenseController.php` | Modified | Standardized `destroy(?int $id = null): JsonResponse` signature. |
| `app/Modules/VehicleRental/Http/Controllers/AgreementAdjustmentController.php` | Modified | Standardized `destroy(?int $id = null): JsonResponse` signature. |
| `app/Modules/VehicleRental/Http/Controllers/BillingCycleController.php` | Modified | Standardized `destroy(?int $id = null): JsonResponse` signature. |
| `app/Modules/VehicleRental/Http/Controllers/RentalIncidentController.php` | Modified | Standardized `destroy(?int $id = null): JsonResponse` signature. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Modified | Added optional `expected_version` to `generateOwnerSettlementBill` payload. |
| `resources/js/modules/vehicle-rental/RentalInvoiceCreateModal.tsx` | Modified | Keyed lookup effect on `selectedLookup?.id`, eliminated duplicate network fetches, displayed error banners gracefully, and wrapped state update in `queueMicrotask`. |
| `resources/js/modules/vehicle-rental/CustomerInvoicesPage.tsx` | Modified | Connected `initialAgreementId` prop to `RentalInvoiceCreateModal`. |
| `app/Modules/VehicleRental/Tests/VehicleRentalCrudAuditAndEdgeCasesTest.php` | Modified | Added comprehensive tests for invoice reversal source restoration, owner agreement row_version concurrency advancement, and model immutability hooks. |

---

## 3. Verification & Quality Gate Results

1. **Backend VehicleRental Test Suite**:
   - `php artisan test --filter VehicleRental`
   - **Result**: `350 passed (3,023 assertions)`. 100% pass rate across all unit and feature test files.

2. **Frontend VehicleRental Test Suite**:
   - `npx vitest run vehicle-rental`
   - **Result**: `38 test files passed (181 tests)`.

3. **TypeScript Type Safety**:
   - `npm run typecheck`
   - **Result**: Passed with `0 errors`.

4. **Frontend Linting & Style**:
   - `npx eslint resources/js/modules/vehicle-rental`
   - **Result**: Passed with `0 warnings / 0 errors`.

5. **PHP Pint Code Style**:
   - `php vendor/bin/pint --test app/Modules/VehicleRental`
   - **Result**: Passed with `0 style violations`.

6. **Database Migration Baselines & Retention**:
   - `php artisan test --filter ModuleMigrationBaselineTest` -> Passed (1 test, 3 assertions).
   - `php artisan test --filter HistoricalRetentionMigrationTest` -> Passed (1 test, 22 assertions).
