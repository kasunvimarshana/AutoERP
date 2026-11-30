# Vehicle Rental audit findings

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope

The audit followed the registered Rental routes and React workspaces through request validation, tenant and organization scoping, service transactions, model relationships, and creation migrations. The authenticated Rental tests cover the integrations with Vehicle, HR, Invoice, Payment, and Finance.

| Area | Evidence and outcome |
| --- | --- |
| Reservations and availability | Resolved workspace timestamp conversion, ambiguous local times, leading UTC date boundaries, estimate overflow, and booking confirmation for unavailable vehicles. The editor carries forward the checked vehicle and dates, supports category selection and pending edits, and shows conversion defaults and status history. |
| Agreements and custody | Reviewed draft changes, versions, successors, dispatch, handover, return, and replacement. A vehicle remains linked to customer and owner agreements through its VehicleUse record. Approval is required to change how a converted booking's hold transfers to dispatch. |
| Running Charts and incidents | Reviewed physical evidence, corrections, driver reassignment, incident review and attachment access. Fleet and profitability distance figures now use finalized chart evidence. |
| Customer billing, owner bills, and shared payments | Reviewed base rent, usage, cycle review and finalization, invoice restoration, owner deductions, deposits, payment allocation, and reversals. Billing previews now show vehicle make and model names where available. Existing finance policy decisions remain open. |
| Expenses and vehicle finance | Resolved exact expense input and combined net-plus-tax overflow validation. Reviewed approval and allocation states, bill linkage, installment schedules, settlement, and audit retention. |
| Reports and exports | Resolved stale filters across seven reports, custody day counting, model descriptions, and several profitability input attribution and status errors. Report output explains where the figures come from. |
| Schema and relationships | Inspected Rental creation migrations, same-tenant references, unique keys, retention constraints, and lifecycle guards. Application changes use the existing schema. |

## Decisions required

- **Reservation conversion.** The current flow creates a draft agreement and releases the confirmation hold. Moving that hold to the draft or dispatch needs an agreed release and expiry policy and a way to claim it during assignment. The confirmation dialog shows the current behavior. Previously recorded times without original offsets need booking evidence before correction.
- **Profitability.** A standalone agreement-level base charge can be associated with multiple vehicles over its period. Vehicle attribution for those charges, rounding of shares, and the valuation currency and rate date for mixed-currency totals require accounting rules. The screen and export identify these limits. Customer usage charges with a recorded Running Chart use that vehicle.
- **Settlement and finance.** Prior findings on partial owner deductions, statutory withholding, historical installment bills, and installment posting roles remain decision-required. [Earlier audit findings](2026-11-30-vehicle-rental-audit.md)

## Verification gaps

- The browser bridge and the Windows computer-use fallback returned a missing native pipe error. Interactive browser acceptance and physical print verification remain open.
- Disposable database tests cover schema, tenant scope, and lifecycle behavior. Concurrent operator contention, a populated-database rehearsal, and staging acceptance require the corresponding environments and data.

[Implementation and verification record](../changes/2026-12-01-vehicle-rental-audit-remediation.md)
