# Vehicle Rental workflow and calculation audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope

The review started at `38d986317`. It followed the active Rental provider and routes, React workspaces, request validation, transaction services, Eloquent relationships, and 28 creation migrations. It covered reservations and conversion, customer and owner agreements, dispatch and replacement, Running Charts, incidents and evidence, expenses, vehicle finance, billing and deposits, shared invoice and payment settlement, and reporting and exports. The [earlier operational audit](../notes/2026-12-01-vehicle-rental-audit.md), [financial reconciliation](../notes/2026-12-01-vehicle-rental-financial-audit.md), and [report audit](../notes/2026-12-01-vehicle-rental-report-audit.md) provide the starting findings.

A read-only inventory found one tenant in the configured local database. It returned zero reservations, agreements, vehicle uses, Running Charts, incidents, expenses, finance agreements, billing cycles, invoices, and payments. The changes use the existing schema. Verification used isolated fixtures and a disposable MariaDB database.

## Findings and changes

| Workflow | Finding and correction |
| --- | --- |
| Vehicle finance | Saved schedules could accept inconsistent lender dates or principal and could generate amounts beyond storage precision. The preview and draft creation now share one server calculation. The editor distinguishes suggested and entered maturity, accepts a lender schedule, and shows every installment and its component totals. Generated flat interest uses calendar days over 365 and currency rounding. The last installment absorbs the split remainder. Lender rows must account for the financed principal, with a declared residual allowed outside the schedule. The register requests compact summaries and loads installment details when opened. |
| Finance payables | Refresh could read a draft supplier bill as settlement evidence. It now bases recognized settlement on posted bills. Late bill drafts use the invoice date as the earliest due date and retain the original schedule. The register exposes fee and tax components, uses the purchase invoice link, and hides unavailable actions. |
| Expense entry and allocation | Draft expenses gain an edit path that preserves omitted values and checks the record version under lock. The editor identifies the default date and generated reference and shows gross as net plus tax. The allocation form carries net and tax separately. The API checks the allocation type, target, exact precision and resulting amount. Unsupported markup or withholding on customer billing returns a validation error so the draft cannot silently omit either amount. Invoice status now serializes as a string. |
| Running Charts | The calculator used browser wall time while persistence used workspace instants. The form now calculates elapsed time across timezone transitions, preserves the offsets of unchanged timestamps, and honors the physical return boundary. Suggestions and validation use exact odometer differences. The screen explains the baseline, any time snapped to a recorded boundary, and which overtime minutes are saved. The API distinguishes effective timestamps from entered values. |
| Billing and quotations | Quotation and owner settlement actions are bound to the reviewed inputs. Changing the agreement, dates, rates or other inputs requires a fresh calculation. Preview amounts carry the agreement currency and the quotation shows the actual agreement basis. The billing detail uses recorded line totals, exact driver sums and workspace date boundaries. |
| Shared payment entry | The selling settlement form could render the default rate before the invoice-specific values were initialized. Invoice settlement waits for those values before exposing the form and enabling submission. |

## API compatibility

- `PATCH /api/v1/vehicle-rental/expenses/{expense}` updates draft fields and takes `expected_version`.
- `POST /api/v1/vehicle-rental/expenses/allocations/{allocation}/unlink-invoice` now requires `expected_allocation_version`. A stale request returns a conflict. Invoice lifecycle restoration may already have released the link.
- `POST /api/v1/vehicle-rental/finance-agreements/schedule-preview` takes the finance terms and returns the schedule without creating a draft. The register requests `summary_only=1`. The existing list representation is also available.

## Files changed

Rental PHP paths are relative to `app/Modules/VehicleRental/`. Rental TypeScript paths are relative to `resources/js/modules/vehicle-rental/`.

| Area and files | Change |
| --- | --- |
| API registration and controllers — `Routes/api.php`, `Http/Controllers/RentalExpenseController.php`, `Http/Controllers/VehicleFinanceController.php` | Register draft edit and preview, validate filters, and require the allocation version on manual unlink. |
| Expense requests and service — `Http/Requests/RentalExpenseQueryRequest.php`, `Http/Requests/RentalExpenseTransitionRequest.php`, `Http/Requests/StoreRentalExpenseRequest.php`, `Http/Requests/UpdateRentalExpenseRequest.php`, `Services/RentalExpenseService.php`, `Http/Resources/RentalExpenseResource.php` | Draft updates, organization scope, decimal and date validation, target checks, and invoice state serialization. |
| Finance requests and services — `Constants/AgreementFields.php`, `Http/Requests/CreateVehicleFinancePayableRequest.php`, `Http/Requests/StoreVehicleFinanceAgreementRequest.php`, `Http/Requests/VehicleFinanceQueryRequest.php`, `Services/VehicleFinanceSchedule.php`, `Services/VehicleFinanceService.php` | Check data limits, generate and review a shared schedule, and reconcile payable dates and settlement values. |
| Rental document services — `Services/RentalBillingDocumentService.php`, `Services/TwoStageInvoicingService.php` | Correct monetary breakdown and date scope, and return quotation basis and currency. |
| Expense frontend — `RentalExpenseEditor.tsx`, `RentalExpensesPage.tsx`, `rentalExpenseApi.ts` | Draft editing, calculation guidance, and permission and action parity. |
| Finance frontend — `VehicleFinanceEditor.tsx`, `VehicleFinancePage.tsx`, `vehicleFinanceApi.ts` | Lender schedule input, editable maturity suggestion, server preview, and payable review. |
| Chart and billing frontend — `Http/Resources/RunningChartResource.php` (PHP), `RunningChartEditor.tsx`, `RentalQuotationPreviewModal.tsx`, `RentalOwnerBillPreviewModal.tsx`, `rentalBillingApi.ts` | Effective chart timestamps and exact distance guidance, and fresh monetary previews in the document currency. |
| Shared Payment — `resources/js/modules/payment/pages/PaymentEntryPage.tsx` | Gate invoice settlement on current invoice initialization. |
| Rental PHP tests — `Tests/AgreementFinancialAdjustmentsTest.php`, `Tests/RentalExpenseTest.php`, `Tests/RentalQuotationPreviewTest.php`, `Tests/VehicleFinanceTest.php`, `Tests/VehicleRentalCrudAuditAndEdgeCasesTest.php` | Cover preview parity and write boundaries, expense editing and allocation, and quotation basis and currency. |
| Rental React tests — `RentalExpensesPage.test.tsx`, `RentalOwnerBillPreviewModal.test.tsx`, `RentalQuotationPreviewModal.test.tsx`, `RunningChartEditor.test.tsx`, `VehicleFinanceEditor.test.tsx` | Exercise preview refresh, maturity override, versioned actions, and repeated civil times. |

## Verification

| Check | Result |
| --- | --- |
| Full SQLite with `php vendor/bin/phpunit --do-not-cache-result --stop-on-error --stop-on-failure` | 1,660 tests and 16,728 assertions passed. |
| Final SQLite with the `VehicleRental`, `ModuleMigrationBaselineTest`, and `HistoricalRetentionMigrationTest` filter | 386 tests and 3,659 assertions passed. |
| MariaDB 10.4.32 with `php vendor/bin/phpunit -c phpunit.mysql.xml`, filtered to Vehicle Rental, Reporting, core module architecture, migration baseline, and historical retention | 467 tests and 4,643 assertions passed. |
| Final MariaDB with the quotation, rental billing document, flexible Running Chart, vehicle finance, rental expense, agreement financial adjustment, and authenticated rental journey tests | 69 tests and 1,074 assertions passed. |
| `npm.cmd test -- --maxWorkers=4` | 186 test files and 810 tests passed on the final frontend. |
| `npm.cmd run typecheck`, `npm.cmd run lint`, and `npm.cmd run build` | Passed on the final frontend. |
| `php vendor/bin/pint --test` and final `php vendor/bin/pint --dirty --test` | Passed. |
| `php artisan route:list --path=api/v1/vehicle-rental --except-vendor` | 147 routes returned. |
| `git diff --check` | Passed. |

The broad PHP runs started before the last billing and validation refinements. The final SQLite module run and MariaDB workflow run used the completed PHP files. The first broad frontend run exposed inconsistent baseline formatting and a Payment invoice initialization race. The final run covered both fixes.

## Open decisions and verification gaps

- **Database retention.** The existing reservation and agreement-adjustment history migrations include parent foreign keys that cascade on physical deletion. Application lifecycle guards block ordinary hard deletes. The retention test covers migration filenames ending in `_status_histories_table.php`. Changing these foreign keys on installed databases requires a forward upgrade compatible with the creation-baseline policy.
- **Business policy.** Transferring a confirmed reservation hold into dispatch, attributing charges across replacement vehicles, adopting a statutory withholding workflow, carrying partial owner deductions, and defining installment posting roles require specific commercial or Finance rules. Historical posting corrections also require source transactions.
- **Environment.** The browser bridge and Windows fallback both returned a missing native pipe error before opening a page. Interactive browser acceptance and physical print remain open. The local inventory was empty, so populated staging reconciliation, upgrade rehearsal, and live operator contention remain unverified.

## Author and maintainer

- **Lead Architect & Developer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253
- **Repository** <https://github.com/kasunvimarshana/AutoERP>
