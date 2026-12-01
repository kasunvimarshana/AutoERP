# Payment and cheque printing end-to-end audit

- **Author & maintainer** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Scope and findings

The audit started at `429b6a3bd`. It followed Payment registration, permissions, tenant and organization scopes, template CRUD and seeding, payment methods, draft creation and amendment, approval, posting, settlement, allocations, refunds, reversals, receipts, and the React printing workflow. It traced the shared payment entry points used by Purchase, Selling, Vehicle Rental, Vehicle Service, and Invoice, plus the Expense payment-method dependency and Finance posting path. The earlier cheque audit records supplied context. The findings below came from the active code and regression fixtures.

A read-only inspection of the configured local MariaDB instance found one tenant, zero payments, zero cheque lines and zero print logs. Six templates were active and none had a current calibration. Verification used isolated test data and a disposable MariaDB database. The changes use the existing schema.

| Finding | Resolution |
| --- | --- |
| Approval alone made incoming, cancelled and cleared cheque lines eligible for output. Payment Detail could link a different cheque line from the one the operator intended. | The shared eligibility check permits pending or issued lines on approved outgoing payments. API and per-line actions apply the same rule. |
| Preview access could produce an unmarked export, while an operator with preview access alone could not list layouts. | A permission-scoped print picker supplies active layouts. HTML preview carries a watermark. Both printable routes require print access and a current preview token. Print confirmation also checks access on the server. |
| The browser and PDF used different fonts, word wrapping, date spacing, and position calculations. Fields at zero coordinates could vanish and other fields could overlap, clip, or reach the clearing band. | Payment preview, PDF and HTML consume the same server-composed positions. PDF generation and text measurement use Dompdf. Configurable millimeter origins, widths, date pitch and printer offsets are checked against the page, other fields, and the bottom clearance. A single-page calibration PDF includes a 50 mm reference line. |
| Presets appeared to be calibrated layouts. A partial update could move an existing field beyond the page, and a seed rerun could overwrite a customized template. | Starting layouts require verification on the actual stock. Calibration belongs to a saved layout fingerprint and expires automatically when its render settings change. Template mutation validates the merged layout. Seeds insert missing records and preserve existing settings. |
| Template deletion lacked optimistic concurrency and could return a server error for a normal conflict. Promoting another default silently changed the previous default without advancing its version. | Deletes require the version and return a conflict for protected or stale rows. Default changes advance the affected versions. Shared templates can be copied into a workspace for local calibration. |
| A repeat confirmation could append a second audit row from the same screen state. Issued cheques did not always trigger reprint review. | Confirmation locks the payment, cheque line and template, then compares the preview token with the current state and history. Reprints require an acknowledgement for output and a reason when recorded. Logs use an immutable model and paginate in timestamp and ID order. |
| Figures could round away precision. Historical receipts could read mutable payment-method labels or fall back to unrelated records. | Physical output requires an exact currency amount and recorded cheque date. Receipts render from payment snapshots and exact decimal formatting. Legacy lookups apply tenant and organization scope through the Invoice reference contract and a Rental-owned reference resolver. |
| Payment methods exposed unversioned mutations, and cheque settlement could assign the incoming transition to an outgoing payment. | Method mutations require an expected version, with Expense supplying its own usage check. Cheque entry validates any explicit direction, and settlement offers Issue or Receive based on the payment direction. Non-draft payments retain their cheque identifiers and payees. |

## Bank and clearing research

| Source | Observed layout or rule | Design consequence |
| --- | --- | --- |
| **Bank of Ceylon, Sri Lanka** | The public education specimen shows a detachable left counterfoil, boxed day-first date at upper right, payee and words in the middle, figures on the right, and a lower signature and MICR area. | Measure coordinates from the detached leaf edge. Configure dates by digit pitch and reserve the bottom. The specimen identifies fields and their relative positions. [Sri Lanka Ministry of Education specimen](https://e-thaksalawa.moe.gov.lk/lcms/pluginfile.php/42815/mod_resource/content/4/Chapter%2001%20-%20E.pdf#page=13) |
| **State Bank of India** | A public CTS specimen identifies the date area, payment fields, and preprinted security elements. The Reserve Bank of India describes standardized field placement alongside bank-specific cheque designs. | Separate writing positions from bank stationery. Use a measured template for each leaf revision. [SBI specimen in the CBSE training text](https://cbseacademic.nic.in/web_material/Curriculum20/publication/secondary/411%20Banking_and_Insurance_X.pdf#page=17) · [RBI cheque design guidance](https://www.rbi.org.in/Scripts/PublicationsView.aspx?id=1862) |
| **Scotiabank, Canada** | The bank's specimen puts the serial above the date, figures at the right, the words in the middle, a memo below, and a clearing line along the bottom. A specimen includes preprinted fractional dollar wording. | The date origin differs from the serial origin. Treat a separate fractional box as a distinct stock requirement when evaluating international rollout. [Scotiabank annotated specimen](https://www.scotiabank.com/images/mcben/en/files_Welcome/3497.pdf#page=14) |
| **Commercial Bank of Ceylon, Hatton National Bank and People's Bank** | Commercial Bank describes accounting for outstanding cheques and prompt reporting of missing leaves. HNB and People's Bank give instructions about authorized signatures, matching figures and words, and controlling access to blank stock. Published terms give operating rules. | Confirm exact coordinates with an unused instance of each issued stock version. Keep signature and leaf custody within the organization's bank mandate. [Commercial Bank current-account terms](https://www.combank.lk/info/file/265/general-terms-and-conditions-accounts-of-customers-operations-and-transactions#page=8) · [HNB current-account terms](https://www.hnb.net/images/bank-downloads/general-terms-conditions/general-terms-conditions-english-version-2.pdf#page=5) · [People's Bank terms](https://www.peoplesbank.lk/terms-and-condition/) |

Sri Lanka's image-based CITS process depends on legible material fields and an undamaged MICR line. LankaPay recommends dark ink, durable printing, and avoiding alterations. Sri Lankan clearing guidance accepts English, Sinhala and Tamil. This implementation uses English amount wording and blocks text that the selected PDF font cannot render. The 16 mm minimum clearance is an application default. Measure the applicable stock and increase the band where its MICR or other restricted area extends farther. The evidence supports a configurable overlay on existing bank stationery. Public specimens establish field roles and rough placement. Production coordinates depend on the specific leaf, stock revision, printer and feed tray. [LankaPay cheque design](https://www.lankapay.net/en/learn-with-us/cheque-clearing-%28cits%29) · [LankaPay clearing and cheque writing guidance](https://www.lankapay.net/en/for-you/cheque-clearing-%28cits%29) · [CBSL Guide to Payment Services](https://www.cbsl.gov.lk/sites/default/files/cbslweb_documents/publications/guide_to_payment_services_in_sl.pdf#page=18)

Positive Pay is an example of a bank-side control that compares issuer-submitted details with the presented cheque. Enable it through the issuing bank when available. Treat local alteration and re-presentment procedures as bank-specific. RBI's CTS guidance asks customers to use a fresh leaf for changes to material details. LankaPay recommends avoiding alterations and describes different handling for re-presentable and non-representable returns. [RBI cheque clearing FAQ](https://www.rbi.org.in/SCRIPTs/FAQDisplay.aspx?Id=175) · [LankaPay return guidance](https://www.lankapay.net/en/for-you/cheque-clearing-%28cits%29)

Currency wording follows recorded payment precision. Omani rial amounts now use baisa for the fractional unit. [Central Bank of Oman currency guide](https://cbo.gov.om/Pages/Currency.aspx)

## Operator workflow and technical recommendations

1. Create a template for the bank leaf, stock revision, printer and tray. Enter the issuing bank and stock currency. Measure from the physical feed edge in millimeters. Use a saved layout or a shared starting point and record its dimensions, field widths and date pitch. Reflect any reserved space and preprinted fields on that leaf.
2. Save, download the calibration PDF and print one copy on plain paper at 100% with scaling disabled. Measure the reference line and overlay the print against the bank leaf. Verify the signature space, MICR clearance, field fit and feed orientation. Confirm calibration on the saved version.
3. Approve the outgoing payment and open the eligible cheque line from Payment Detail. Verify the amount, bank and physical leaf number, then open the print layout or download its PDF. Print one copy at actual size on the verified stock and inspect it before authorized signing and release. Confirm successful physical printing in AutoERP. Use the Payment lifecycle actions for Finance posting and settlement.
4. Reconcile issued and outstanding leaves to the bank statement. Track spoiled, lost and stopped leaves, including the bank's instructions for replacement or re-presentment. Keep cheque stock, signing authority and PDF access tightly controlled. Use bank-approved durable dark ink.

**Recommendation.** Keep this workflow opt-in. A calibrated overlay reduces transcription errors for recurring cheque payments. For routine disbursements where the bank supports a suitable electronic payment, use the electronic channel for easier reconciliation and lower physical custody risk.

**Next controls for higher-volume issuance.** Add a tenant-scoped drawer account and cheque-book register before enforcing uniqueness across payments. The key should be the bank account plus its leaf number. Capture an immutable snapshot of the exact PDF layout and a recorded print-attempt or spoil event when independent evidence of issuance is required. The current log records operator confirmation, and a downloaded PDF can be copied or printed again outside AutoERP. For non-English or international stock that requires a separate cents box, qualify the font and amount format against that stock before enabling it. A physical acceptance run remains required for each bank, printer and feed tray combination.

## API compatibility

- Template deletes and payment-method edits, activation, deactivation and deletes require `expected_version`.
- The cheque HTML endpoint serves a watermarked preview. The print endpoint serves the PDF inline, and the PDF export returns it as an attachment. Printable output and confirmation require a fresh `print_token` from the preview. An acknowledged reprint requires a reason when confirming the print.
- The stored date spacing value `metadata.date_letter_spacing` now represents the measured pitch between digit origins. Recalibrate existing boxed layouts using this measurement.
- Print history is paginated. Clients can read the `data` array and follow the included pagination metadata. Shared presets provide starting layouts, and workspace copies store their own calibration.

## Modified and created files

| Area | Files |
| --- | --- |
| Decimal formatting | `app/Modules/Core/Services/DecimalMath.php` |
| Payment contracts, DTO and seed | `app/Modules/Payment/Contracts/{PaymentMethodUsageInterface,PaymentReceiptAgreementReferenceInterface}.php`, `DTOs/UpdatePaymentData.php`, `Database/Seeders/PaymentSeeder.php` |
| Payment HTTP | `app/Modules/Payment/Http/Controllers/{ChequePrintController,ChequeTemplateController,PaymentMethodController}.php`, `Requests/{ChequePrintRequest,ListChequeTemplateRequest,ListPaymentMethodRequest,UpdatePaymentRequest,UpsertChequeTemplateRequest,UpsertPaymentMethodRequest}.php`, `Requests/Concerns/BuildsPaymentLines.php`, `Resources/{ChequeTemplateResource,PaymentResource}.php`, `app/Modules/Payment/Routes/api.php` |
| Payment persistence and workflows | `app/Modules/Payment/Models/{ChequeTemplate,Payment,PaymentLine}.php`, `Services/{AmountInWordsService,ChequeLayout,ChequePrintService,ChequeTemplateService,PaymentCapabilityService,PaymentMethodService,PaymentReceiptService,PaymentSettlementService,PaymentUpdateService}.php`, `Validators/PaymentValidationService.php` |
| Owning module adapters | `app/Modules/Expense/{Providers/ExpenseServiceProvider,Services/ExpensePaymentMethodUsage}.php`, `app/Modules/Invoice/{Contracts/InvoiceBalanceProviderInterface,Services/InvoiceBalanceProvider}.php`, `app/Modules/VehicleRental/{Providers/VehicleRentalServiceProvider,Services/RentalPaymentAgreementReference}.php` |
| Payment UI | `resources/js/modules/payment/cheque-print/{ChequePreviewCanvas.tsx,ChequePrintPreviewPage.tsx,ChequeTemplateFormPage.tsx,ChequeTemplateListPage.tsx,bankChequePresets.ts,chequePrintApi.ts,chequePrintTypes.ts}`, `pages/{PaymentDetailPage,PaymentMethodListPage}.tsx`, `paymentApi.ts` |
| Document output | `resources/views/payment/{cheque-print,receipt}.blade.php` |
| Regression tests | `app/Modules/Payment/Tests/{ChequePrintTest,ChequeTemplateCrudTest,PaymentCrudTest}.php`, `tests/Unit/Payment/AmountInWordsServiceTest.php`, `resources/js/modules/payment/cheque-print/ChequePrint.test.tsx` |

## Verification

| Command | Result |
| --- | --- |
| `php artisan test --compact --log-events-text <temporary-path>` | 1,680 passed, 17,118 assertions on SQLite. The full run included the migration baseline and historical-retention checks. |
| `php artisan test --compact --filter 'FinancePostingContractTest\|RentalMultiAgreementPaymentTest\|PaymentReceiptTest\|CoreModuleArchitectureTest'` | 18 passed, 153 assertions. |
| `php vendor/bin/phpunit -c phpunit.mysql.xml --filter 'AmountInWordsServiceTest\|CoreModuleArchitectureTest\|Cheque\|PaymentReceipt\|PaymentSettlement\|PaymentHardening\|PaymentCrud\|FinancePostingContract\|RentalMultiAgreementPayment\|ModuleMigrationBaseline\|HistoricalRetentionMigration'` | 86 passed, 411 assertions on the disposable MariaDB profile. |
| `npm test -- --maxWorkers=4` | 188 files and 822 tests passed. |
| `npm run typecheck`, `npm run lint`, `npm run build`, `php vendor/bin/pint --test` and `git diff --check` | Passed. |

The PDF regression checked the page count and the physical dimensions declared in the generated PDF. The operator workflow still needs an acceptance print with the actual stock and hardware.

- Repository [kasunvimarshana/AutoERP](https://github.com/kasunvimarshana/AutoERP)
