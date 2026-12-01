# Audit module

The Audit module owns immutable audit-event storage, validation, sanitization, authorization, scoped reads, and the read-only API/UI projection. It does not infer business events from arbitrary model changes.

## Writing an event

Feature modules depend on `AuditRecorderInterface` and append required audit evidence inside the transaction that changes the business record. The active tenant, organization unit, user, impersonator, and request context are resolved by the Audit module. For HTTP activity, the audit request ID uses the same server-generated correlation ID as the API response.
Trusted background jobs and integrations use `SystemAuditEventData`; they must provide a valid tenant scope, while the Audit module validates any organization-unit ownership before append. Authenticated events snapshot the guard, provider, application, impersonator, and request context from trusted accessors.

Use `recordSystem()` only for trusted jobs or integrations without an authenticated user. System scope identifiers are validated before append.

`producerKey` is an optional producer deduplication key. The Audit module derives a tenant-and-module-scoped SHA-256 fingerprint and rejects duplicate producer events, while identical keys in different tenants remain independent.

## Centralized, Configurable Sanitization and Validation System

The Audit module provides a centralized, decoupled architecture for event validation and payload sanitization adhering to SOLID, DRY, and KISS principles:

- **Zero Magic Values**: All validation checks (`AuditValidationCheck`) and sanitization checks (`AuditSanitizationCheck`) are defined via PHP Backed Enums.
- **Independent Configuration**: Every single check can be independently enabled or disabled via `config/audit.php` and environment variables.
- **Global Toggles**: Master switches (`audit.validation.enabled` and `audit.sanitization.enabled`) allow globally bypassing validation or sanitization when needed (e.g. specialized bulk replay pipelines).
- **Graceful Polymorphic Types**: Supports `BackedEnum`, `UnitEnum`, `DateTimeInterface`, `JsonSerializable`, `Stringable`, arrays, and scalars. When allowed-types check is relaxed, arbitrary objects serialize gracefully.
- **Encoding Defense**: Automatically sanitizes malformed UTF-8 characters prior to JSON serialization, preventing unhandled `JsonException` during audit recording.
- **Timezone Drift Protection**: Guarantees UTC normalization during cursor pagination encode/decode cycles regardless of local server or client timezone offsets.

### Validation Checks (`audit.validation.checks.*`)

- `event_name`: Canonical lowercase dot/hyphen/underscore identifier format and max length.
- `event_category`: Membership in canonical `AuditEventCategory` enum.
- `source_module`: Canonical module identifier format and max length.
- `subject_type`: Canonical subject type identifier format.
- `subject_id`: Required non-empty subject identifier and max length.
- `subject_reference`: Optional reference string max length.
- `source_type`: Optional source type identifier format.
- `source_id`: Optional source identifier max length.
- `source_reference`: Optional source reference string max length.
- `source_co_presence`: Enforces that `source_type` and `source_id` are provided together and that `source_reference` requires a source identity.
- `producer_key`: Optional producer deduplication key length limit.
- `platform_actor_type`: Membership in canonical `AuditActorType` enum.
- `platform_actor_identity`: Platform actor ID and name presence.
- `platform_actor_lengths`: Length bounds on actor guard, provider, and application ID.
- `platform_impersonator`: Enforces positive integer for impersonator user ID.
- `system_actor_type`: Enforces non-user actor type for system events.
- `system_actor_identity`: System actor ID and name presence.
- `system_tenant_scope`: Enforces positive integer for system event tenant ID.
- `system_organization_scope`: Enforces positive integer for system event organization-unit ID.
- `system_application_id`: System event application ID length limit.
- `ownership_tenant_exists`: Validates target/system tenant existence in tenant directory.
- `ownership_organization_scope`: Validates organization unit belongs to target tenant.

### Sanitization Checks (`audit.sanitization.checks.*`)

- `redact_sensitive_keys`: Recursively detects and masks configured sensitive keys (`password`, `token`, `secret`, `card_number`, etc.) with `[REDACTED]`.
- `max_depth`: Enforces maximum payload nesting depth (`audit.payload.max_depth`).
- `max_items_per_level`: Enforces maximum array items per level (`audit.payload.max_items_per_level`).
- `max_string_length`: Enforces maximum length for individual string values (`audit.payload.max_string_length`).
- `allowed_types`: Whitelists permitted data types (scalars, arrays, enums, dates, serializable objects, null).
- `max_payload_size`: Enforces total JSON-encoded payload byte size (`audit.payload.max_json_bytes`).
- `tag_string_type`: Validates that each tag is a string.
- `tag_length`: Enforces maximum tag character length (`audit.payload.max_tag_length`).
- `tag_count`: Enforces maximum number of unique tags (`audit.payload.max_tags`).
- `sanitize_encoding`: Normalizes UTF-8 encoding across all string values to prevent JSON serialization errors.

## Data rules

- Audit rows are append-only; application update/delete APIs do not exist.
- Historical rows intentionally have no foreign keys so actor/scope snapshots survive source-record deletion.
- Payload keys configured as sensitive are redacted recursively before persistence and when older records are shown.
- Payload depth, item count, string length, tag count, and encoded size are bounded.
- `occurred_at` records the business event time; `recorded_at` records append time.
- Tenant readers see tenant events in the active organization unit. `audit.logs.view_tenant` extends access to all tenant events for that tenant, including events without an organization unit.
- Platform readers with `platform.audit.view` see tenant and platform events. Filtering by a tenant includes platform events targeting that tenant.
- Changes, metadata, producer keys, and request context require `audit.logs.view_sensitive`.
- Platform readers require `platform.audit.sensitive.view` to see the same protected fields.

## Event categories

Use the canonical values from `AuditEventCategory`; feature modules must not invent category strings.

- `authentication`: sign-in, sign-out, credential, and session events
- `authorization`: role, permission, and access-decision events
- `administration`: platform or tenant control-plane administration
- `configuration`: application and reference configuration changes
- `data`: material business-data changes that do not fit a narrower category
- `financial`: accounting, billing, settlement, and payment events
- `inventory`: stock and inventory-control events
- `security`: security posture, domain enforcement, and lifecycle enforcement events
- `workflow`: business process transitions
- `system`: infrastructure and system-operation events

## Current event producers

- Auth: organization-unit context switches (`SwitchOrganizationUnitService`)
- Configuration: configuration value mutations and platform transfer imports (`ConfigurationEntryService`, `ConfigurationTransferService`)
- Invoice: invoice WhatsApp share events (`InvoiceWhatsAppShareService`)
- OrganizationUnit: organization-unit lifecycle and access changes (`OrganizationUnitAuditService`)
- Purchase: `purchase.fast_purchase.completed` and purchase workflow transitions (`FastPurchaseService`, `PurchaseAuditService`)
- ReferenceData: catalog entry mutations (`AbstractCatalogService`)
- Tenant: tenant lifecycle, onboarding, plans, subscriptions, documents, domains, and health events (`CreateTenantService`, `UpdateTenantService`, `ExpireTenantsService`, `TenantLifecycleService`, `TenantDocumentService`, `TenantDomainService`, `TenantOnboardingService`, `TenantPlan*Service`, `TenantSubscriptionLifecycleService`, `PlatformTenantHealthService`)
- User: user security/lifecycle and platform operator events (`UserAuditService`, `PlatformOperatorService`)

Additional modules must emit events from their own application services at confirmed business transition points. Do not add generic model observers or Audit-owned business inference.

---

## Author & Maintainer

- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** [kasunvmail@gmail.com](mailto:kasunvmail@gmail.com)
- **Phone:** [+94713525253](tel:+94713525253)
