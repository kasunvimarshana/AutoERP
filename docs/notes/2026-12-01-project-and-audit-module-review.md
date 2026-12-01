# AutoERP project and Audit module review

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Review scope

The review began at `d8d07e2d2`. Project-wide checks covered 32 registered module providers, 1,236 versioned API routes, application bootstrap and middleware registration, the migration and history-retention baselines, dependency advisories, and the full PHP and React suites. All 1,236 route handlers and middleware chains resolved. The Audit review traced all four recorder methods, trusted caller context, the Audit migration and model, list and detail authorization in both realms, filter and cursor handling, sensitive projections, and all four React screens. Producer review included the Configuration, Auth, Tenant, User, Organization Unit, Purchase, Reference Data, and Invoice boundaries.

The Audit log is append-only evidence. Trusted producers create audit events. Tenant and platform readers use distinct list and detail routes. The API rejects mutation methods, and the model rejects edits and deletes. Configuration create, update, delete, and import provide explicit examples of business writes that append audit evidence.

## Findings

| Status | Area | Evidence |
| --- | --- | --- |
| Resolved | Audit writes | A job without an active tenant context could not append a valid organization-scoped event because the organization directory applied its tenant global scope. The recorder now establishes the validated tenant execution context. Request snapshots use the active request and its server-generated correlation ID. Console placeholders retain empty HTTP fields. |
| Resolved | Audit payloads | Acronym and header-style sensitive keys could survive redaction. Malformed UTF-8 keys could also fail JSON encoding. The write path normalizes keys and rejects normalization collisions. The authorized detail projection redacts historical payloads without changing persisted evidence. |
| Resolved | Audit reads | The tenant-wide query could include platform events targeting the same tenant. Tenant readers now stay within tenant-originated evidence. Platform readers retain access to both realms subject to platform permissions. List reads project summary columns, and the read routes set `Cache-Control: no-store, private`. |
| Resolved | Time and pagination | Offset-free values could be misread in a non-UTC PHP process, causing timestamps to shift and cursors to skip or repeat entries. The model interprets stored timestamps as UTC. Cursor decoding rejects invalid and overflow values, and date filters use independent civil boundaries across daylight-saving changes and skipped dates. |
| Resolved | Configuration integration | Platform changes to tenant settings omitted the tenant from the Audit event scope. A failed import summary audit write could also leave a committed import. Platform producers now supply the target tenant, and the global import writes its summary inside the transaction. |
| Resolved | Browser workflows | Tenant details could keep showing a loader after a failed read. Filter state could be lost between list and detail, a failed tenant lookup could widen the platform filter, and a tenant workspace switch could leave results from the previous scope mounted. The screens now show inline errors, allow retry, and retain applied filters in navigation. |
| Current defect | Windows verification wrapper | `scripts/verify-all.ps1` relies on `$ErrorActionPreference` to stop on native process failures. On Windows PowerShell 5.1 a native command returning exit code 7 reproduced continued execution. Review results use individually checked exit codes. |
| Current defect | Payroll route metadata | Forty-three Payroll routes inherit the same incomplete route name, `api.v1.payroll.`. Searches found no reverse-route caller. Laravel compiles the route cache and generates internal names for duplicates, and the Payroll URLs retain their paths. |
| Verification gap | Deployment | Production-sized query plans, staged business UAT, and the target environment's infrastructure and migration rehearsal require deployment evidence. Historical `recorded_at` values in MySQL-family databases also rely on a consistent database session timezone across writers and readers. |

Implementation and gate results are recorded in the [Audit remediation change record](../changes/2026-12-01-audit-module-end-to-end.md).
