# HR roster break scope and editing

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings and changes

| Finding | Change | Files |
| --- | --- | --- |
| The list and detail views of a shared shift included other workspaces' break definitions. Attendance could also apply another workspace's break durations and paid status. | Scope displayed breaks to the current workspace and attendance calculations to the attendance record's workspace. Tenant-wide break definitions can apply in each workspace. | `HrShiftController.php`, `AttendanceCalculationEngine.php` |
| When several breaks shared the meal or general punch category, attendance used the first definition even when the punch clearly fell within a different scheduled window. | Use the break whose window contains the local break-out time when exactly one window matches. This supports windows across midnight. For unmatched or ambiguous punches, keep the existing first-break fallback and make its order deterministic. | `AttendanceCalculationEngine.php`, `HrShiftBreak.php` |
| Break detail and mutation routes could still reach breaks after their shift was deleted. | Resolve each break through a visible parent shift. Lock the parent before a write so the change and parent deletion cannot race. Keep the stored break records when the shift is soft-deleted. | `HrShiftController.php` |
| After switching shifts, a late response could show the previous shift's breaks. Several form labels were disconnected from their inputs. A narrow viewport put the row actions beyond the visible part of the break table. | Cancel requests when the selected shift changes. Show an explicit retry when loading fails. Use the shared form controls and keep each break's actions visible in a wrapping list. Document shift and break editing in the user guide. | `ShiftsAndBreaksTab.tsx`, `docs/hr-user-guide.md` |

## Verification

- The API and attendance regressions cover break visibility on a shared shift, different paid statuses for two meal windows, a window crossing midnight, obsolete parent routes, and retained break records. `ShiftManagementPhase1ATest.php`
- The browser-component regressions cover named form controls, break creation, and a late response discarded after switching shifts. `RosterSchedulerPage.test.tsx`
- The full PHP suite passed 1,731 tests and 18,534 assertions after the workspace scoping and parent lifecycle changes. The full frontend suite passed 848 tests before the responsive break list had its final layout.
- With scheduled-window matching included, the focused SQLite profile passed 121 tests and 1,786 assertions. The current roster suite passed seven tests and 150 assertions on SQLite and MariaDB, including the scheduled-window cases.
- Chrome used the production build and an isolated SQLite database to create a shift and a scheduled break, then edit the break with its current version. The form controls and break actions stayed visible within the dialog at 320 CSS pixels. The desktop layout at 1,440 pixels and the mobile layout were also reviewed visually.

## Historical records

The correction applies on new or permitted recalculations. Reconcile historical attendance for affected shared shifts against the originally applicable break schedule and payroll evidence before making any adjustment.
