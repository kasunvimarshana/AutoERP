# Vehicle Rental invoice audit and recipient output

## Scope and billing trace

The audit used revision `2fd0c4350`, the registered VehicleRental provider, 147 Rental API routes and 28 Rental creation migrations. The earlier audits cover operational, financial and reporting findings that were checked against the active billing paths and the regression suites. [Operational audit](../notes/2026-12-01-vehicle-rental-audit.md) · [Financial audit](../notes/2026-12-01-vehicle-rental-financial-audit.md) · [Report audit](../notes/2026-12-01-vehicle-rental-report-audit.md) · [Prior recipient rebuild](2026-12-05-rental-recipient-invoice-rebuild.md)

| Area | Evidence and result |
| --- | --- |
| Reservations, agreements and custody | Reservation conversion leads to a customer agreement. Agreement terms give the commercial rates and civil coverage. VehicleUse connects the actual dispatch, handover, replacement and return to customer and owner agreements. Only finalized, eligible Running Charts supply measured usage to billing. |
| Owner bill reference | The owner settlement locks the agreement and reconciles the requested dates against active settlements, assessed charges, and an eligible unbilled cycle. It prepares exact base rent, driver services, mileage, separate overtime tiers, overnight charges, other charges, authorized adjustments, expense recoveries, input tax and withholding. It stores the itemized payable with source references and the Finance posting plan. |
| Customer invoice generation | The cycle reviews agreement rent, eligible chart evidence, driver charges, additional items, authorized allowances and confirmed expense recoveries. The dated review prepares the same line extensions, discounts, taxable basis and document total used to create the draft. Advance, consolidated, supplementary and credit documents carry their actual document mode and relevant predecessor references. |
| Invoice and settlement | Invoice owns the financial lifecycle and freezes document and source evidence. Tax determines applicable tax amounts and Finance posts the existing receivable or payable plans. Posted Payment allocations supply receipt, security deposit and owner disbursement detail. Credits use the existing Invoice allocation path. Cancellation, consolidation and reversal retain the financial history. |
| Recipient output and reports | The owner bill and customer invoice share the itemized HTML and A4 PDF structure, with recipient-specific party details, financial adjustments, payment references and balance terms. The audit followed related expense and vehicle-finance flows into Invoice and Payment and checked Rental statement, register and reconciliation coverage. |

## Findings and changes

| Status | Finding and correction |
| --- | --- |
| Resolved | The chart picker could preselect charts that billing would reject because a live standalone document covered usage or the mileage allowance period. The candidate response and UI now use the same scoped charge availability rules as attach and finalization. The operator sees why the chart is unavailable. |
| Resolved | Vehicle and driver attribution multiplied truncated hours by the rate. For example, five minutes at 60 per hour appeared as 4.999980 against the billed 5.000000. Statement and quotation amounts now use recorded minutes. The chart schedule and statement show triple overtime explicitly. |
| Resolved | A free-text driver observation could become a driver identity on customer output. New attachments use the chart's recorded driver name. Issuance, statement, quote and register presentation use the finalized chart's identity, including when a legacy attachment contains an observation. Previously issued Invoice snapshots were retained. |
| Resolved | Supplementary credits flattened measured allowances into one-unit lines. Generated credit lines now retain the recorded quantity and rate when the extension reconciles. Positive charge offsets and the applied credit still reconcile to the dated draft and posted balance. Replacement credits now identify the provisional reversal, credited invoice and replacement invoice. |
| Resolved | Owner settlements adopting a cycle dropped unit labels on measured driver and air-conditioning charges. Owner and customer generation now use the same definition of the unit for these items. |
| Resolved | The PDF continuation title followed the layout name even when the document was a credit note. Both PDF and HTML use the document kind and recipient label. Short adjustments stay with their heading. Status distinguishes a fully or partially applied credit and the total section avoids repeating identical subtotals. |

## Files changed

| File | Responsibility |
| --- | --- |
| `app/Modules/VehicleRental/Models/BillingCycleItem.php` | Share measured units for generated cycle charges. |
| `app/Modules/VehicleRental/Services/OwnerSettlementBillingService.php` | Preserve measured units and explain recorded overnight charges. |
| `app/Modules/VehicleRental/Services/RentalBillingDocumentService.php` | Resolve register driver identity from chart evidence. |
| `app/Modules/VehicleRental/Services/RentalChargeDocuments.php` | Share live charge and mileage document detection with the candidate query. |
| `app/Modules/VehicleRental/Services/TwoStageInvoicingService.php` | Apply chart availability, exact overtime pricing, measured credits and accurate document modes during generation and review. |
| `app/Modules/VehicleRental/Tests/OwnerSettlementBillingTest.php` | Verify measured owner bill units for direct and adopted usage. |
| `app/Modules/VehicleRental/Tests/RentalBillingDocumentTest.php` | Reconcile the dated draft, posted documents, applied payments and credit, signed outputs and recipient boundaries. |
| `app/Modules/VehicleRental/Tests/TwoStageInvoicingTest.php` | Verify measured credit extensions and provisional reversal references. |
| `app/Modules/VehicleRental/Tests/UsageChargeBillingTest.php` | Verify candidate availability before and after governed cancellation and on each commercial side. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.tsx` | Explain blocked candidates and show recorded driver identity and all overtime tiers. |
| `resources/js/modules/vehicle-rental/BillingCycleWizardModal.test.tsx` | Verify eligible preselection and disabled billed charts. |
| `resources/js/modules/vehicle-rental/agreementApi.ts` | Describe chart evidence and billing availability in the API response. |
| `resources/views/invoice/layouts/rental-customer.blade.php` | Use the shared document title in the customer layout. |
| `resources/views/invoice/layouts/rental-owner.blade.php` | Use the shared document title in the owner layout. |
| `resources/views/invoice/partials/rental-financial-document.blade.php` | Present credit application status, measured units, adjustment pagination and reconciling totals. |
| `resources/views/invoice/print.blade.php` | Use the recipient document identity in HTML and on every PDF page. |
| `resources/views/reports/vehicle-rental/billing-cycle-statement.blade.php` | Include triple overtime in the vehicle, driver and chart tables. |

## Verification

The local MariaDB read-only check found one tenant, one agreement of each kind, one assignment, one finalized customer cycle, two posted customer invoices and one posted owner bill. The cycle matched its documents. All three invoices had zero line, document, balance and control-account variance. Journal debit and credit pairs matched their posting plans and each ledger entry matched its journal line by account, debit and credit. The inspected database contained zero Running Charts, Rental payment allocations, reservations, incidents, expenses and vehicle-finance agreements. Transactional fixtures supply those scenarios.

The signed fixture customer invoice shows 30,746.001234 billed, a 10,000.00 receipt, a 100.00 applied credit and 20,646.001234 due. The owner bill shows 21,113.00 in charges, a 57.35 commercial rebate, 1,055.65 withholding, a 20,000.00 net bill, a 5,000.00 disbursement and 15,000.00 payable. Signed output and statements show the correct references for each party. Both documents rendered on two A4 pages. A fully applied customer credit note rendered on one A4 page. All five pages were rasterized and inspected.

| Check | Result |
| --- | --- |
| Full SQLite with `php vendor/bin/phpunit --do-not-cache-result` | 1,687 tests and 17,290 assertions passed. |
| MariaDB 10.4.32 with `php vendor/bin/phpunit -c phpunit.mysql.xml --do-not-cache-result` using the VehicleRental, Invoice, Payment, Tax, migration baseline and historical retention filters | 729 tests and 6,062 assertions passed on a disposable database. |
| Focused SQLite billing, authenticated journeys, Invoice print, migration baseline and historical retention | 119 tests and 1,597 assertions passed. |
| Focused SQLite invoice layout, CSS and standalone usage conflicts | 18 tests and 229 assertions passed. |
| Full frontend with `npm.cmd test -- --pool=threads --maxWorkers=1 --shard=N/4` for shards 1 through 4 | 188 files and 824 tests passed. |
| `npm.cmd run lint`, `npm.cmd run typecheck` and `npm.cmd run build` | Passed. |
| `php vendor/bin/pint --test` and `git diff --check` | Passed. |
| Signed document and statement workflow | 131 assertions passed. Visually inspected the five A4 pages and verified the recipient title and document number on each page. |

## Remaining verification and decisions

- **Verification gap.** Populated staging reconciliation, simultaneous operator acceptance and physical printing require the corresponding environment.
- **Decision required.** Separately billed mileage and usage remain governed by the existing allowance and duplicate-document rules. Combining the remaining components of a separately billed chart needs an approved allocation rule. The owner bill's one-per-start-month and overlap checks continue to apply.
- **Decision required.** Owner deductions above available payable, reversal of applied credits, and changes to existing mileage allowance windows require commercial or Finance approval. The separate historical retention finding requires an installed-database upgrade plan. This implementation uses the existing schema.

## Author and maintainer

- Lead Architect & Developer Kasun Vimarshana
- Email <kasunvmail@gmail.com>
- Phone +94713525253
- [Repository](https://github.com/kasunvimarshana/AutoERP)
