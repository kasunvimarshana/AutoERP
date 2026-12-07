# Preserve reviewed attendance when punches arrive late

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

A late clock-out previously changed a manager's reviewed total from 420 to 540 minutes. The calculation discarded the current adjustment while the audit entry continued to report it.

- `AttendanceRegularizationService.php`, `AttendanceCalculationEngine.php`, and `hr_attendance_manual_overrides` keep the active direct adjustment linked to its immutable history entry. Punches continue to be stored and linked. New applicable punches advance the attendance record version so managers can review current evidence before changing the result.
- Managers can use the recorded punches or approve a subsequent regularization to supersede the adjustment in an open period. The attendance write lock, tenant and workspace checks, current version, and a recorded reason govern recalculation. Finalized records remain closed.
- `AttendanceManagementPage.tsx` and `AttendanceAdjustmentHistory.tsx` display civil attendance dates, precise minutes, recorded punches, and the manager's paginated adjustment history. The daily attendance list stacks on small screens. The review and adjustment forms use the shared keyboard-accessible dialogs and controls. The manager permission protects adjustment reasons and actor details.

The workflow preserves recorded hours and review decisions as separately attributable evidence. Workforce recordkeeping and time approval guidance informed that design. [U.S. Department of Labor recordkeeping guidance](https://www.dol.gov/agencies/whd/fact-sheets/21-flsa-recordkeeping), [Oracle Time and Labor implementation guide](https://docs.oracle.com/en/cloud/saas/human-resources/faitl/implementing-time-and-labor.pdf#page=260)

## Upgrade behavior

Apply the additive migration before using this workflow. The active adjustment marker is set on new direct adjustments. Older records and audit entries keep their existing values. Review any legacy record that already appears inconsistent against its available punch and adjustment history. After managers use this workflow, retain the marker table if rolling application code back.

## Verification

The original regression reproduced a 120-minute difference. The focused SQLite and MariaDB tests verified late-punch preservation, version conflicts, manager permissions, approval of a subsequent regularization, workspace isolation, and rejection after period finalization. The broader MariaDB set passed 134 tests with 2,115 assertions. A disposable SQLite migration apply, rollback, and reapply preserved existing attendance records, punches, and adjustment rows. Chrome at 320 CSS pixels verified adjusting attendance, preserving the late punch, restoring keyboard focus, recalculating, and inspecting both audit entries.
