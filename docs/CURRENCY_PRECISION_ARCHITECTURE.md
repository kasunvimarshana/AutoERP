# Currency Precision & Financial Calculations Architecture

## Executive Summary & Architectural Evaluation

### The Core Problem
In enterprise resource planning (ERP) systems, inaccurate financial calculations or naive rounding lead to cumulative balance sheet drift, broken audit reconciliation, tax compliance failures, and legal liability. A frequent architectural pitfall in software engineering is treating money as a floating-point number (`float` / `double`) or enforcing a single project-wide blanket decimal precision (such as hardcoding 2 decimal places everywhere).

### Critical Evaluation: Project-Wide Configuration vs. Dynamic Per-Currency Precision

#### Why a Blanket Global Decimal Setting is an Anti-Pattern
Setting a single global configuration value (e.g., `APP_DECIMAL_PLACES=2` or `DECIMAL_PRECISION=3`) across an entire ERP is an architectural anti-pattern for international financial systems:

1. **Zero-Decimal Currencies (ISO 4217 exponent 0)**:
   - Examples: Japanese Yen (**JPY**), South Korean Won (**KRW**), Chilean Peso (**CLP**), Icelandic Króna (**ISK**), Vietnamese Dong (**VND**), Paraguayan Guaraní (**PYG**).
   - *Failure Mode*: A global 2-decimal setting forces fake minor units (`¥100.00` or `₩50,000.00`). Cashiers cannot handle cents that do not physically exist in circulating banknotes and coins. Legal invoices in Japan and South Korea mandate whole integer values.
2. **Three-Decimal Currencies (ISO 4217 exponent 3)**:
   - Examples: Kuwaiti Dinar (**KWD**), Bahraini Dinar (**BHD**), Omani Rial (**OMR**), Tunisian Dinar (**TND**), Jordanian Dinar (**JOD**).
   - *Failure Mode*: 1 Dinar is divided into 1,000 fils. Truncating or rounding to 2 decimal places destroys 10 fils per unit. Over thousands of billing lines or inventory dispatches, this results in significant financial leakage and unbalanceable general ledgers.
3. **Four-Decimal Currencies (ISO 4217 exponent 4)**:
   - Examples: Unidad de Fomento (**CLF**), Unidad de Valor Real (**COU**).
4. **Intermediate Commodity & Unit Pricing (Micro-rates)**:
   - Examples: Fuel retail (e.g., $3.459 per gallon/liter), telecommunication billing ($0.0015 per second), bulk raw materials ($0.0425 per bolt).
   - Intermediate unit costs and exchange rates require high scale (4 to 6 decimal places), whereas settlement balances require the currency's exact minor unit precision.

---

## The 4-Tier Dynamic Precision Architecture

To provide full dynamism, extensibility, and mathematical accuracy without rigid global constraints, AutoERP adopts a **4-Tier Currency Precision Architecture**:

```
┌─────────────────────────────────────────────────────────────┐
│ Tier 1: Authoritative Currency Catalog (Database Record)     │
│ `currencies.decimal_places` (0 to 8)                        │
└──────────────────────────────┬──────────────────────────────┘
                               │ fallback if null/unspecified
                               ▼
┌─────────────────────────────────────────────────────────────┐
│ Tier 2: Canonical ISO 4217 Minor Unit Directory             │
│ (PHP: EloquentCurrencyDirectory, JS: currency.ts)          │
│ Maps JPY->0, KWD->3, USD->2, EUR->2, etc.                   │
└──────────────────────────────┬──────────────────────────────┘
                               │ fallback if currency unknown
                               ▼
┌─────────────────────────────────────────────────────────────┐
│ Tier 3: Centrally Configured Tenant / Workspace Fallback    │
│ `localization.currency_decimal_places` in Configuration     │
│ SystemPreferences: workspace-wide fallback (default: 2)     │
└──────────────────────────────┬──────────────────────────────┘
                               │
                               ▼
┌─────────────────────────────────────────────────────────────┐
│ Tier 4: Computational & Persistence Decoupling              │
│ - Storage: Exact DECIMAL(20, 6) in MySQL / MariaDB          │
│ - Intermediate Math: BCMath string arithmetic (scale 6+)   │
│ - Settlement Quantization: DecimalMath::roundToCurrency()   │
│ - Display: formatMoney() & MoneyDisplay (UI)                │
└─────────────────────────────────────────────────────────────┘
```

### 1. Tier 1: Authoritative Currency Record
Every currency entity in `currencies` stores an explicit `decimal_places` column (ranging from `0` to `8`).
- Managed through the Reference Data module (`CurrencyCatalogService`, `UpdateCurrencyRequest`, `ReferenceDataPanel.tsx`).
- Administrators can inspect and tailor minor units if a country demonetizes its sub-units (e.g., cash rounding transitions) or if specialized business rules apply.

### 2. Tier 2: Canonical ISO 4217 Minor Unit Dictionary
When a new currency is registered or when an ad-hoc transaction references standard ISO 4217 alpha codes:
- The system automatically resolves canonical minor units (e.g., `JPY = 0`, `KRW = 0`, `KWD = 3`, `BHD = 3`, `OMR = 3`, `USD = 2`, `EUR = 2`).
- Both PHP (`EloquentCurrencyDirectory::ISO_4217_DECIMAL_PLACES`) and TypeScript (`ISO_4217_CURRENCY_DECIMAL_PLACES`) maintain matching standardized maps.

### 3. Tier 3: Centrally Configured Workspace Fallback
AutoERP provides a centralized configuration key in `Modules/Configuration`:
- **Key**: `localization.currency_decimal_places`
- **Scopes**: `GLOBAL`, `TENANT`, `ORG_UNIT`
- **Default**: `2` (Range: `0` to `8`)
- **Resolver**: `SystemPreferencesResolver::currencyDecimalPlaces`
If a custom currency has no ISO mapping and no explicitly configured decimal places, the tenant's configured default applies safely.

### 4. Tier 4: Separation of Intermediate Arithmetic, Settlement, and Display
- **Intermediate Storage & Computation**: In database columns (`DECIMAL(20, 6)`), unit prices, item quantities, exchange rates, and line totals preserve up to 6 decimal places. Intermediate multiplication and division use `DecimalMath` with scale 6 to 12. Floating-point numbers (`float`, `double`, `number`) are strictly prohibited in financial paths.
- **Settlement Quantization**: When finalizing invoices, payment allocations, credit note applications, or payroll disbursements, settlement totals are quantized using `DecimalMath::roundToCurrency($amount, $decimalPlaces, $mode)`.
- **Presentation Layer**: The frontend displays currency values using `formatMoney(amount, currency, decimalPlaces)` and `<MoneyDisplay />`. Zero-decimal currencies format cleanly as integers (e.g., `¥ 15,400`), while 3-decimal currencies format with full precision (e.g., `KWD 125.750`).

---

## Core Engineering Implementations

### 1. Arbitrary Precision BCMath Engine (`DecimalMath`)
Located at: `app/Modules/Core/Services/DecimalMath.php`

- **Zero Float Casting**: Implements string manipulation and BCMath arithmetic.
- **Configurable Rounding Modes**: Via `App\Modules\Core\Enums\RoundingMode`:
  - `HalfUp` (standard financial commercial rounding)
  - `HalfDown`
  - `HalfEven` (Banker's rounding, minimizing statistical bias in large financial batches)
  - `Ceil`
  - `Floor`
  - `Truncate`
- **Currency Rounding Method**:
  ```php
  public function roundToCurrency(
      string|int|float $value,
      int $decimalPlaces = 2,
      RoundingMode|int $mode = RoundingMode::HalfUp
  ): string
  ```
  Safely quantizes strings into the target minor units with exact decimal precision and sign preservation (no `-0.00`).

### 2. Reference Data Currency Directory
Located at: `app/Modules/ReferenceData/Services/EloquentCurrencyDirectory.php`

- Implements `CurrencyDirectoryInterface`:
  - `find(?int $currencyId, bool $lockForUpdate = false): ?array`
  - `findByCode(?string $code, bool $lockForUpdate = false): ?array`
  - `getDecimalPlaces(?int $currencyId = null, ?string $code = null): int`
  - `allActive(): array`
- **In-Memory Caching**: Caches loaded currencies by ID and code to eliminate repetitive database queries across high-volume ledger batch processes.

### 3. Words Formatter Hardening
Located at: `app/Modules/Invoice/Services/InvoiceAmountInWordsFormatter.php` and `app/Modules/Payment/Services/AmountInWordsService.php`

- Automatically senses minor units:
  - 0-decimal currencies (JPY, KRW): outputs `"One Hundred Thousand Japanese Yen Only"` (omits nonsensical `"and 00/100"` or `"and 00 cents"`).
  - 3-decimal currencies (KWD): outputs `"One Hundred Twenty-Five Kuwaiti Dinar and 750/1000 Only"`.
  - 2-decimal currencies: outputs `"One Hundred Fifty US Dollar and 25/100 Only"`.

### 4. Frontend Dynamic Presentation Engine
Located at: `resources/js/shared/utils/currency.ts`, `formatMoney.ts`, `decimal.ts`

- `resolveCurrencyDecimalPlaces(currency?: CurrencyLike | null, configuredFallback?: number): number`
  - Resolves `currency.decimal_places` first, standard ISO map second, and system fallback third.
- `formatMoney(value, currency, decimalPlaces)`:
  - Exact half-up rounding using string arithmetic.
  - Formats zero-decimal currencies without trailing decimal points (`¥ 10,000`, not `¥ 10,000.`).
  - Supports 3-decimal currencies without stripping third digits (`KWD 1.250`).
- `<DecimalInput maxFractionDigits={...} />`:
  - Adapts input validation dynamically to the currency's permitted decimal places.

---

## Guidelines for Developers & Reviewers

1. **Never use `floatval()`, `(float)`, or standard PHP `round()` on monetary balances.**
   Always use `DecimalMath::round()`, `DecimalMath::roundToCurrency()`, `DecimalMath::add()`, `DecimalMath::sub()`, `DecimalMath::mul()`, `DecimalMath::div()`.
2. **Never hardcode `2` as the scale in financial modules.**
   Obtain the currency's decimal precision via `CurrencyDirectoryInterface::getDecimalPlaces($currencyId, $code)` or inject `SystemPreferencesResolver` fallback.
3. **Database Schema Standard for Money Columns:**
   Always declare monetary amounts as `$table->decimal('column_name', 20, 6);`. This ensures future-proof headroom for multi-currency conversion, micro-pricing, and fractional tax distribution.
4. **Settlement vs. Intermediate Math:**
   Keep intermediate line calculations at full scale (6 decimals). Quantize to currency precision only at the ledger posting or invoice settlement boundary.
