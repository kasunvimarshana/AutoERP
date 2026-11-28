# Vehicle Rental Running Chart CRUD Audit, Refactoring & Lifecycle Hardening

- **Date:** 2026-11-29
- **Author:** Kasun Vimarshana <kasunvmail@gmail.com>
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP

---

## 1. Context & Objectives

A comprehensive end-to-end audit and refactoring of the `VehicleRental` module's Running Chart CRUD operations (UI, API, backend, business logic, database schema, relationships, and workflows) was conducted in accordance with the 12 Core Axioms in `AGENTS.md`.

The primary goals were:
1. Eliminate friction, cognitive overhead, and multi-step nested flows in running chart creation, editing, and review.
2. Enforce strict backend immutability and concurrency controls on physical usage facts (Axiom 6).
3. Ensure comprehensive API route symmetry between top-level and nested RESTful routes for running charts while enforcing parent-child resource scoping.
4. Eliminate N+1 query bottlenecks in running chart list and show resources.
5. Prevent illegal operations on finalized physical evidence (e.g., driver reassignment on finalized records).
6. Provide real-time UI/UX validation, warnings, and dynamic helper actions in the running chart editor.
7. Ensure agreement working hours baseline defaults reliably to 8.0 hours when unset or zero.

---

## 2. Key Enhancements & Defect Corrections

### 1. Backend Model & Immutability Lifecycle Hooks (`RunningChart.php`)
- Hardened `RunningChart::booted()` lifecycle hooks:
  - Blocked all physical record deletions (`LogicException: Preserve Running Chart evidence. Use reversal.`).
  - Prohibited modifying identity/scoping columns (`tenant_id`, `organization_unit_id`, `vehicle_use_id`, `corrects_chart_id`).
  - Enforced strict immutability on reversed running charts: any attempt to modify facts or status throws `LogicException: Reversed Running Charts cannot be modified.`.
  - Enforced transition safety on finalized running charts: status can only transition to `Reversed`. Modifying physical facts throws `LogicException: Finalized Running Chart facts are immutable.`.

### 2. Service Layer & Query Optimization (`RunningChartService.php`)
- Eager-loaded `vehicleUse.customerAgreement` and `vehicleUse.ownerAgreement` in `RunningChartService::list()` and `find()` to eliminate N+1 queries when calculating overtime and baseline hours in `RunningChartResource`.
- Enforced parent vehicle use scoping in `find($context, $id, ?int $useId = null)` and `change(..., ?int $useId = null)` so that nested route queries assert `where('vehicle_use_id', $useId)`, failing with 404 on mismatched dispatches.
- Automatically detached reversed running charts from draft billing cycles upon chart reversal via:
  ```php
  BillingCycleChart::where('running_chart_id', $chart->id)
      ->whereHas('billingCycle', fn ($q) => $q->where('status', '!=', BillingCycleStatus::Finalized))
      ->delete();
  ```

### 3. Driver Reassignment Guardrails (`VehicleDriverReassignmentService.php`)
- Guarded `reassignRunningChartDriver` to assert `$chart->status === RunningChartStatus::Draft`. Throws `ValidationException` if invoked on finalized or reversed running charts, directing users to governed reversal/correction workflows.

### 4. Billing Cycle Finalization Protection (`TwoStageInvoicingService.php`)
- Added strict assertion in `TwoStageInvoicingService::finalize` verifying that all attached running charts remain in `RunningChartStatus::Finalized`. Throws `ValidationException` if any attached chart was reversed.

### 5. API Symmetry & Parent-Child Scoping (`RunningChartController.php` & `Routes/api.php`)
- Added complete symmetric top-level and nested routes:
  - `POST /api/v1/vehicle-rental/running-charts` (accepts `vehicle_use_id` in request body).
  - `GET /api/v1/vehicle-rental/vehicle-uses/{use}/running-charts/{chart}`.
  - `PUT /api/v1/vehicle-rental/vehicle-uses/{use}/running-charts/{chart}`.
  - `GET /api/v1/vehicle-rental/vehicle-uses/{use}/running-charts/{chart}/history`.
  - `POST /api/v1/vehicle-rental/vehicle-uses/{use}/running-charts/{chart}/{action}` (finalize/reverse).
- Added cross-check in `RunningChartController::store` asserting that if both URL parameter `$use` and payload `vehicle_use_id` are provided, they must match (throws 422 if mismatched).
- Scoped `show`, `update`, `transition`, and `history` in `RunningChartController` with parent `$use` parameter to reject cross-resource access with 404 Not Found.

### 6. Agreement Baseline Hours Fallback (`RunningChartResource.php`, `RunningChartRegisterResource.php`, `RunningChartEditor.tsx`)
- Fixed baseline hours fallback logic: if agreement `terms['working_hours']` is unset, `""`, or `"0.000000"`, correctly falls back to standard `OvertimeCalculator::DEFAULT_BASELINE_HOURS` (8.0 hours) while preserving explicit positive values (`'8.000000'`).

### 7. Zero Magic Values (`RunningChartRegisterRequest.php` & `RunningChartRegisterService.php`)
- Replaced hardcoded string validation rules with `Rule::in(['customer', 'owner', 'internal'])` and `Rule::enum(RunningChartStatus::class)`.

### 8. Frontend API Contract & Helpers (`runningChartApi.ts`)
- Added nested API methods: `getNestedChart`, `updateNestedChart`, `deleteNestedChart`, `transitionNestedChart`, `nestedChartHistory`.
- Relaxed `createChart` signature to accept `{ id: number; row_version: number }`.
- Exported `createChartDirect` for posting directly to `/running-charts`.

### 9. UI/UX Optimization & Real-Time Guidance (`RunningChartEditor.tsx`)
- Migrated overtime automatic synchronization from effect-based updates to React's recommended render-time state adjustment pattern, completely eliminating ESLint warnings and React `act(...)` test warnings.
- Prefilled `initialBaseline` using `chart?.agreed_baseline_hours` if editing an existing chart or `DEFAULT_WORKING_HOURS_BASELINE` (8.0) if terms are unspecified or 0.
- Handled planned assignments where `handed_over_at` is null by falling back to `use.starts_at`.
- Added real-time inline warnings for inverted odometer readings (`end < start`), inverted periods (`end <= start`), and excess garage/commercial distance.
- Provided a dynamic helper button: "Set commercial distance to {calculatedTripDistance} km" when commercial distance does not match the computed odometer delta.

### 10. UI Permissions & Action Button Alignment (`RunningChartsPanel.tsx` & `RunningChartRegisterPage.tsx`)
- Aligned "Reassign driver" action buttons in both `RunningChartsPanel.tsx` and `RunningChartRegisterPage.tsx` to display only when `chart.status === RunningChartStatus.Draft`, preventing 500 errors when users interact with finalized physical evidence.
- Fixed Vitest `act(...)` console warnings in `RunningChartRegisterPage.test.tsx` and `RunningChartsPanel.test.tsx` using `await waitFor(...)`.

---

## 3. Verification Record

- **PHP Test Suite (`RunningChart` filter)**:
  - Command: `php artisan test --filter RunningChart`
  - Result: 28 passed, 0 failed (274 assertions).
- **PHP Feature & Edge Cases Test Suite (`VehicleRentalCrudAuditAndEdgeCasesTest`)**:
  - Command: `php artisan test --filter VehicleRentalCrudAuditAndEdgeCasesTest`
  - Result: 25 passed, 0 failed (254 assertions).
- **Full PHP Module Test Suite (`VehicleRental` filter)**:
  - Command: `php artisan test --filter VehicleRental`
  - Result: 355 passed, 0 failed (3069 assertions).
- **TypeScript Type Check**:
  - Command: `npm run typecheck`
  - Result: 0 errors (`tsc --noEmit` passed cleanly).
- **Frontend Vitest Suite (`runningChart RunningChart`)**:
  - Command: `npx vitest run runningChart RunningChart`
  - Result: 5 test files passed, 36 passed, 0 failed, 0 `act(...)` warnings.
- **Frontend ESLint Check**:
  - Command: `npx eslint resources/js/modules/vehicle-rental`
  - Result: 0 errors, 0 warnings.
- **PHP Code Style (Pint)**:
  - Command: `php vendor/bin/pint --test app/Modules/VehicleRental`
  - Result: 0 style violations (PSR-12 compliant).
