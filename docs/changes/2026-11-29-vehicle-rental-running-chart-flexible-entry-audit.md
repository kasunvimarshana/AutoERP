# Vehicle Rental Running Chart Flexible Entry Audit & Multi-Scope Architecture

- **Date:** 2026-11-29
- **Author:** Kasun Vimarshana <kasunvmail@gmail.com>
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP

---

## 1. Context & Objectives

A comprehensive end-to-end audit, review, and refactoring of all `VehicleRental`-related Running Chart CRUD operations was completed to support multiple flexible data-entry options:
1. **Customer-specific entries:** Attributed strictly to customer billing operations (e.g. customer rental on company fleet, customer overtime/mileage billing). Strictly excluded from owner settlement bills, owner usage charges, and owner statements.
2. **Owner-specific entries:** Attributed strictly to owner lease settlement (e.g. vehicle repositioning, maintenance runs, internal supply legs). Strictly excluded from customer billing cycles, customer statements, and customer invoices.
3. **Combined entries (covering both Customer and Owner in a single operation):** Trip facts for subleased vehicles recorded once without duplicating physical odometer readings, while independently calculating customer overtime against customer baseline terms and owner overtime against owner baseline terms.

---

## 2. Architectural Design & Key Implementations

### Single Authoritative Table with Scoped Entry Types (DRY & KISS)
- Created PHP Backed Enum `RunningChartEntryType`: `Combined = 'combined'`, `Customer = 'customer'`, `Owner = 'owner'`.
- In strict adherence to Rule 7 and Skill Section 3 (1 table per migration, zero alteration patch migrations), merged `entry_type` string column (`default('combined')`) with index `vrc_entry_type_ix` into the original table creation migration `2026_09_08_000003_create_vehicle_rental_running_charts_table.php`.
- Avoided separate customer and owner running chart tables to prevent desynchronization of physical vehicle odometer progressions and preserve single authoritative trip facts.

### Backend Validations & Normalization (`RunningChartValidation.php`)
- Validates `entry_type` against `RunningChartEntryType` enum values.
- **Auto-normalization:** If `combined` is selected for a vehicle dispatch that has only a customer agreement (e.g., company fleet) or only an owner agreement (internal company use), the service transparently normalizes the entry type to `customer` or `owner` respectively.
- **Agreement Enforcement:**
  - If `customer` is selected, verifies that the vehicle use has a customer agreement.
  - If `owner` is selected, verifies that the vehicle use has an owner agreement.

### Immutability & Concurrency (`RunningChart.php`)
- Added `'entry_type'` to `RunningChartFields::MUTABLE` so draft entries can be corrected or re-scoped prior to finalization.
- Once finalized, model lifecycle `booted()` hooks prevent modifying physical facts or `entry_type` (`LogicException`).
- Model delete hook strictly prohibits record deletions (`LogicException`), and API destroy endpoint returns HTTP 405 Method Not Allowed to preserve physical usage evidence.

### Commercial Scoping Across Downstream Systems
- **TwoStageInvoicingService (`getCandidateRunningCharts` & `attachRunningCharts`):**
  - Candidate charts for customer billing cycles are filtered to `entry_type IN ('customer', 'combined')`.
  - Candidate charts for owner billing cycles are filtered to `entry_type IN ('owner', 'combined')`.
  - Manual attachment throws `ValidationException` if attempting to attach an owner-only chart to a customer cycle or a customer-only chart to an owner cycle.
- **OwnerSettlementBillingService (`calculateOwnerSettlementFacts`):**
  - Finalized charts are filtered to `entry_type IN ('owner', 'combined')`, completely excluding customer-only running charts from owner settlement deductions and billings.
- **UsageChargeBilling (`scope`):**
  - Rejects customer usage charge billing against owner-specific charts.
  - Rejects owner usage charge billing against customer-specific charts.
- **RunningChartReportService:**
  - `lessee` print mode excludes owner-only charts.
  - `owner` print mode excludes customer-only charts.
  - Exposes `entry_type` on itemized Excel/PDF report matrix rows.
- **API Store Resolution (`RunningChartController::store`):**
  - Supports direct vehicle use resolution via `customer_agreement_id` or `owner_agreement_id` when `vehicle_use_id` is omitted.

### Intuitive Frontend UI/UX
- **Interactive Scope Toggle in `RunningChartEditor.tsx`:**
  - When recording or editing a subleased vehicle (having both agreements), presents an interactive 3-way toggle ("Combined Entry", "Customer Only", "Owner Only") with contextual guidance explaining billing implications.
  - When the vehicle has only one agreement, displays a clear badge indicating the active commercial party and automatically locks the scope.
  - Dynamically recalculates agreed working hours baseline and overtime minutes in real time based on the active selection.
- **Register Filtering & Visual Indicators in `RunningChartRegisterPage.tsx`:**
  - Added "Entry Scope" filter select with URL synchronization.
  - Added Quick Recording mode tabs ("All Dispatches", "Combined Entry", "Customer-specific", "Owner-specific") to filter matching dispatches.
  - Added visual color-coded badges to each table row (`Combined (Customer & Owner)` in indigo, `Customer-specific` in emerald, `Owner-specific` in purple).
  - Conditioned print action buttons to show "Print Sheet" only when `applies_to_customer !== false` and "Print Owner Sheet" only when `applies_to_owner !== false`.

---

## 3. Verification & Quality Gates

All verification commands executed cleanly with 100% pass rates:
1. `php artisan test --filter ModuleMigrationBaselineTest`: PASS (1 passed, 3 assertions)
2. `php artisan test --filter HistoricalRetentionMigrationTest`: PASS (1 passed, 22 assertions)
3. `php artisan test --filter RunningChartFlexibleEntryTest`: PASS (9 passed, 72 assertions)
4. `php artisan test --filter RunningChart`: PASS (37 passed, 346 assertions)
5. `php artisan test --filter VehicleRental`: PASS (371 passed, 3188 assertions across entire module)
6. `npm run typecheck`: PASS (0 errors)
7. `npx eslint resources/js/modules/vehicle-rental`: PASS (0 errors)
8. `npx vitest run resources/js/modules/vehicle-rental`: PASS (38 files passed, 181 tests passed)
9. `php vendor/bin/pint --test app/Modules/VehicleRental`: PASS (0 formatting violations)
