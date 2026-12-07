# Thermal invoice footer trace

- **Author:** Kasun Vimarshana
- **Email:** <kasunvmail@gmail.com>
- **Phone:** +94713525253

## Context and objective

After selecting the 80mm thermal layout for an outbound service invoice, the receipt displayed its own thank-you and printed time followed by the A4 service footer. The thermal layout inherited the legacy A4 print classification even after its page dimensions were corrected. The thermal receipt needed one compact trace containing the local printed time, printing user, and copy type.

## Changed files

| File | Change |
| --- | --- |
| `app/Modules/Invoice/Services/InvoicePrintService.php` | Keep thermal layouts out of the outbound A4 branch and add a short, tenant-local printed time to the print context. |
| `resources/views/invoice/print.blade.php` | Omit the shared print footer for thermal layouts. |
| `resources/views/invoice/layouts/thermal.blade.php` | Show short printed time, user, and copy type together in the thermal footer, allowing long names to wrap. |
| `app/Modules/Invoice/Tests/InvoicePrintServiceTest.php` | Verify one thermal footer and the existing A4 service footer. |

## Verification

- Focused thermal, A5, continuous, and print-copy tests: 4 passed, 56 assertions.
- `php artisan test --compact --filter 'InvoicePrintServiceTest|InvoiceAuditAndHardeningTest'`: 28 passed, 203 assertions.
- Pint on the changed Invoice PHP files and `git diff --check`: passed.
- Physical 80mm printer output remains to be checked on the client's XP-80C.

## Author and maintainer

- Lead Architect & Developer: Kasun Vimarshana
- Email: <kasunvmail@gmail.com>
- Phone: +94713525253
- Repository: <https://github.com/kasunvimarshana/AutoERP>
