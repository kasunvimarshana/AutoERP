# AutoERP HR, Attendance, Leave, Shift & Payroll — User Guide

This guide provides step-by-step instructions for every HR, Attendance, Roster, Leave, Biometric Device, and Payroll feature implemented in AutoERP. All navigation paths, permissions, screens, and workflows below match the active application.

---

## 1. Prerequisites & Access Control

Before using HR or Payroll features:
1. Ensure your tenant has the **HR** module enabled (`hr`).
2. Select an active **Tenant** and **Organization Unit** in the workspace header.
3. Your user role must hold the appropriate granular permissions:
   - **Employees & Master Data:** `hr.employees.view`, `hr.employees.create`, `hr.employees.update`, `hr.employees.delete`, `hr.master-data.view`, `hr.master-data.manage`
   - **Shifts & Rosters:** `hr.shifts.view`, `hr.shifts.manage`
   - **Attendance:** `hr.attendance.view`, `hr.attendance.punch`, `hr.attendance.regularize`, `hr.attendance.manage`
   - **Leaves:** `hr.leaves.view`, `hr.leaves.apply`, `hr.leaves.manage`
   - **Biometric Devices:** `hr.biometric.view`, `hr.biometric.manage`, `hr.biometric.sync`
   - **Payroll:** `payroll.view`, `payroll.components.manage`, `payroll.structures.manage`, `payroll.assignments.manage`, `payroll.tax-tables.manage`, `payroll.statutory-rules.manage`, `payroll.periods.manage`, `payroll.pay-runs.calculate`, `payroll.pay-runs.approve`, `payroll.pay-runs.pay`, `payroll.pay-runs.reverse`, `payroll.payslips.view`, `payroll.adjustments.manage`, `payroll.loans.manage`

---

## 2. Master Data & Employee Management

### 2.1 Managing HR Master Data
Navigate in the sidebar under **Human Resources** to any master data view:
- **Departments** (`/hr/employees?view=departments`)
- **Designations** (`/hr/employees?view=designations`)
- **Employment Types** (`/hr/employees?view=employment-types`)
- **Skills** (`/hr/employees?view=skills`)
- **Certifications** (`/hr/employees?view=certifications`)
- **Licenses** (`/hr/employees?view=licenses`)

On each master data panel, users with `hr.master-data.manage` can create, edit, and delete master records used across employee profiles.

### 2.2 Creating & Managing Employees
1. Go to **Human Resources → Create Employee** (`/hr/employees/create`) to create a new employee profile (employee number, personal details, department, designation, employment type, supervisor, hire date).
2. Go to **Human Resources → Employees** (`/hr/employees?view=employees`) to search, filter, and open an employee's detail page (`/hr/employees/:id`) or edit page (`/hr/employees/:id/edit`).
3. Inside an **Employee Detail** page (`/hr/employees/:id`), use the tabs to manage:
   - **Contacts**, **Addresses**, **Documents**
   - In **Documents**, upload or replace a PDF, JPEG, or PNG up to 10 MB. Use **Download** to retrieve the file. Files uploaded with a leave application are available through that application.
   - **Skills**, **Certifications**, **Licenses**
   - **Rates** (append-only compensation rate history; rates are create-only to preserve audit history)
   - **Availability** and **Status History**. Use **Change employment status** in the employee profile to record a status change and its reason. The system shows the allowed transitions and records each change in history.
   - **Attendance Credentials** (issue, revoke, or delete **RFID**, **NFC**, **Barcode**, or **PIN** credentials for badge/card/kiosk attendance capture)

---

## 3. Shift Roster & Scheduling (`/hr/roster`)

Navigate to **Human Resources → Roster & Shifts** (`/hr/roster`).

### 3.1 Viewing the Roster Grid
- Use the **From** and **To** date pickers and click **Apply dates** to view the schedule. The grid opens to the current Monday-to-Sunday week.
- Cells display:
  - **Shift Code & Start Time** (color-coded by shift)
  - **Off** for rest days
  - **Holiday Name** (purple badge) when a Holiday Calendar entry applies

### 3.2 Assigning a Shift
1. Click **+ Assign Shift** (requires `hr.shifts.manage`).
2. Select the **Employee** and **Shift**. Search shifts by code or name, or use **Load more** to browse additional results.
3. Choose **Assignment Type**:
   - **Specific Single Date:** Assigns a one-off shift on a single date.
   - **Date Range:** Assigns a shift across `Start Date` to `End Date`.
   - **Weekly Recurring Day:** Assigns a recurring shift for a chosen day of the week.
4. Submit to update the roster. (Conflicts with approved leave or overlapping active assignments are automatically blocked.)

### 3.3 Requesting a Shift Swap
1. Click **Request Swap** (requires `hr.shifts.manage` in the roster toolbar).
2. Select the **Requester Employee**, **Target Employee**, **Swap Date**, **Target Swap Date**, and enter a **Reason**.
3. Submit the swap request. The target peer can accept/reject via the peer-action workflow, followed by manager approval/rejection.

### 3.4 Reallocating Absent Cover
1. Click **Reallocate Cover**.
2. Select the **Absent Employee**, **Cover Employee**, **Shift**, **Date**, and **Reason Code** (`sick_cover`, `emergency_cover`, `surge_demand`, `operational_need`).
3. Submit to assign temporary cover on the roster.

### 3.5 Defining Shifts and Breaks

1. Open **Shifts & Breaks**. Use **New Shift** or **Edit** to configure start and end times, grace periods, and attendance thresholds.
2. Open the shift's **Breaks** action and use **Add Break**. Enter the duration and choose whether the break is paid or mandatory. Use distinct scheduled windows when breaks of the same punch type have different paid settings. Attendance uses the matching window when the break-out time falls within exactly one of them.
3. On a shared shift, workspace-specific breaks apply to attendance in that workspace. Tenant-wide break definitions are available in each workspace.

Use **Holiday Calendars** to maintain holidays and **Rotations & Assignments** to manage repeating patterns and their assignments. Search rotations by code or name when selecting one. These settings feed into the roster, attendance calculations, and leave management.

---

## 4. Attendance & Multi-Method Time Tracking (`/hr/attendance`)

Navigate to **Human Resources → Attendance** (`/hr/attendance`).

### 4.1 Quick Web Clock-In / Clock-Out
- Users with `hr.attendance.punch` can choose an employee and use **Clock In**, **Start Break**, **End Break**, and **Clock Out**. Staff without attendance management permission can record punches for their own profile.

### 4.2 Daily Attendance Records and Adjustments (`Daily Records` tab)
1. Set **From** and **To**, then click **Apply dates**. Use the employee filter to narrow the results.
2. Review daily **Clock In**, **Clock Out**, **Worked Minutes**, **Overtime Minutes**, and **Status** (`present`, `absent`, `half_day`, `late`, `on_leave`, `holiday`, `rest_day`).
3. Click **Request Regularization** and enter the corrected time for each missing punch. If both punches are missing, enter both times. For overnight shifts, select the next day for the clock-out where applicable. The proposed times must have already occurred.
4. **Direct Adjust (Managers):** Users with `hr.attendance.manage` can click **Adjust** on a record to set `new_status`, `new_worked_minutes`, `new_overtime_minutes`, and an `adjustment_reason` (creates an immutable `HrAttendanceAdjustment` audit record).

### 4.3 Regularization Approvals (`Regularization Requests` tab)
- Managers with `hr.attendance.manage` review pending employee regularization requests and click **Approve** or **Reject**.
- A direct adjustment keeps the reviewed status and worked time in effect while new punches are recorded. Open **Review punches** on a manually adjusted record to compare the recorded evidence. Managers can enter a reason and choose **Use recorded punches** to recalculate an open record. The original adjustment and recalculation both appear in the attendance audit history.

### 4.4 Attendance Anomalies
1. On **Attendance Anomalies**, select a date and click **Scan attendance**. The scan reports how many records it checked and how many anomalies it found.
2. Click **Resolve Anomaly** on an open record. Enter the corrected times and the reason.
3. Use **Lock Period** when attendance is ready to finalize. Finalized dates reject new evidence and corrections. The period may end today or on an earlier date.

### 4.5 QR Kiosk
1. Select an active **Attendance Kiosk** from the dropdown.
2. The terminal displays a QR code that refreshes at the configured interval.
3. Employees scan the kiosk QR code from mobile/web (`POST /api/v1/hr/attendance/capture/qr-scan`) to record a replay-protected punch.

### 4.6 Two-Phase Batch Import — CSV / Excel `.xlsx` (`Import` Tab)
1. Upload a `.csv`, `.txt`, or `.xlsx` file (or paste CSV content directly).
   - Expected columns: `employee_code,date,time,punch_type,notes` (Excel 1900-epoch numeric serial dates/times are automatically normalized).
2. Click **Preview import** and review employee matches, dates, times, and validation errors. Changes to the source require another preview.
3. Once all rows pass validation, click **Import punches**. The result shows how many punches were recorded and how many duplicates were skipped.

### 4.7 Additional Capture Channels (API / Hardware)
- **Mobile GPS:** `POST /api/v1/hr/attendance/capture/mobile` (validates coordinates against configured `HrAttendanceGeofence` radius).
- **RFID Smart Card:** `POST /api/v1/hr/attendance/capture/rfid` (`card_uid`).
- **NFC Tag:** `POST /api/v1/hr/attendance/capture/nfc` (`tag_uid`).
- **Barcode Badge:** `POST /api/v1/hr/attendance/capture/barcode` (`barcode`).
- **Unified Capture Endpoint:** `POST /api/v1/hr/attendance/capture` with `capture_method` parameter.

---

## 5. Biometric Devices & Hardware Sync (`/hr/biometric-devices`)

Navigate to **Human Resources → Biometric Devices** (`/hr/biometric-devices`).

1. **Register a Device:** Add a biometric terminal specifying `device_code`, `name`, `protocol` (`zkteco_push`, `zkteco_socket`, `hikvision_isapi`, `dahua_cgi`, `usb_import`, `generic_webhook`), IP/port or webhook config.
2. **Health Check & Sync:**
   - Click **Ping** to test connectivity.
   - Click **Sync** to pull attendance logs from the device (supports synchronous or queued async sync).
   - **Upload Log:** Upload exported USB `.dat`/`.csv` log files directly to a device.
3. In **Users**, link a device PIN and optional card number to an employee in the current workspace. Use **Edit** on an existing mapping to correct the employee or card assignment.
4. In **Logs**, filter by the workspace punch date or sync status. Use **Reprocess unmapped punches** in **Users** to retry staged punches after correcting their mappings.

---

## 6. Leave Management (`/hr/leaves`)

Navigate to **Human Resources → Leave Management** (`/hr/leaves`).

1. **View balances and requests.** Employees see their own balances, requests, and comp-off claims. Leave managers can review records within their workspace and filter by employee.
2. **Apply for Leave:**
   - Click **+ Apply for Leave** (requires `hr.leaves.apply`).
   - Choose **Employee**, search **Leave Type** by code or name, and enter the dates, duration, and reason. Enter a total in days for a custom-hours application.
   - Upload a PDF, JPEG, or PNG up to 10 MB, or choose an employee document with an uploaded file. An application requiring evidence needs an actual file. The applicant and authorized leave managers can download it from the request.
   - The system rejects overlapping leave requests and applications that exceed the available paid leave or compensatory balance.
3. **Approve / Reject / Cancel Leave:**
   - Managers (`hr.leaves.manage`) click **Approve** or **Reject** on pending requests.
   - Applicants can cancel their own pending or approved requests. Leave managers can cancel requests in their workspace. Cancelling approved leave restores the balance and recalculates attendance for the affected open dates. **Cancellation details** shows who cancelled the request, when, and why. The original approval note remains available.
4. **Claim Compensatory Off (Comp-Off):**
   - Click **Claim Comp-Off**, select the **Employee** and **Date worked**, enter **Claimed days** from 0.50 to 1.00 and describe the **Duties performed**, then submit for manager approval.

Use **Leave Types** and **Leave Policies** to configure available leave, accrual, eligibility, and effective dates. A workspace policy can reference records available in its own workspace or shared across the tenant.

---

## 7. Payroll Management

Navigate under **Payroll** in the sidebar:

### 7.1 Payroll setup (`/payroll/structures`)

- Use **Components** to configure earnings and deductions. Choose whether each earning is taxable and whether it contributes to the statutory base.
- Use **Structures** to arrange components in calculation order, choose a pay cycle, and enter fixed amounts or percentages. A percentage can use basic salary or a component listed earlier in the same structure.
- Use **Assignments** to select an employee and an active structure, set their compensation, and record effective dates. End the current assignment before scheduling another one. Align salary changes with a pay period boundary so that each pay run has one effective assignment for the employee.
- Use **Tax tables** to record the approved positive or zero tax rates in ascending, non-overlapping brackets. Leave the upper threshold empty on an open-ended final bracket. Only one active table may cover an effective year in a workspace.
- Use **Contributions** to configure approved employee and employer rates. A rule can use basic salary only or basic salary plus the earnings marked as eligible.

### 7.2 Pay Runs & Execution (`/payroll/pay-runs`)
1. Use **New pay period** to enter the period name, start and end dates, payout date, and number of working days.
2. **Start pay run**, choose a target period, and click **Calculate** on the draft. A workspace pay period includes employees in that workspace. Calculation includes both dates of the period and prices overtime from recorded minutes. It also applies eligible pay adjustments, deductions, and contributions. Search by pay period name to find earlier runs, or clear the filter to browse all periods.
3. **Approve Pay Run:** Review calculated totals and click **Approve** (`payroll.pay-runs.approve`).
4. **Finalize and post to the ledger.** Choose **Pay & GL Post** (`payroll.pay-runs.pay`) and confirm. Only the adjustments included in the approved calculation are applied. New adjustments remain pending. If an included adjustment changes, refresh the list, reverse the approved run, and approve a replacement before posting payment.
5. **Reverse Pay Run:** If a correction is needed after approval/payment, click **Reverse** (`payroll.pay-runs.reverse`) with a reason to create linked reversal journal entries without mutating historical records.
6. **Retroactive Pay Arrears:** Use the **Retro Arrears** modal to calculate arrears for an employee from an `effective_date` into a target pay period.
7. Use **Start off-cycle run** for a supplementary or bonus payment. Select one employee and the pending adjustments to pay. Enter the reviewed withholding and contribution amounts and their assessment reference. Review the draft before approving. Discard an unapproved draft to release its adjustments.
8. To correct a standard payroll that has been reversed, choose **Start replacement** on the reversed run. The new draft carries the source run reference and recalculates its roster for the same pay period.

### 7.3 Loans & Advances (`/payroll/loans`)
1. Filter loans by **Status** or **Type** and browse the results pages. Open **Details** to review the balance and repayment history.
2. Choose **New loan or advance** and select an employee and amount. For a term loan, enter the annual interest rate and term. The form shows the estimated installment. Choose a deduction start period if needed.
3. **Approve** and **Disburse** the loan. Enter the disbursement date and choose a deduction start period if needed. Payroll takes the installment once per pay period. A competing or stale pay run cannot collect the same deduction again. To cancel an application before disbursement, provide a reason.

### 7.4 Employee Payslips (`/payroll/payslips`)
1. Search by payslip number, pay-run number, employee name, or employee number. Browse the results pages and select the payslip to open it.
2. Check the statement status, itemized earnings and deductions, statutory contributions, withholding tax, and net pay.
3. Choose **Print payslip** to print or save the selected statement as a PDF.

### 7.5 Payroll Adjustments (`/payroll/adjustments`)

1. Open **Payroll → Adjustments** and use **Status** to find pending, applied, or cancelled adjustments.
2. With payroll adjustment management permission, choose **New adjustment** and enter the employee, an addition, deduction or reimbursement, the amount, and the reason. Choose an open pay period, or leave the period blank for the next eligible run.
3. Use **Cancel** on a pending adjustment to withdraw it. When a correction affects an approved run, reverse and replace that run before payment. Use **Retroactive arrears** in **Pay runs** for a calculated adjustment.
