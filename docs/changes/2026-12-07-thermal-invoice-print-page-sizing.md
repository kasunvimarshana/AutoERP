# Thermal invoice print page sizing

- **Author:** Kasun Vimarshana
- **Email:** <kasunvmail@gmail.com>
- **Phone:** +94713525253

## Context and objective

Selecting the 80mm thermal layout rendered the receipt content inside an A4 print page. `InvoicePrintService` converted the selected layout to the legacy print enum, whose fallback for thermal paper is A4. Chrome then fitted that A4 page to the selected 80mm printer media, shrinking the receipt. The thermal layout also declared `80mm auto`, which is not a valid two-dimensional CSS page size.

## Changes

| File | Change |
| --- | --- |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Use the resolved layout's thermal CSS class, paper size, orientation, page size, and margins only when thermal paper is selected. Preserve legacy sizing for A4, A5, and continuous layouts. |
| `app/Modules/Invoice/Models/InvoiceLayout.php` | Provide a valid 80mm by 297mm fallback page size matching the PDF paper definition. |
| `resources/views/invoice/print.blade.php` | For thermal browser printing, set the page height from the rendered receipt height so short receipts do not use the full fallback length. |
| `app/Modules/Invoice/Tests/InvoicePrintServiceTest.php` | Check selected thermal output and unchanged A4 output. |
| `app/Modules/Invoice/Tests/InvoiceAuditAndHardeningTest.php` | Check the thermal page-size value. |

## Verification

| Check | Result |
| --- | --- |
| `php artisan test --compact --filter 'InvoicePrintServiceTest\|InvoiceAuditAndHardeningTest'` | 28 passed, 195 assertions before the browser-height adjustment. |
| Focused thermal, A5, and continuous tests after the final adjustment | 4 passed, 54 assertions. |
| Pint on the four changed PHP files | Passed. |
| PHP syntax checks and `git diff --check` | Passed. |

Physical printing on the client's XP-80C and 8.5-by-5.5 printer remains to be checked with each printer's matching media selected in Chrome. The PDF path retains its fixed 80mm by 297mm fallback page.

## Author and maintainer

- Lead Architect & Developer: Kasun Vimarshana
- Email: <kasunvmail@gmail.com>
- Phone: +94713525253
- Repository: <https://github.com/kasunvimarshana/AutoERP>
