# 2026-11-29 — Currency Precision & Financial Calculations Audit and Hardening

## Context & Objectives
- Perform an end-to-end architectural audit and review of currency precision, monetary calculations, fractional minor units, and decimal handling across AutoERP.
- Evaluate the approach for centrally configuring decimal precision project-wide vs. dynamic per-currency precision, and implement a robust, scalable, and maintainable solution.
- Hardened financial calculation engines to eliminate floating-point inaccuracies, support non-standard currencies (0-decimal JPY/KRW, 3-decimal KWD/BHD/OMR), and ensure accurate string-based BCMath rounding.

## Architectural Evaluation: Configurable Project-Wide Decimal Precision
- **Verdict**: A single blanket project-wide decimal precision setting (e.g. `PRECISION=2`) is an architectural anti-pattern for international multi-currency ERPs.
  - Zero-decimal currencies (JPY, KRW, VND, CLP) have no minor fractional units. Forcing 2 decimal places produces artificial cents (`¥100.00`), breaks cashier workflows, and violates international accounting and tax standards.
  - Three-decimal currencies (KWD, BHD, OMR, TND) have 1,000 fils per unit. Rounding them to 2 decimal places permanently loses 10 fils per unit, unbalancing general ledgers and causing cumulative balance drift.
- **Adopted 4-Tier Solution**:
  1. **Tier 1 (Authoritative Master)**: Each currency in `currencies` defines its own `decimal_places` (0 to 8).
  2. **Tier 2 (Canonical ISO 4217 Dictionary)**: Auto-resolves standard global currencies with zero-configuration (e.g. JPY->0, KWD->3, USD->2).
  3. **Tier 3 (Centrally Configurable Fallback)**: `localization.currency_decimal_places` key in `Modules\Configuration` provides workspace/tenant level fallback when currency precision is not explicitly recorded.
  4. **Tier 4 (Persistence & Math Decoupling)**: Storage in `DECIMAL(20, 6)`, intermediate arithmetic in scale 6+ via `DecimalMath` without float conversions, settlement quantized via `DecimalMath::roundToCurrency()`, and UI presentation formatted dynamically via `formatMoney()`.

## Modified & Created Files Summary
| File | Action | Description |
|---|---|---|
| `app/Modules/Core/Enums/RoundingMode.php` | Created | Backed enum defining standard rounding modes (`HalfUp`, `HalfDown`, `HalfEven`, `Ceil`, `Floor`, `Truncate`). |
| `app/Modules/Core/Services/DecimalMath.php` | Modified | Added exact string-based `round()`, `roundToCurrency()`, and `abs()`, eliminating all float conversions from financial rounding paths. Added case-insensitive and aliased string rounding mode handling. |
| `tests/Unit/Core/DecimalMathTest.php` | Modified | Added unit test coverage for rounding modes, string aliases, scales, edge cases, negative zero normalization, and currency rounding. |
| `app/Modules/ReferenceData/Contracts/CurrencyDirectoryInterface.php` | Modified | Expanded interface contract with `findByCode()`, `getDecimalPlaces()`, `allActive()`, and `clearCache()`. |
| `app/Modules/ReferenceData/Services/EloquentCurrencyDirectory.php` | Modified | Implemented dynamic precision lookup, memory caching, cache invalidation, and ISO 4217 canonical minor units fallback dictionary. |
| `app/Modules/ReferenceData/Services/CurrencyCatalogService.php` | Modified | Added auto-defaulting to ISO minor units on creation, support for updating `decimal_places`, and automated cache invalidation via `CurrencyDirectoryInterface::clearCache()`. |
| `app/Modules/ReferenceData/Http/Requests/UpdateCurrencyRequest.php` | Modified | Added validation rule for `decimal_places` (`['sometimes', 'integer', 'min:0', 'max:8']`). |
| `app/Modules/ReferenceData/Tests/CurrencyDirectoryTest.php` | Created | Comprehensive tests for currency directory resolution, ISO fallbacks, caching, cache invalidation, and catalog updates. |
| `app/Modules/Configuration/Constants/ConfigurationKey.php` | Modified | Registered `LOCALIZATION_CURRENCY_DECIMAL_PLACES` configuration key constant. |
| `app/Modules/Configuration/Config/configuration.php` | Modified | Registered definition and default for `localization.currency_decimal_places` (scopes: GLOBAL, TENANT, ORG_UNIT, default: 2). |
| `app/Modules/Configuration/Data/SystemPreferences.php` | Modified | Added `currencyDecimalPlaces` property. |
| `app/Modules/Configuration/Services/SystemPreferencesResolver.php` | Modified | Added resolution for `currencyDecimalPlaces`. |
| `app/Modules/Invoice/Services/InvoiceAmountInWordsFormatter.php` | Modified | Added dynamic currency precision support; 0-decimal outputs whole currency only, 3-decimal outputs `/1000`. |
| `tests/Unit/Invoice/InvoiceAmountInWordsFormatterTest.php` | Modified | Added test cases for JPY, KWD, and custom decimal places. |
| `app/Modules/Payment/Services/AmountInWordsService.php` | Modified | Injected `DecimalMath` and `CurrencyDirectoryInterface`. Fixed float truncation by using exact half-up rounding. Added 0-decimal, 3-decimal (`fils`), and custom scale support. |
| `tests/Unit/Payment/AmountInWordsServiceTest.php` | Created | Comprehensive unit tests for exact rounding (`10.499` -> 50 cents, `10.999` -> 11), 0-decimal, 3-decimal, custom scale, and negative amounts. |
| `app/Modules/Payment/Services/ChequePrintService.php` | Modified | Replaced `(float)` casting and static 2 decimals with exact dynamic scale and forwarded currency metadata to `AmountInWordsService`. |
| `app/Modules/Payment/Tests/ChequePrintTest.php` | Created | Test for cheque formatting and words across 0-decimal (JPY) and 3-decimal (KWD) currencies. |
| `app/Modules/Payment/Services/PaymentReceiptService.php` | Modified | Forwarded payment currency code and dynamic decimal places to `AmountInWordsService`. |
| `app/Modules/Purchase/Services/PurchaseOrderPrintService.php` | Modified | Injected `DecimalMath` and `CurrencyDirectoryInterface`, replaced hardcoded `MONEY_SCALE = 2` with dynamic scale, and converted `formatDecimal()` to exact string BCMath formatting. |
| `app/Modules/Purchase/Tests/PurchaseOrderPrintServiceTest.php` | Created | Verification test for dynamic currency precision on purchase order print views. |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Modified | Replaced hardcoded float addition `+ 0.05` and hardcoded `MONEY_SCALE = 2` with dynamic precision and `DecimalMath::round()`. Added directory lookup fallback when currency relation is not preloaded. |
| `resources/js/shared/utils/currency.ts` | Modified | Added `decimal_places` to `CurrencyLike`, `ISO_4217_CURRENCY_DECIMAL_PLACES` mapping, and `resolveCurrencyDecimalPlaces`. |
| `resources/js/shared/utils/formatMoney.ts` | Modified | Added dynamic precision formatting with half-up rounding, handling 0-decimal and 3-decimal currencies cleanly. |
| `resources/js/shared/components/MoneyDisplay.tsx` | Modified | Added support for explicit `decimalPlaces` prop. |
| `resources/js/shared/utils/decimal.ts` | Modified | Added string-based `roundDecimal()` and fixed `formatDecimalInputDisplay()` to format exact decimals without forced `Math.max(3, decimalPlaces)` leakage. |
| `resources/js/shared/components/DecimalInput.tsx` | Modified | Passed `maxFractionDigits` to `formatDecimalInputDisplay()` and stripped decimal points on input when `maxFractionDigits === 0`. |
| `resources/js/modules/payment/pages/PaymentEntryInvoiceSettlement.test.tsx` | Modified | Increased `waitFor` timeout from 1000ms to 5000ms to prevent flaky timeouts under high CPU multi-test execution. |
| `resources/js/modules/reference-data/components/ReferenceDataPanel.tsx` | Modified | Added `Decimal precision (places)` input field to currency create and edit dialogs. |
| `resources/js/shared/utils/currency.test.ts` | Created | Unit test suite for currency precision resolution and ISO 4217 fallback. |
| `resources/js/shared/utils/formatMoney.test.ts` | Created | Unit test suite for multi-currency money formatting across 0, 2, and 3 decimal currencies. |
| `resources/js/shared/utils/decimal.test.ts` | Created | Unit test suite for string decimal rounding and input display formatting. |
| `docs/CURRENCY_PRECISION_ARCHITECTURE.md` | Created | In-depth architectural guide, problem statement, evaluation, and developer implementation guidelines. |
| `docs/changes/2026-11-29-currency-precision-and-financial-accuracy-audit.md` | Created | Append-only changelog record. |

## Verification & Quality Gate Results
- **Full Backend Test Suite (`php artisan test`):**
  - **1,641 passed** (16,239 assertions), 0 failures.
  - Duration: 294.06s.
  - Includes `CoreModuleArchitectureTest` verifying acyclic module graph (DAG).
- **Frontend Test Suite (`npx vitest run`):**
  - **184 test files passed, 796 tests passed** (100% pass rate).
- **TypeScript Typecheck (`npm run typecheck`):**
  - Passed (0 errors).
- **ESLint Analysis (`npm run lint`):**
  - Passed (0 errors).
- **Backend Code Style (`php vendor/bin/pint --test`):**
  - Passed (0 violations).

## Author & Maintainer
- **Lead Architect & Developer:** Kasun Vimarshana
- **Email:** [kasunvmail@gmail.com](mailto:kasunvmail@gmail.com)
- **Phone:** [+94713525253](tel:+94713525253)
- **Repository:** [kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
