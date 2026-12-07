# HR follow-up audit, data integrity, and usability

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Context

This audit starts from `92bb994b4` and follows the HR provider and routes through workspace authorization, Eloquent queries, write services, the device adapters, payroll consumers, and the React workspaces. The earlier [HR audit and remediation](2026-12-07-hr-end-to-end-audit-remediation.md) records the preceding schema and workflow changes. This follow-up uses the existing schema.

## Resolved findings

| Area | Finding and correction | Affected files |
| --- | --- | --- |
| Attendance punches | The two-minute duplicate window could discard the start of a second valid session. The engine compares neighboring accepted punches and recognizes a new session when another punch separates the two. Ignored evidence remains available. | `AttendanceCalculationEngine.php`, `AttendancePhase3Test.php` |
| Attendance periods and anomaly scans | Managers could close future dates permanently. Closures now end by the current workspace date. Anomaly scans use a labeled date input and report the selected civil date, records scanned, and anomalies found. The UI shows finalized status and suppresses correction actions for finalized records. | `AttendancePeriodService.php`, `HrAttendanceAnomalyController.php`, `AttendanceManagementPage.tsx` |
| Attendance imports | Changing a file or pasted rows left the previous validation preview active. Edits now invalidate the preview, and the completion receipt reports the server's processed and skipped counts. | `AttendanceManagementPage.tsx`, `AttendanceManagementPage.test.tsx`, `hrApi.ts` |
| Employee employment status | The API supported suspension, leave, termination, and other transitions without a corresponding profile action. The profile now uses server-provided transitions, saves with a row version, and reloads the paginated audit history. Profile-only forms omit relation tabs, and optional details stay in memory while moving between sections during intake. | `EmployeeStatus.php`, `EmployeeStatusService.php`, `EmployeeController.php`, `EmployeeResource.php`, `HrEngineTest.php`, `EmployeeDetailPage.tsx`, `EmployeeEditPage.tsx`, `EmployeeForm.tsx`, `EmployeeStatusHistoryTab.tsx` |
| Operational employee data | Attendance, leave, and shift responses loaded complete employee models under the operational view permissions. They now project employee display identity and the related fields their workflows consume. Attendance lists retain punch chronology and direction with a smaller evidence payload. | `HrEmployee.php`, `HrAttendanceController.php`, `HrAttendanceAnomalyController.php`, `HrLeaveController.php`, `HrShiftController.php`, `hrTypes.ts`, employee selectors and their HR and payroll callers |
| Biometric evidence | The text adapters dropped timestamp offsets and accepted normalized invalid dates. They now use the same strict timestamp parser as other adapters. Nearby ignored stamps are visible as duplicates and excluded from the processed punch count. Disabled devices reject ping, and an in-flight ping cannot write status after a concurrent configuration change. | `UsbImportAdapter.php`, `ZkTecoPushAdapter.php`, `BiometricLogIngestionService.php`, `BiometricDeviceService.php`, `BiometricIntegrationTest.php` |
| Biometric workspace | Device and raw-log lists dropped later pages. Both expose pagination. Raw-log date filters translate the chosen workspace day into a storage-time interval, including both sides of storage midnight. Editing a shared device preserves its ownership. Device save errors appear inside the form. | `HrBiometricDeviceController.php`, `BiometricDeviceManagementPage.tsx`, `hrApi.ts`, `AttendancePhase3Test.php` |
| Biometric employee mappings | A shared device could be used to read or reassign another workspace's employee mappings. Mapping reads, writes, deletes, and employee-linked raw log reads now respect workspace scope. A mapping reassignment or removal requires the current row version. The device dialog exposes an explicit edit action. | `BiometricDeviceService.php`, `HrBiometricDeviceController.php`, `HrBiometricDeviceUser.php`, `BiometricDeviceManagementPage.tsx`, `hrApi.ts`, `hrTypes.ts`, `AttendancePhase3Test.php` |
| HR navigation and filters | Shared controls give tabs an accessible name, a keyboard focus indicator, and a linked panel. The narrow header shows the current breadcrumb. Attendance separates the punch target from the records filter and renders times in the workspace timezone. Roster date selection defaults to the current Monday through Sunday. Leave balance and request filters have independent, cancellable requests and loading states. The comp-off form uses the linked profile for self-service claims. | `Tabs.tsx`, `Tabs.test.tsx`, `Breadcrumbs.tsx`, `AttendanceManagementPage.tsx`, `KioskPunchForm.tsx`, `RosterSchedulerPage.tsx`, `RosterGridTab.tsx`, `LeaveManagementPage.tsx`, `LeaveRequestsTab.tsx`, `CompOffClaimsTab.tsx`, `hrPayrollBusinessDateDefaults.test.tsx`, [HR user guide](../hr-user-guide.md) |

## References

- Tab naming, focus, and panel associations follow the WAI tabs pattern. Reflow assessment checks page width while allowing wide schedule and history tables to scroll inside their containers. [WAI-ARIA Tabs Pattern](https://www.w3.org/WAI/ARIA/apg/patterns/tabs/), [WCAG 2.2 Reflow](https://www.w3.org/WAI/WCAG22/Understanding/reflow.html)
- Operational query projections retain the related model keys Eloquent needs to match records. [Laravel Eloquent Relationships](https://laravel.com/docs/12.x/eloquent-relationships#eager-loading-specific-columns)

## Verification results

| Check | Evidence |
| --- | --- |
| Full PHP suite on SQLite | `php artisan test --compact` passed 1,728 tests with 18,442 assertions before the later biometric refinements. |
| Focused SQLite and MariaDB 10.4.32 | HR, attendance, biometric, shift, leave, payroll, and migration guard filters passed 118 tests and 1,716 assertions on each engine. The final shared-device test, extended to assert raw-log isolation, passed 17 assertions on each engine. |
| Static and build gates | TypeScript, ESLint, Pint, the production Vite build, and the Git whitespace check passed. |
| Full frontend suite | `npm test -- --maxWorkers=2` passed 189 files and 845 tests before the later form and kiosk refinements. The focused HR, tabs, and payroll frontend run passed 7 files and 34 tests after those refinements. |
| Browser workflows | Chrome used the Vite production build and Laravel on a synthetic SQLite database. It verified 28 employee, attendance, roster, and leave tabs, keyboard navigation, employee suspension and reactivation, status history, account linkage, a punch-only QR flow, biometric device registration, and a versioned mapping edit. Nine HR routes presented without document-level horizontal scrolling at 320 CSS pixels. A follow-up check verified the compact breadcrumb at 320 pixels and the full desktop trail. The AppHeader and Tabs test filter passed five tests. |

## Verification gaps and decisions

- **Historical evidence.** The earlier code used a single ignored flag for duplicate and superseded punches. Review original terminal evidence and applicable schedules before reconstructing potentially affected historical sessions or altering finalized records.
- **Decision required.** Late evidence can recalculate an open attendance record after a direct adjustment. Define whether an open-period supervisor adjustment is a persistent override or a correction to the evidence available at the time before changing that precedence. Finalized periods already reject writes.
- **Verification gap.** Physical terminal verification still depends on the installed hardware, firmware, and connection settings. Production scheduler, queue workers, and representative user acceptance require the deployment environment.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
