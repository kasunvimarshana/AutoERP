# Sequence module

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The module stores one counter per tenant, organization scope, document type, and period. A tenant-wide counter has a null organization unit. Issuing a number advances the counter and version together. An enclosing document transaction can roll back the allocation with the rest of the document write.

## API

The base path is `/api/v1/sequence/sequences`. The authenticated tenant and selected organization unit supply both scope identifiers. Pass `tenant_wide=true` in a JSON body or `tenant_wide=1` in a query string to select the shared scope. Tenant-wide scope uses the same tenant permission checks.

| Method and relative path | Permission | Purpose |
| --- | --- | --- |
| `GET /` or `GET /{id}` | `sequences.view` | List or read definitions in the selected scope. Lists are ordered by ID and accept document, period, and pagination filters. |
| `POST /` | `sequences.manage` | Create a definition. An occupied scope returns 409. |
| `PATCH /{id}` or `PUT /{id}` | `sequences.manage` | Update supplied fields using `expected_version`. The existing `row_version` request field remains accepted. If both are supplied, they must agree. |
| `DELETE /{id}` | `sequences.manage` | Remove an unused counter using `expected_version`. The scope can be configured again after deletion. |
| `POST /preview-number` | `sequences.view` | Format the next value without advancing the counter. Preview is advisory. |
| `POST /generate-number` | `sequences.manage` | Allocate a number for a caller-managed sequence. Send a nonempty `Idempotency-Key` header to replay the response on retry. Reusing the key with a different payload in the same scope returns 409. |

A stale version, an exhausted counter, or an attempt to rewind or move an advanced counter returns 409. When a definition starts above 1, the module treats prior values as reserved. Historical soft-deleted rows retain their reserved scope.

## Periods and formatting

- Yearly periods use `YYYY`. Monthly periods use `YYYY-MM`. Infinite counters have no period value.
- Create, update, preview, and generation accept a civil `at_date` in `YYYY-MM-DD` format. An explicit nonempty `period_value` takes precedence. Create, preview, and generation use the workspace civil date when neither field selects a bucket.
- An update without a bucket selector preserves the stored bucket. An explicit null `period_value` selects the bucket for `at_date` or the workspace civil date. When the period type changes and the stored value does not fit the new type, the same date rules select the new bucket. Infinite counters use a null bucket. These changes remain subject to the advanced-counter guard.
- On create, omitted affixes use the configured defaults. An explicit empty or null prefix or suffix clears that affix. An update preserves omitted affixes. Preview and generation use stored affixes when a definition exists.
- Use `padding` for the minimum digit count. Prefix and suffix can include `{TENANT_ID}`, `{ORG_ID}`, `{DOC_TYPE}`, and `{PERIOD}`. Optional caller-supplied scalar tokens have distinct names and can fill additional placeholders.
- Invoice, Payment, Payment Reversal, Finance journal, and Expense workflows use tenant-wide counters because their document numbers are unique across the tenant. Allocation continues from the highest stored branch counter in that document type and period. An active legacy definition still controls formatting for its branch and period. The document owner checks existing numbers before accepting a candidate.

## Installed data

Before rollout, drain workers running the previous branch-local allocator. Review any legacy definitions with a missing or malformed calendar period and determine the intended bucket from the business records. An unused definition can be assigned the correct period through the update API. Where only the period type label was inconsistent with the stored scope, the label can be corrected in place while keeping the counter. Existing document references remain the source of truth during rollout.
