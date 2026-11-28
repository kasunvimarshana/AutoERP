# Audit Module Deep Audit & Configurable Sanitization and Validation System

- **Date:** 2026-11-28
- **Author:** Kasun Vimarshana <kasunvmail@gmail.com>
- **Phone:** +94713525253
- **Repository:** https://github.com/kasunvimarshana/AutoERP

---

## 1. Context & Objectives

A comprehensive, end-to-end deep audit and architectural inspection of the Audit module and related lifecycle guardrails was conducted to evaluate system integrity, performance, reliability, and scalability. The primary objectives were:
1. Designing and implementing a centralized, configurable sanitization and validation architecture following SOLID, DRY, and KISS principles that permits every individual validation and sanitization rule to be independently enabled or disabled via configuration or programmatic in-memory overrides.
2. Resolving all uncovered bugs, edge-case vulnerabilities, and unhandled failure modes across the module.

Key enhancements and defect corrections:
1. **Circular Object Reference Detection in Sanitizer**: Previously, deeply nested circular object graphs would recurse up to a hard recursion limit of 64 before stopping. Implemented an object visitation stack (`spl_object_id`) that immediately detects circular object graphs and returns `[CIRCULAR_REFERENCE: <class>]`, eliminating redundant recursion and memory bloat.
2. **Resource and Closure Safety**: When payload sanitization allowed types check was disabled, passing PHP resources (streams) or Closures would cause unhandled recursion or crash `json_encode` / database persistence. Added explicit handling converting resources to `[resource: <type>]` and closures to `[Closure]`.
3. **`Arrayable` Protocol Support**: Extended `AuditPayloadSanitizer` to support Laravel models, collections, and DTOs implementing `Illuminate\Contracts\Support\Arrayable`, converting them via `->toArray()`.
4. **Encoding & Null-Byte Neutralization**: Enhanced string sanitization to strip null bytes (`\0`) and convert malformed bytes to safe UTF-8, protecting downstream databases and JSON encoders.
5. **Programmatic In-Memory Check Overrides**: Added `setValidationCheck()`, `setSanitizationCheck()`, and `resetOverrides()` to `AuditCheckConfigInterface` and `AuditCheckConfig`, enabling scoped runtime check manipulation without mutating global Laravel configuration.
6. **Strict Pagination Cursor Validation**: `EloquentAuditLogReader::decodeCursor` was hardened to validate base64 padding, enforce `json_decode` with `JSON_THROW_ON_ERROR`, and strictly verify that cursor `id` is a positive integer (rejecting negative IDs, zero, floats, and non-digit strings).
7. **Timezone Resolver Fault Tolerance**: `AuditQueryFactory` wraps `DateTimeZone` instantiation in try-catch to safely fallback to UTC when supplied with bad timezone strings.
8. **Optional Source Type Validation**: `AuditEventValidator` was updated so empty string/whitespace `sourceType` does not fail with "source type is required" when the field is optional.
9. **Resilient Tenant Snapshot in Audit Recorder**: `RecordAuditEvent` now falls back to `'Tenant #'.$tenant->tenantId()` when tenant record name is null, ensuring transaction recording does not crash on empty tenant names.
10. **Axiom 10 UI/UX Compliance**: Updated `AuditLogDetailPage.tsx` to never expose raw database IDs for Tenant, Organization Unit, or Actor when names are missing, formatting them as human-readable badges (`Tenant #ID`, `Organization #ID`, `Actor #ID`).
11. **Core Lifecycle Guardrail Test Assertion Fix**: Aligned exception message assertions in `tests/Feature/Core/BackdatedCrudSafetyTest.php` with updated exception messages in `Invoice` and `PaymentAllocation` models.

---

## 2. Modified & Created Files Summary

| File | Action | Purpose |
|---|---|---|
| `app/Modules/Audit/Constants/AuditValidationCheck.php` | Created | PHP Backed Enum defining canonical keys for all 22 audit validation checks (Zero Magic Values). |
| `app/Modules/Audit/Constants/AuditSanitizationCheck.php` | Created | PHP Backed Enum defining canonical keys for all 10 audit payload sanitization checks. |
| `app/Modules/Audit/Contracts/AuditCheckConfigInterface.php` | Created | Contract defining granular check querying, global toggles, in-memory overrides, and payload boundary accessors. |
| `app/Modules/Audit/Services/AuditCheckConfig.php` | Created | Centralized configuration service supporting independent check toggles, in-memory overrides, and container fallbacks. |
| `app/Modules/Audit/Config/audit.php` | Modified | Centralized configuration file declaring granular `validation.checks` and `sanitization.checks` with env mapping. |
| `app/Modules/Audit/Services/AuditPayloadSanitizer.php` | Modified | Configurable sanitization engine with cycle detection, `Arrayable`/resource/closure handling, and null-byte neutralization. |
| `app/Modules/Audit/Services/AuditEventValidator.php` | Modified | Configurable validation engine supporting independent enabling/disabling of each event integrity check. |
| `app/Modules/Audit/Services/AuditOwnershipValidator.php` | Modified | Enforces configurable validation for tenant existence and organization unit scope checks. |
| `app/Modules/Audit/Services/AuditQueryFactory.php` | Modified | Added safe `DateTimeZone` instantiation with automatic UTC fallback. |
| `app/Modules/Audit/Services/RecordAuditEvent.php` | Modified | Enhanced tenant snapshot fallback to prevent transaction crash on null tenant name. |
| `app/Modules/Audit/Repositories/EloquentAuditLogReader.php` | Modified | UTC normalization, strict cursor ID integer validation, and safe cursor date parsing. |
| `app/Modules/Audit/Data/AuditQueryData.php` | Modified | Added default parameter values to ease instantiation and eliminate `ArgumentCountError`. |
| `app/Modules/Audit/Providers/AuditServiceProvider.php` | Modified | Registered `AuditCheckConfigInterface` singleton and configuration binding. |
| `app/Modules/Audit/Http/Requests/Platform/ListPlatformAuditLogRequest.php` | Modified | Added FormRequest authorization check calling `PlatformAuditAuthorizationService::canView()`. |
| `app/Modules/Audit/Http/Requests/Platform/ViewPlatformAuditLogRequest.php` | Modified | Added FormRequest authorization check calling `PlatformAuditAuthorizationService::canView()`. |
| `app/Modules/Audit/README.md` | Modified | Documented centralized configurable sanitization and validation architecture and rules. |
| `resources/js/modules/audit/AuditLogDetailPage.tsx` | Modified | Rendered source module and source identifier; prevented raw ID exposure in compliance with Axiom 10. |
| `tests/Feature/Core/BackdatedCrudSafetyTest.php` | Modified | Aligned lifecycle immutability exception message assertions with model guardrails. |
| `app/Modules/Audit/Tests/AuditConfigurableSanitizationTest.php` | Created | Comprehensive tests verifying independent toggling of every sanitization check, cycle detection, and resource handling. |
| `app/Modules/Audit/Tests/AuditConfigurableValidationTest.php` | Created | Comprehensive tests verifying independent toggling of every validation check, global bypass, and in-memory overrides. |
| `app/Modules/Audit/Tests/AuditReaderTimezoneAndCursorTest.php` | Created | Tests for cursor decoding edge cases, invalid dates/IDs, timezone safety, and ownership check toggles. |

---

## 3. Verification & Quality Gate Results

### A. TypeScript Strict Typecheck
```
$ npm run typecheck
npm notice run typecheck
npm notice run tsc --noEmit
Passed (0 errors)
```

### B. ESLint Frontend Lint
```
$ npm run lint
npm notice run lint
npm notice run eslint resources/js
Passed (0 errors across all resources/js files)
```

### C. Backend Code Style (Laravel Pint)
```
$ php vendor/bin/pint --test
{"tool":"pint","result":"passed"}
Passed (0 PSR-12 violations)
```

### D. Database Migration Baseline Integrity
```
$ php artisan test --filter ModuleMigrationBaselineTest
PASS Tests\Unit\Database\ModuleMigrationBaselineTest
✓ module migrations form a one table per file baseline
Tests: 1 passed (3 assertions)
```

### E. Historical Retention Integrity
```
$ php artisan test --filter HistoricalRetentionMigrationTest
PASS Tests\Unit\Architecture\HistoricalRetentionMigrationTest
✓ status history migrations retain history when parent records are deleted
Tests: 1 passed (22 assertions)
```

### F. Audit Module Tests
```
$ php artisan test app/Modules/Audit
PASS Modules\Audit\Tests\AuditAuthorizationServiceTest (4 tests)
PASS Modules\Audit\Tests\AuditConfigurableSanitizationTest (15 tests)
PASS Modules\Audit\Tests\AuditConfigurableValidationTest (8 tests)
PASS Modules\Audit\Tests\AuditEventValidatorTest (7 tests)
PASS Modules\Audit\Tests\AuditPayloadSanitizerTest (4 tests)
PASS Modules\Audit\Tests\AuditPersistenceTest (3 tests)
PASS Modules\Audit\Tests\AuditQueryFactoryTest (1 test)
PASS Modules\Audit\Tests\AuditReaderTimezoneAndCursorTest (3 tests)

Tests: 45 passed (119 assertions)
Duration: 3.54s
```

### G. Lifecycle Immutability & Backdated Safety Test
```
$ php artisan test --filter BackdatedCrudSafetyTest
PASS Tests\Feature\Core\BackdatedCrudSafetyTest
✓ 13 passed (79 assertions)
```

### H. Frontend Vitest Suite
```
$ npx vitest run
Test Files: 182 passed (182)
Tests: 769 passed (769)
```

### I. Backend Modules Test Suite
```
$ php artisan test --testsuite=Modules
Tests: 1,191 passed (11,703 assertions)
```

---

## Author & Maintainer

- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** [kasunvmail@gmail.com](mailto:kasunvmail@gmail.com)
- **Phone:** [+94713525253](tel:+94713525253)
- **Repository:** [https://github.com/kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
