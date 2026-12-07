# Royal Car Care logo for 80mm receipts

## Reason

The Royal Car Care 80mm receipt should display the supplied crown and business name as a logo, with a white background suitable for a monochrome thermal printer. Other invoice layouts retain their company name headers.

## Changes

- Created `public/images/invoice/royal-car-care-thermal-logo.jpg` as a black-on-white version of the supplied logo. A JPEG avoids requiring the PHP GD extension when Dompdf embeds it.
- Created a separate `resources/views/invoice/layouts/thermal_royal_logo.blade.php` and a matching downloadable `pos_thermal_80mm_royal_logo.blade.php`. The logo replaces the company name in this variant only, at 48mm width within the 72mm receipt content area. Address and telephone remain below it. If the image is unavailable, the company name remains visible.
- The Blade embeds the local public image as a data URI so both browser print and Dompdf can load it without remote-image configuration.

## Verification

- `php artisan view:cache` compiled the Blade views successfully.
- A focused Dompdf render with the 48mm JPEG data URI succeeded and included an image in the PDF. The first PNG render failed locally because the PHP GD extension is not installed; the final JPEG render passed without GD.
- The JPG and separate Blade were copied to `C:/Users/Sadheera/Downloads/` for cPanel upload.

The new variant is separate from the active thermal view. It becomes active on the server when uploaded over `resources/views/invoice/layouts/thermal.blade.php`, alongside the image at `public/images/invoice/royal-car-care-thermal-logo.jpg`. Physical printing on the client's thermal printer remains to be verified.
