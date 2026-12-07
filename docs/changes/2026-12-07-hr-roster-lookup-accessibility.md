# HR shift and rotation lookups

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

The shift and rotation selectors loaded one page of 100 records and used disconnected labels. Schedules outside that page could not be selected. Several roster and rotation forms also had fields without accessible names.

| Files | Change |
| --- | --- |
| `HrShiftController.php`, `hrApi.ts` | Search by code or name within the existing tenant and workspace scope. Keep pagination stable by ordering equal names by ID. |
| `HrShiftSelect.tsx`, `HrShiftRotationSelect.tsx` | Use the shared keyboard-accessible lookup with paginated results and cancellable search requests. |
| `RosterGridTab.tsx`, `ShiftRotationsTab.tsx` | Use named controls for dates, reasons, settings, cycle days, and notes. Stack date controls on narrow screens. |
| `ShiftManagementPhase1ATest.php`, `docs/hr-user-guide.md` | Verify name and code search, a second page, and exclusion of a matching record from another workspace. Document the lookup behavior. |

The focused roster suite passed seven tests and 150 assertions on SQLite and MariaDB. The HR and shared tab frontend suites passed 36 tests. Type checking, HR lint, Pint, the production build, and the Git whitespace check passed.

Chrome used the production build and the isolated Laravel fixture to search for a shift by code, select it by keyboard, create a rotation, and select it by name. Both lookups sent search terms to the API. The shift and rotation assignment forms both submitted successfully at 320 CSS pixels.
