# Payroll loan and salary advance deductions

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

An approved standard run and an approved supplementary run could both deduct a 15,000 salary advance. Payment derived the loan ID from the payslip explanation and allowed a deduction larger than the remaining balance. The balance was clamped to zero even as the repayment and paid total grew. Approval, disbursement, and cancellation also updated the loan without rechecking the current row under a lock.

- The new `payroll_payslip_loan_sources` table keeps the exact loan and version linked to each calculated deduction. The link uses same-tenant restrictive foreign keys. The model lets draft recalculation replace its links and retains links for approved, paid, and reversed statements.
- `PayrollCalculationEngine.php`, `PayrollPayslipItem.php`, and `PayRunExecutionService.php` store the source independently from the explanation. Approval and payment validate that every generated loan line has a matching source and that the loan still belongs to the employee. Payment checks the captured version and remaining balance before posting to Finance. A previously deducted installment is skipped when calculating another batch for the same pay period. A payout dated before disbursement cannot recover the loan. The final scheduled installment clears the exact remaining balance.
- `PayrollLoanService.php` serializes approval, disbursement, cancellation, and deduction on the loan row. It verifies the repayment state when reversing and keeps the repayment record. Reversals take adjustment and loan locks in the same order as posting.
- `PayrollLoanController.php`, `payrollApi.ts`, and `PayrollLoanManagementPage.tsx` send and validate the current loan version. Approval, cancellation, and disbursement use the shared dialogs and show a conflict when the record changes.
- The loan list follows server pagination, reports refresh failures, and shows the loan reference, details, and actions together on small screens. Repayment detail uses the payslip number and loads only when selected. The loan list exposes the employee identity fields needed for payroll.

## Upgrade behavior

Apply the additive migration before deploying this application version. Recalculate legacy drafts with loan or advance deductions to capture their sources. Reverse an approved legacy run with unlinked deductions and approve a replacement before payment. Existing paid runs keep their recorded repayment history and use their existing repayment records for reversal.

## Verification

The regression in `PayrollEngineTest.php` initially showed the same advance could be collected by both approved runs. The corrected path leaves the second run approved and stops it before Finance posting. The regression exercises missing-source validation, recalculation, and retrying a reversal. `PayrollApiTest.php` covers a missing loan version and stale disbursement and cancellation requests.

The disposable upgrade rehearsal applied, rolled back, and reapplied the source table while preserving a completed loan, its existing deducted repayment, and the paid payslip.

The loan workspace pass completed 20 focused SQLite tests with 269 assertions. The HR, payroll, and architecture MariaDB pass before the final loan-list changes completed 133 tests with 1,982 assertions. Chrome verified an older loan on the second page, an empty principal in the new application, keyboard focus after closing the dialog, a versioned disbursement through Laravel, and 320 CSS pixel reflow.
