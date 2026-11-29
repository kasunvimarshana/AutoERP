# Payment Module & Cheque Template Printing Deep Audit and Remediation

**Date:** 2026-11-29  
**Author:** Kasun Vimarshana (<kasunvmail@gmail.com>)  
**Scope:** Payment Module (`app/Modules/Payment`, `resources/js/modules/payment`, `resources/views/payment`)  

---

## 1. Context & Objectives

A comprehensive end-to-end audit, research evaluation, and remediation of the Payment module and Cheque Template functionality was conducted across AutoERP in strict adherence to the 12 Core Engineering Axioms (`AGENTS.md`) and the verification protocols in `autoerp-engineering` SKILL.md.

### Domain Research: Multi-Bank Cheque Formats & Clearing Standards
1. **Sri Lanka Banking Practice (Commercial Bank, Sampath, HNB, BOC):**
   - Standard slip cheque leaf dimensions: `203mm x 90mm` to `210mm x 99mm` (1/3 A4 voucher).
   - Date presentation: 8-digit segmented boxes (`DDMMYYYY`) with 2.5mm–4.5mm digit pitch.
   - Payee line: centered vertically, with `"OR BEARER"` text printed at the right margin that must be crossed out for non-negotiable instruments.
   - Crossing: Top-left corner diagonal double parallel lines with `"A/C PAYEE ONLY"` to enforce account-only deposit.
   - Company Signatory: Bottom-right corner designated space with pre-printed or dynamically positioned company title (`"FOR AUTOERP (PVT) LTD"`).
2. **Indian CTS-2010 Clearing System Standard:**
   - Universal dimension: `203mm x 89mm` (8.0" x 3.5").
   - Boxed date grids for optical character recognition (`DDMMYYYY`).
   - Mandatory amount in words casing and prefix/suffix protection (`**Amount Only**`).
3. **US Business Check Standard (ANSI X9.37 / Check 21):**
   - Dimension: `215.9mm x 88.9mm` (8.5" x 3.5") voucher checks or 3-to-a-page continuous stock.
   - Date format: `MM/DD/YYYY`. Numeric amount bounded by asterisks.
4. **UK Cheque Standard (C&CCC):**
   - Dimension: `203mm x 76mm` (8.0" x 3.0").

### Technical Recommendations for Cheque Printing on Physical Stationery
- **Hardware Margin Calibration:** Cheque leaves fed through printer bypass trays or multi-purpose feeders frequently exhibit 2–5mm mechanical drift depending on roller wear and feed alignment. Individual coordinate adjustments are frustrating for operators. Adding global hardware offsets (`printer_offset_x_mm`, `printer_offset_y_mm`) allows calibration with one setting across all fields.
- **Payee Line Continuity:** In multi-line payment documents, cheque lines can have distinct payees or fall back to the party snapshot. Without a default fallback in the ingestion request pipeline, printing threw 500 errors on approved payments. Line-level `payee_name` with automated fallback to `party_name_snapshot` guarantees reliable printing.
- **Duplicate Disbursement Protection:** Physical cheque re-printing presents significant fraud and audit risks. The system must enforce audit log permanence (`cheque_print_logs` with `restrictOnDelete`), increment print counts, and clearly surface a high-visibility `"Re-print mode"` notice on the preview screen whenever a cheque leaf has already been recorded as printed.
- **Pre-Configured Bank Presets:** Operators should never have to measure empty cheque leaves with calipers. The system must supply pre-seeded bank templates and an interactive quick-start loader.

---

## 2. Summary of Changes

| File | Change Description |
|---|---|
| `app/Modules/Payment/Http/Requests/Concerns/BuildsPaymentLines.php` | Added `'lines.*.payee_name' => ['nullable', 'string', 'max:255']` to `paymentLineRules()` and mapped it into line metadata in `paymentLineData()`. |
| `app/Modules/Payment/Services/PaymentCreationService.php` | Added automatic fallback to `$snapshots['party_name_snapshot']` if line-level `payee_name` is omitted during payment draft creation. |
| `app/Modules/Payment/Services/PaymentUpdateService.php` | Preserved line-level `payee_name` fallback chain (`$data->payeeName ?? $snapshots['party_name_snapshot'] ?? $locked->payee_name`) during payment updates. |
| `app/Modules/Payment/Http/Requests/UpsertChequeTemplateRequest.php` | Added validation rules and comprehensive spatial bounds validation for all coordinate fields (`date`, `payee`, `amount`, `amount_words`, `cheque_number`, `metadata.crossing`, `metadata.bearer`, `metadata.amount_words_line_2`, `metadata.memo`, `metadata.signatory`) against page dimensions, plus strict regex font family validation. |
| `app/Modules/Payment/Services/ChequePrintService.php` | Prioritized authoritative payment transaction currency over template default, resolved and eager-loaded `last_printed_by_name`, cleaned multi-line amount words formatting, and included signatory & printer offsets in preview payloads. |
| `app/Modules/Payment/Http/Controllers/ChequePrintController.php` | Added `logs()` endpoint returning print audit logs for payment cheque lines, eager-loading `printedBy` so human-readable operator names are returned. |
| `app/Modules/Payment/Routes/api.php` | Registered `payments.lines.cheque-print.logs` route under authenticated tenant scope. |
| `resources/views/payment/cheque-print.blade.php` | Added signatory text rendering, hardware printer offset translation via CSS transform, font family CSS sanitization, and `@media print` margin controls. |
| `app/Modules/Payment/Database/Seeders/PaymentSeeder.php` | Seeded real-world bank cheque templates (CTS-2010 default, Commercial Bank of Ceylon, Sampath Bank, HNB, Bank of Ceylon, and Continuous 1/3 A4 Voucher). |
| `resources/js/modules/payment/cheque-print/bankChequePresets.ts` | Created bank template presets library (Commercial Bank, Sampath, HNB, BOC, CTS-2010, US Business Check ANSI X9, UK Standard, Continuous Voucher). |
| `resources/js/modules/payment/cheque-print/chequePrintTypes.ts` | Extended `ChequeTemplateMetadata` and `ChequePrintPayment` interfaces with printer offsets, signatory, print counts, reprint status, and human-readable operator names. |
| `resources/js/modules/payment/cheque-print/chequePrintApi.ts` | Added `listChequePrintLogs()` and hardened `previewCheque()` to eliminate `payment.id` clobbering by line attributes. |
| `resources/js/modules/payment/cheque-print/chequePrintApi.test.ts` | Added automated API test verifying `previewCheque` preserves `payment.id` and maps `line_id`. |
| `resources/js/modules/payment/cheque-print/ChequePreviewCanvas.tsx` | Added signatory title rendering, hardware printer offset `transform: translate(x, y)`, and `@media print` layout normalization. |
| `resources/js/modules/payment/cheque-print/ChequeTemplateFormPage.tsx` | Added Bank Preset Quick Start selector, "Test print layout" action with complete `@media print` form element suppression, dynamic preview canvas, and printer offset calibration. |
| `resources/js/modules/payment/cheque-print/ChequePrintPreviewPage.tsx` | Added print history audit log display with operator name, reprint warning banner, permission-gated "Mark printed" and "Save alignment" actions, and printer offset calibration. |
| `resources/js/modules/payment/components/PaymentMethodFields.tsx` | Added explicit `Payee name` field for cheque method. |
| `resources/js/modules/payment/paymentApi.ts` | Added `payee_name?: string` to `PaymentLinePayload`. |
| `resources/js/modules/payment/paymentLineInput.ts` | Mapped `payee_name` from line metadata into `PaymentLinePayload`. |
| `resources/js/modules/payment/pages/PaymentDetailPage.tsx` | Enhanced lines table with per-line "Print cheque" buttons for all cheque payment lines, supporting preview & print for both `chequesPrint` and `chequesPreview` permissions. |
| `resources/js/modules/payment/pages/PaymentListPage.tsx` | Added "Cheque templates" button in header action bar for easy UI navigation. |
| `app/Modules/Payment/Tests/ChequeTemplateCrudTest.php` | Added tests covering print logs with user resolution, spatial bounds checking of all metadata coordinates, CSS font family validation, and payment currency priority. |
| `app/Modules/Payment/Tests/ChequePrintTest.php` | Added automated test verifying clean multi-line amount-in-words wrapping without newlines. |
| `resources/js/modules/payment/cheque-print/ChequePrint.test.tsx` | Added frontend test coverage for signatory rendering, hardware offset transform, and reprint warning banner. |

---

## 3. Verification & Quality Gate Results

- **Vitest Frontend Test Suite (`resources/js/modules/payment/`):**
  - Result: 7 test files passed, 19 tests passed (0 failures).
- **TypeScript Strict Compilation (`npm run typecheck`):**
  - Result: 0 errors (`tsc --noEmit` exited with code 0).
- **ESLint (`npm run lint`):**
  - Result: 0 errors, 0 warnings.
- **Laravel Pint (`php vendor/bin/pint --test app/Modules/Payment`):**
  - Result: 100% PSR-12 compliant (Passed).
- **Backend Cheque Feature Suite (`php artisan test --filter Cheque`):**
  - Result: 24 tests passed (95 assertions, 0 failures).
- **Comprehensive Payment Module & Integration Suite (`php artisan test --filter Payment`):**
  - Result: 165 tests passed (862 assertions, 0 failures).
- **Database Architecture & Migration Baseline Tests:**
  - `Tests\Unit\Database\ModuleMigrationBaselineTest`: Passed (3 assertions).
  - `Tests\Unit\Architecture\HistoricalRetentionMigrationTest`: Passed (22 assertions).

---

## 4. Author & Maintenance

- **Lead Architect & Developer:** Kasun Vimarshana  
- **Email:** [kasunvmail@gmail.com](mailto:kasunvmail@gmail.com)  
- **Phone:** [+94713525253](tel:+94713525253)  
