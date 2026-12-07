# HR leave evidence and attendance corrections

- **Author** Kasun Vimarshana
- **Email** <kasunvmail@gmail.com>
- **Phone** +94713525253

## Findings

Leave policy could require a supporting document, but the application accepted a metadata record without a file. Employee profiles only accepted a text path. Applicants had no way to upload a file, and leave reviewers had no download action. The leave type selector lacked an accessible name in Chrome.

Attendance accepted correction requests without corrected times and could approve them without changing any punch evidence. Requests reporting a specific missing punch could omit that time. A proposed future punch could pass the date validation for an open attendance period.

## Changes

| Area | Affected files | Change |
| --- | --- | --- |
| Private documents | `EmployeeDocumentFiles.php`, `EmployeeDocumentService.php`, `HrEmployeeDocument.php`, `EmployeeDocumentResource.php`, `EmployeeRelationRequest.php`, and `EmployeeRelationController.php` | Use tenant private storage, verified file types, a 10 MB limit, and server-generated keys. Keep legacy file-path metadata and hide private object keys. Delete an unreferenced new file if a write fails. Schedule replacement file cleanup with the database change. |
| Leave evidence | `HrLeaveController.php`, `LeaveManagementService.php`, and `Routes/api.php` | Accept a multipart attachment or a managed file already held for that employee. Create a new evidence row in the same transaction as the request and balance entries. Restrict direct leave uploads to the request's applicant and scoped approvers. Retain files referenced by a leave request. |
| HR forms | `EmployeeDocumentTab.tsx`, `EmployeeRelationTab.tsx`, `SimpleEmployeeRelationTab.tsx`, `useEmployeeRelationCrud.ts`, `HrLeaveTypeSelect.tsx`, `LeaveRequestsTab.tsx`, `hrApi.ts`, and `hrTypes.ts` | Add file controls and downloads, show errors with the relevant form, and use accessible shared controls for application dates, the leave type, duration, and reason. |
| Attendance | `AttendanceRegularizationService.php` and `AttendanceManagementPage.tsx` | Require corrected times on submission and approval. Require the named missing punches and reject timestamps later than the current instant. Existing incomplete requests can be rejected or withdrawn. Label the form controls and prevent repeated submission while saving. |
| Tests and guide | `AttendancePhase3Test.php`, `LeaveManagementPhase2Test.php`, `HrPermissionBoundaryTest.php`, `hrApi.test.ts`, and `docs/hr-user-guide.md` | Verify the permission and evidence lifecycle, private downloads, rollback, multipart updates, and rejection of incomplete or future regularizations. Document both workflows. |

The existing document schema stores the managed reference. Profile files use a server-generated download name. A legacy metadata-only reference can be retained on an existing request. Upload a file when using that record as evidence on a new request.

## References

- Upload handling follows the repository's private storage service, with content checks at the request and storage boundaries. [Laravel file validation](https://laravel.com/docs/12.x/validation#validating-files), [OWASP File Upload Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/File_Upload_Cheat_Sheet.html)

## Verification

- Chrome with Laravel and an isolated SQLite database verified a staff applicant submitting and downloading a PDF at 320 CSS pixels. A separate manager could download the leave evidence and upload, replace, and download an employee profile document. Downloaded bytes matched the uploaded fixture.
- Chrome verified that an incomplete attendance correction could not be submitted, then submitted and approved a correction with both missing punches supplied.
- The focused SQLite and MariaDB profiles each passed 120 tests and 1,768 assertions across HR, payroll, and migration guards.
- The full PHP suite passed 1,731 tests and 18,521 assertions before the subsequent roster break changes.
- The HR and shared tab frontend suites passed 35 tests. Type checking, lint, Pint, and the production build passed.

## Open evidence

- The precedence between a late punch and a manager's adjustment in an open period remains a business decision. The new validation applies to submitted correction times.
- Current production storage configuration and the cleanup worker still require deployment verification.

## Author and maintainer

- Lead Architect and Developer Kasun Vimarshana
- [Email](mailto:kasunvmail@gmail.com)
- [Repository](https://github.com/kasunvimarshana/AutoERP)
