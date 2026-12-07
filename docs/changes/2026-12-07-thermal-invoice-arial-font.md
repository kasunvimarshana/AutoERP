# Thermal invoice Arial font

## Reason

The 80mm receipt used Courier in the active Blade layout. The requested general receipt font is Arial, based on the supplied sample receipt.

## Changes

- Set the thermal receipt container in `resources/views/invoice/layouts/thermal.blade.php` to Arial with Helvetica and sans-serif fallbacks.
- Set the 80mm page class in `resources/views/invoice/print.blade.php` to the same font stack. Other print layout classes retain their existing styles.
- Created `C:/Users/Sadheera/Downloads/pos_thermal_80mm_arial.blade.php` from the previously supplied photo-style variant, changing its general font from Consolas to Arial. The Printed/By footer was subsequently reduced from 12px to 11px.
- Increased the marked metadata and item table text in the downloadable Arial Blade from 12px to 13px, subtotal/discount rows from 13px to 14px, and grand total from 15px to 16px. The Printed/By footer remains 11px.

## Verification

- `git diff --check` passed.
- `php artisan test --compact --filter=test_selected_thermal_layout_uses_80mm_page_without_changing_a4_print app/Modules/Invoice/Tests/InvoicePrintServiceTest.php` passed (1 test, 14 assertions).
- Verified the updated downloadable Blade contains the expected 13px, 14px, and 16px styles and retains the 11px Printed/By footer. No new PDF or physical print was generated for this size adjustment.

The client's physical printer output remains to be checked after deployment.
