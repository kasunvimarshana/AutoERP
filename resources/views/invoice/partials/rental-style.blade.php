{{--
AutoERP Enterprise System

@author Kasun Vimarshana <kasunvmail@gmail.com>

Phone: +94713525253
--}}
<style>
    .rental-document { font-family: "DejaVu Sans", Arial, sans-serif; font-size: 10pt; line-height: 13pt; color: #172431; }
    .rental-print-identity { display: none; }
    .pdf-output .rental-print-identity {
        display: block; position: fixed; bottom: -17pt; left: 0; right: 0;
        font-family: "DejaVu Sans", Arial, sans-serif; font-size: 8pt; line-height: 10pt; color: #465967;
    }
    .rental-heading, .rental-parties, .rental-ledger, .rental-summary { width: 100%; border-collapse: collapse; }
    .rental-heading { border-bottom: 3px solid #185767; margin-bottom: 9pt; }
    .rental-document--owner .rental-heading { border-color: #77541f; }
    .rental-heading td { padding: 0 0 8pt; vertical-align: top; }
    .rental-heading td:first-child { width: 70%; }
    .rental-heading h1 { margin: 0 0 3pt; font-size: 20pt; line-height: 24pt; }
    .rental-document-number { font-size: 10pt; font-weight: bold; }
    .rental-status { text-align: right; font-size: 9pt; }
    .rental-lifecycle { background: #f7eed9; margin: 0 0 9pt; padding: 6pt 8pt; }
    .rental-parties td { width: 50%; padding: 7pt 10pt; vertical-align: top; background: #f3f6f8; }
    .rental-parties td + td { border-left: 4pt solid #fff; }
    .rental-parties h2 { font-size: 9pt; margin: 0 0 4pt; color: #465967; }
    .rental-references { margin: 8pt 0; font-size: 9pt; overflow-wrap: break-word; }
    .rental-context > div { display: inline-block; width: 48%; vertical-align: top; }
    .rental-section { font-size: 11pt; margin: 9pt 0 4pt; page-break-after: avoid; }
    .rental-ledger { font-size: 9pt; line-height: 12pt; }
    .rental-ledger tr { page-break-inside: avoid; }
    .rental-ledger thead { display: table-header-group; }
    .rental-ledger th { background: #e7f0f1; text-align: left; }
    .rental-document--owner .rental-ledger th { background: #f3ede1; }
    .rental-ledger th, .rental-ledger td { padding: 4pt; border-bottom: 1px solid #d9e0e6; vertical-align: top; }
    .rental-ledger .number { text-align: right; white-space: nowrap; }
    .rental-ledger .number .rental-note { white-space: normal; }
    .rental-lines th:first-child { width: 44%; }
    .rental-lines--tax th:first-child { width: 38%; }
    .rental-settlement { page-break-inside: avoid; }
    .rental-payments th:first-child { width: 35%; }
    .rental-lines td { overflow-wrap: break-word; }
    .rental-line-index { color: #4b5d6a; padding-right: 3pt; }
    .rental-note { font-size: 8pt; line-height: 10pt; color: #4b5d6a; margin: 2pt 0 0; }
    .rental-summary { margin: 12pt 0 0 auto; width: 65%; font-size: 9pt; line-height: 12pt; page-break-inside: avoid; }
    .rental-summary th, .rental-summary td { padding: 3pt 5pt; border-bottom: 1px solid #d9e0e6; }
    .rental-summary th { width: 66%; text-align: left; font-weight: normal; }
    .rental-summary .rental-total th, .rental-summary .rental-total td { font-weight: bold; }
    .rental-balance { background: #e7f0f1; }
    .rental-document--owner .rental-balance { background: #f3ede1; }
    .rental-summary .rental-balance th, .rental-summary .rental-balance td { font-size: 11pt; line-height: 14pt; font-weight: bold; padding: 7pt 5pt; }
</style>
