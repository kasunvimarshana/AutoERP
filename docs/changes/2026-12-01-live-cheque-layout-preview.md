# Live cheque layout preview and calibration

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context and objectives

Reviewed the Payment template list, create, copy and edit routes, the live sample and calibration PDF, and the payment-line preview through PDF output, print confirmation, history and reprint.

| Resolved finding | Change |
| --- | --- |
| The editor and PDF formatted different sample data. Date format and pitch, currency precision, amount affixes, wrapping, the clearing band and offsets could disagree. | The editor requests a sample from the same layout service that produces the calibration PDF. Sample requests validate the draft without writing records and return field geometry and fit errors. |
| The preview could clip at narrow widths, and printer offsets moved the whole preview. Pointer-only field selection did not lead to the control. | The responsive preview fits the available width, exposes 100% zoom and a 10 mm grid, and shades the clearing band. Field origins use the server coordinates. Keyboard and pointer selection focus the corresponding input, including options in collapsed sections. |
| The editor offered coordinates for the preprinted cheque number and omitted usable controls for some supported fields. Print styles could expose or size the editor as a cheque. | Removed the ineffective leaf-number controls while preserving stored legacy values. Exposed the optional placement controls and removed native browser printing from the workspace preview. The PDF remains the physical output. |
| Failed copy requests could leave a blank creation form. Preset changes could leave behind saved layout settings. | Added explicit source-load recovery and preset application that clears superseded layout settings. |
| Calibration download could use a different saved version than the one displayed, and confirmation was mixed with the save action. | The editor requests the saved version, separates download and confirmation, and offers a recovery action on a version conflict. Invalid sample geometry blocks calibration. |
| Template search could replace or suspend the active payment preview. Some errors were visible only in transient notifications, and edit and copy actions were missing from mobile template cards. | Search and preview load independently. The UI retains the selected layout, offers inline error recovery, resets state when the organization changes, and exposes mobile actions. Print actions report progress and refresh after stale-state errors. |

## Modified and created files

| Files | Change |
| --- | --- |
| `app/Modules/Payment/Routes/api.php`, `Http/Controllers/ChequeTemplateController.php`, `Http/Requests/PreviewChequeTemplateRequest.php`, `Http/Requests/UpsertChequeTemplateRequest.php` | Add the tenant-scoped sample endpoint, share layout validation and check calibration download versions. Request and controller paths are relative to the Payment module. |
| `app/Modules/Payment/Http/Resources/ChequeTemplateResource.php`, `Services/ChequeLayout.php`, `Services/ChequeTemplateService.php` | Return effective print fonts and the page geometry, preserve legacy stored positions, and support removing amount affixes. Service paths are relative to the Payment module. |
| `resources/js/modules/payment/cheque-print/ChequeTemplateFormPage.tsx`, `ChequePreviewCanvas.tsx`, `ChequeTemplateListPage.tsx`, `ChequePrintPreviewPage.tsx`, `chequePrintTypes.ts`, `chequePrintApi.ts` | Rework the editor, shared preview, template discovery and print workflow. Shortened paths are relative to the cheque-print directory. |
| `resources/css/app.css`, `resources/views/payment/cheque-print.blade.php` | Remove obsolete cheque styles from workspace printing. Clip PDF and HTML fields to the page and place the sample watermark in the reserved band. |
| `app/Modules/Payment/Tests/ChequeTemplateCrudTest.php`, `resources/js/modules/payment/cheque-print/ChequePrint.test.tsx` | Cover draft and saved layout parity, validation, version conflicts, keyboard field selection, calibration and preview retention during search. |

## Verification

| Command or environment | Result |
| --- | --- |
| `php artisan test --compact --log-events-text <temporary-path>` | 1,681 tests passed, 17,145 assertions on SQLite. |
| `php artisan test --compact --filter 'Cheque\|AmountInWordsServiceTest\|ModuleApiVersioningTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | Final focused SQLite run passed 41 tests and 276 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'Cheque\|AmountInWordsServiceTest\|ModuleMigrationBaselineTest\|HistoricalRetentionMigrationTest'` | Final MariaDB run passed 39 tests and 210 assertions on a disposable database. |
| `npm test -- --maxWorkers=6` | 188 files and 823 tests passed. |
| `npm test -- resources/js/modules/payment/cheque-print` | Final focused frontend run passed 8 tests in 2 files. |
| `npm run typecheck`, `npm run lint`, `npm run build`, `php vendor/bin/pint --test`, and `git diff --check` | Passed. |
| `markdownlint-cli2` on this record | Passed. |
| Chrome via Playwright at 1440 px and 390 px | Passed both browser runs. |

Chromium exercised the built app with an authenticated test workspace and a disposable SQLite database at desktop and mobile widths. It covered preset selection, draft validation and recovery, zero coordinates, keyboard field selection, fitting and zooming, template creation and shared-template copying, stale-edit recovery, calibration PDF download and confirmation, the Payment Detail link, template search, inline PDF and download, print confirmation, history and reprint with a reason.

**Verification gap.** Physical alignment still requires a test print against the actual bank stock, printer and feed tray. The browser can use a fallback font when the print font is unavailable on the device. The PDF carries the authoritative output.

- Repository [kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
