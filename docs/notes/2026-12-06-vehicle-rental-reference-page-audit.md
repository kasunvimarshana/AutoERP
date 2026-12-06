# Vehicle Rental reference page audit

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

Reviewed all five pages of the original scan in the local workspace against branch head `7d53a3004`. The scanned transactions provide examples for report behavior. The application reads its own posted records and evidence.

| Reference | Evidence and outcome |
| --- | --- |
| Page 1 | The notes request typed owner bill costs and deductions, one payment for multiple vehicles, cash and cheque handling, cheque printing, a payments report, and insurance and licence entry during vehicle creation. The Payment workflow and owner statements already handle multi-bill settlement. The new voucher register shows each voucher once and links to the existing Payment and cheque layout. Optional compliance entry now saves both records with the vehicle. |
| Page 2 | The vehicle statement shows 327,500.00 in rent, 29,250.00 in overtime, and 1,840.00 in other charges, which total 358,590.00. A payment of 358,040.00 and a 550.00 deduction reduce that period's movement to zero. The printed opening field is blank and the closing label says overpaid. AutoERP calculates the balance brought forward from recorded activity, labels a verified zero balance as settled, and shows signed deductions and their type. |
| Page 3 | Six bills total 1,180,000.00. The settlement voucher and the listed deductions total 968,949.00 and 211,051.00 respectively, reducing the displayed period movement to zero. The voucher prints only one vehicle, and the repair section mixes repair, withholding, and other deductions. AutoERP shows the owner's recorded code and name, the single voucher, each supported allocation, and the recorded adjustment type. Vehicle attribution follows allocations and their source documents. |
| Pages 4 and 5 | Both photographs show the same printed licence page, with the same expiry rows and a blank generated date. Both also contain blank names. AutoERP shows one selected policy or licence row per vehicle, with the generation date and current ownership snapshots when available. It keeps Rental lessor evidence and vehicle ownership evidence separate. Insurance uses its own policy documents. |

The generated voucher PDF revealed that the shared report layout set page margins to zero in the server renderer. A larger fixture also produced a footer-only page. The layout now preserves the configured margins and reserves space for the footer. The report header identifies the workspace currency, and each voucher row identifies its recorded currency.

## Remaining source evidence

The scans contain incomplete opening and ownership fields and give limited voucher allocation detail. Verified historical balances and per-vehicle attribution require the original opening entries, posted documents, and payment allocations. Insurance and licence errors already stored in the application remain visible as evidence needing review.
