# Vehicle Revenue Licence Expiry Report

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Purpose and scope

Use this report to prioritize vehicle revenue licence renewals and identify incomplete evidence. It covers one row per non-deleted vehicle visible to the active Rental workspace, including its shared vehicle masters. It reports the vehicle's current recorded facts using the workspace's civil date. Licence status changes are current-state records, so the report does not reconstruct historical validity. The existing report permission governs the API, screen, and exports.

## Fields

Each row identifies the vehicle registration and fleet number, vehicle status, supply ownership, recorded owner and agreement reference where available, licence number, issue and expiry dates, days to expiry, computed expiry status, stored document status, and the expiry evidence. A recorded expiry that cannot determine current validity is shown as evidence with its reason. Sources are the Vehicle document register, legacy vehicle metadata, and existing Rental owner agreements and company ownership records. The report date and warning window are shown alongside the result. Summary counts cover the entire filtered result.

## Expiry and evidence rules

| Case | Report treatment |
| --- | --- |
| Active, issued on or before today, with an expiry today or later | Prefer the record with the latest expiry, then latest issue date and record identifier. A licence that expires today has zero days remaining. |
| Verified expiry before today or a dated record explicitly marked Expired | Show Expired. Days elapsed come from a past expiry date. An explicitly expired record with today's or a later printed expiry has no calculated days remaining. |
| Future expiry on an active record | Show Expiring soon when the date is within the selected warning window, inclusive. Otherwise show Valid. |
| Effective record with a missing or invalid expiry | Show the evidence problem. Without a valid licence, a newer effective active record with incomplete dates takes precedence over an older dated expired record when its issue date establishes that order. |
| Pending, revoked, or future-issued record | Use it only as diagnostic evidence when there is no eligible record. Its date cannot make a vehicle valid. |
| Legacy expiry in vehicle metadata | Use a valid civil date only when there is no visible structured licence record. Identify it as a legacy source. Invalid metadata is flagged as incomplete evidence. |
| No document or usable date | Show Needs review, with the reason and any available document facts. Leave calculated expiry and days blank when they cannot be verified. |

An absent issue date is allowed by the existing Vehicle schema. A recorded expiry earlier than a known issue date is invalid evidence.

## Filters and validation

| Filter | Behavior |
| --- | --- |
| Search | `search` accepts up to 255 characters and matches registration, fleet number, licence number, and recorded owner or agreement reference case-insensitively. |
| Expiry from and through | `start_date` and `end_date` are inclusive ISO civil dates, each optional. The end must be on or after the start when both are supplied. A date window excludes rows with no verified expiry. |
| Expiry status | `status` accepts `all`, `expired`, `expiring_soon`, `active`, or `missing` for Needs review. |
| Evidence | `evidence` accepts `document`, `legacy`, `missing_expiry`, `invalid_dates`, `future_issue`, `inactive` for pending or revoked records, or `no_record`. Omitting the filter includes every evidence type. |
| Ownership and vehicle status | `ownership_type` accepts `company`, `owner_leased`, or `unverified`. `vehicle_status` accepts an existing Vehicle lifecycle status. |
| Warning window | `warning_days` accepts a nonnegative integer. The default is 30 calendar days. Use zero to isolate licences expiring today when Expiring soon is selected. |
| Vehicle ID and page | `vehicle_id` is an optional positive vehicle identifier scoped to the active workspace. `page` is positive and defaults to 1. The screen uses text search and shows up to 50 vehicles per page. |

Filters combine together. The existing `GET /api/v1/vehicle-rental/reports/revenue-licenses` route serves the report. HTML, print, and PDF under `/export/{format}` use the same criteria, order, and totals as the screen and include all matching rows.

## Implementation and acceptance

1. Validate the same filter contract for report and export requests, then use the scoped Vehicle and VehicleDocument relations to derive the selected licence and evidence.
2. Classify expiry on the server and paginate the ordered vehicle list without changing the overall totals. Use the full filtered result for exports.
3. Show evidence, reason, current report date, and applied filters consistently on the report and in print output.
4. Verify the same-day and warning-window boundaries, undated and malformed records, the effective licence when there are several records, ownership and search combinations, tenant and organization boundaries, and pagination and export parity.
