<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Finance\Contracts\FinancePostingInterface;
use Modules\Finance\Contracts\FinanceSourceReversalInterface;
use Modules\Finance\Database\Seeders\FinanceSeeder;
use Modules\Finance\DTOs\PostingContext;
use Modules\Finance\DTOs\PostingResultData;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Hr\DTOs\CreateEmployeeData;
use Modules\Hr\DTOs\HrDepartmentData;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveDurationType;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Services\EmployeeCreationService;
use Modules\Hr\Services\HrDepartmentService;
use Modules\Payroll\DTOs\CreateOffCyclePayRunData;
use Modules\Payroll\Enums\AdjustmentStatus;
use Modules\Payroll\Enums\AdjustmentType;
use Modules\Payroll\Enums\CalculationType;
use Modules\Payroll\Enums\LoanStatus;
use Modules\Payroll\Enums\LoanType;
use Modules\Payroll\Enums\PayrollCycleType;
use Modules\Payroll\Enums\PayrollPaymentMethod;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\Payroll\Enums\PayRunType;
use Modules\Payroll\Enums\PayslipItemType;
use Modules\Payroll\Enums\PayslipStatus;
use Modules\Payroll\Enums\SalaryComponentType;
use Modules\Payroll\Models\PayrollAdjustment;
use Modules\Payroll\Models\PayrollEmployeeSalaryAssignment;
use Modules\Payroll\Models\PayrollPayPeriod;
use Modules\Payroll\Models\PayrollPayRun;
use Modules\Payroll\Models\PayrollPayslip;
use Modules\Payroll\Models\PayrollPayslipItem;
use Modules\Payroll\Models\PayrollSalaryComponent;
use Modules\Payroll\Models\PayrollSalaryStructure;
use Modules\Payroll\Models\PayrollSalaryStructureItem;
use Modules\Payroll\Models\PayrollStatutoryRule;
use Modules\Payroll\Models\PayrollTaxBracket;
use Modules\Payroll\Models\PayrollTaxTable;
use Modules\Payroll\Services\PayrollAuthorizationService;
use Modules\Payroll\Services\PayrollLoanService;
use Modules\Payroll\Services\PayrollProrationService;
use Modules\Payroll\Services\PayrollRetroactivePayService;
use Modules\Payroll\Services\PayrollTaxService;
use Modules\Payroll\Services\PayRunExecutionService;
use Modules\Tenant\Models\TenantModel;
use Modules\User\Models\UserModel;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class PayrollEngineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTenantScopedRequestContextFromPayload();
    }

    public function test_proration_engine_for_standard_mid_joiner_and_leaver(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026 Monthly',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 22,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Engineering', $orgUnitId));

            // 1. Standard full-month employee
            $empFull = $this->createEmployee($tenantId, $orgUnitId, 'EMP-FULL', $dept->id, '2025-01-01', null);
            $prorationFull = app(PayrollProrationService::class)->calculateProration($empFull, $period);
            $this->assertTrue($prorationFull['is_eligible']);
            $this->assertSame('22.00', $prorationFull['eligible_days']);
            $this->assertSame('1.0000', $prorationFull['proration_factor']);

            // 2. Mid-period joiner (joined June 15, 2026)
            $empJoiner = $this->createEmployee($tenantId, $orgUnitId, 'EMP-JOIN', $dept->id, '2026-06-15', null);
            $prorationJoiner = app(PayrollProrationService::class)->calculateProration($empJoiner, $period);
            $this->assertTrue($prorationJoiner['is_eligible']);
            $this->assertLessThan(22.0, (float) $prorationJoiner['eligible_days']);
            $this->assertLessThan(1.0, (float) $prorationJoiner['proration_factor']);
            $this->assertSame('Mid-period joiner', $prorationJoiner['proration_reason']);

            // 3. Mid-period leaver (resigned June 10, 2026)
            $empLeaver = $this->createEmployee($tenantId, $orgUnitId, 'EMP-LEAVE', $dept->id, '2025-01-01', '2026-06-10');
            $prorationLeaver = app(PayrollProrationService::class)->calculateProration($empLeaver, $period);
            $this->assertTrue($prorationLeaver['is_eligible']);
            $this->assertLessThan(22.0, (float) $prorationLeaver['eligible_days']);
            $this->assertSame('Mid-period leaver', $prorationLeaver['proration_reason']);

            // 4. Employee joined in July (not eligible for June)
            $empFuture = $this->createEmployee($tenantId, $orgUnitId, 'EMP-FUT', $dept->id, '2026-07-01', null);
            $prorationFuture = app(PayrollProrationService::class)->calculateProration($empFuture, $period);
            $this->assertFalse($prorationFuture['is_eligible']);
        });
    }

    public function test_progressive_tax_engine_calculation(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $taxTable = PayrollTaxTable::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'APIT_2026',
                'name' => 'Progressive Income Tax 2026',
                'effective_year' => 2026,
                'standard_personal_relief' => '100000.0000', // 100k tax-free personal allowance
                'is_active' => true,
            ]);

            // Bracket 1: 0 - 50,000 @ 6%
            PayrollTaxBracket::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'tax_table_id' => $taxTable->id,
                'bracket_order' => 1,
                'threshold_from' => '0.0000',
                'threshold_to' => '50000.0000',
                'rate_percentage' => '6.00',
            ]);

            // Bracket 2: 50,000 - 100,000 @ 12%
            PayrollTaxBracket::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'tax_table_id' => $taxTable->id,
                'bracket_order' => 2,
                'threshold_from' => '50000.0000',
                'threshold_to' => '100000.0000',
                'rate_percentage' => '12.00',
            ]);

            // Bracket 3: Above 100,000 @ 18%
            PayrollTaxBracket::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'tax_table_id' => $taxTable->id,
                'bracket_order' => 3,
                'threshold_from' => '100000.0000',
                'threshold_to' => null,
                'rate_percentage' => '18.00',
            ]);

            $taxService = app(PayrollTaxService::class);

            // Test 1: Under personal relief (90k income) -> 0 tax
            $this->assertSame('0.000000', $taxService->calculateTax($tenantId, '90000.0000', 2026, $orgUnitId));

            // Test 2: 130k income -> net taxable = 30k. Falls entirely in 6% bracket -> 30k * 6% = 1800
            $this->assertSame('1800.000000', $taxService->calculateTax($tenantId, '130000.0000', 2026, $orgUnitId));

            // Test 3: 180k income -> net taxable = 80k. Bracket 1: 50k * 6% = 3000. Bracket 2: 30k * 12% = 3600. Total = 6600
            $this->assertSame('6600.000000', $taxService->calculateTax($tenantId, '180000.0000', 2026, $orgUnitId));

            // Test 4: 250k income -> net taxable = 150k. Bracket 1: 3000. Bracket 2: 6000. Bracket 3: 50k * 18% = 9000. Total = 18000
            $this->assertSame('18000.000000', $taxService->calculateTax($tenantId, '250000.0000', 2026, $orgUnitId));
            $this->assertSame('0.000000', $taxService->calculateTax($tenantId, '250000.0000', 2025, $orgUnitId));
        });
    }

    public function test_end_to_end_batch_pay_run_calculation_with_attendance_and_leaves(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-user-'.Str::lower(Str::random(8)).'@example.test',
            ]);

            // 1. Setup Period
            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026 Monthly',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 20,
            ]);

            // 2. Setup Statutory Rules (EPF: 8% employee, 12% employer)
            PayrollStatutoryRule::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'EPF',
                'name' => 'Employees Provident Fund',
                'employee_rate_percentage' => '8.00',
                'employer_rate_percentage' => '12.00',
                'is_active' => true,
            ]);

            // 3. Setup Salary Structure
            $basicComp = PayrollSalaryComponent::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'BASIC',
                'name' => 'Basic Salary',
                'type' => SalaryComponentType::Earning,
                'calculation_type' => CalculationType::Fixed,
                'is_taxable' => true,
                'is_statutory_base' => true,
                'is_active' => true,
            ]);

            $transportComp = PayrollSalaryComponent::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'TRANSPORT',
                'name' => 'Transport Allowance',
                'type' => SalaryComponentType::Earning,
                'calculation_type' => CalculationType::Fixed,
                'is_taxable' => true,
                'is_statutory_base' => false,
                'is_active' => true,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'code' => 'STD_STAFF',
                'name' => 'Standard Staff Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            PayrollSalaryStructureItem::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'salary_structure_id' => $structure->id,
                'salary_component_id' => $transportComp->id,
                'calculation_type' => CalculationType::Fixed,
                'amount_or_rate' => '10000.0000',
            ]);

            // 4. Create Employee & Assign Salary ($200,000 base, $1,250/hr)
            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Operations', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-PAY-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '200000.0000',
                'hourly_rate' => '1250.0000',
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $branchId = (int) OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'Branch', 'code' => 'PAY-BRANCH']);
            $branchDept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'PAY-DEPT-BR', 'Branch operations', $branchId));
            foreach (['EMP-PAY-BRANCH' => $branchId, 'EMP-PAY-SHARED' => null] as $number => $assignmentWorkspace) {
                $branchEmployee = $this->createEmployee($tenantId, $branchId, $number, $branchDept->id, '2025-01-01', null);
                PayrollEmployeeSalaryAssignment::query()->create([
                    'tenant_id' => $tenantId,
                    'organization_unit_id' => $assignmentWorkspace,
                    'employee_id' => $branchEmployee->id,
                    'salary_structure_id' => $structure->id,
                    'base_salary' => '1000.00',
                    'effective_from' => '2026-01-01',
                    'is_active' => true,
                ]);
            }

            // 5. Add Attendance Overtime & Absence Records in June
            // 1 day absent (2026-06-05) -> Daily rate = 200,000 / 20 = 10,000 deduction
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-06-05',
                'status' => AttendanceStatus::Absent,
                'lock_status' => AttendanceLockStatus::Finalized,
            ]);

            // 241 normal overtime minutes at 1,875/hour earn 7,531.25.
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-06-08',
                'status' => AttendanceStatus::Present,
                'scheduled_minutes' => 480,
                'total_worked_minutes' => 721,
                'overtime_minutes' => 241,
                'double_time_minutes' => 0,
                'lock_status' => AttendanceLockStatus::Finalized,
            ]);

            // 6. Add 1 Unpaid Leave Day via HrLeaveRequest
            $unpaidLeaveType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'UNPAID',
                'name' => 'Leave Without Pay',
                'is_paid' => false,
            ]);

            HrLeaveRequest::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'leave_type_id' => $unpaidLeaveType->id,
                'start_date' => '2026-06-12',
                'end_date' => '2026-06-12',
                'duration_type' => LeaveDurationType::FullDay,
                'total_days' => '1.00',
                'reason' => 'Personal emergency',
                'status' => LeaveRequestStatus::Approved,
            ]);

            HrAttendanceRecord::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-06-01',
                'status' => AttendanceStatus::HalfDay,
                'total_worked_minutes' => 240,
                'lock_status' => AttendanceLockStatus::Finalized,
            ]);
            $firstDayLeave = HrLeaveRequest::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'leave_type_id' => $unpaidLeaveType->id,
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-01',
                'duration_type' => LeaveDurationType::HalfDayAfternoon,
                'total_days' => '0.50',
                'reason' => 'Personal leave on the first day of the period',
                'status' => LeaveRequestStatus::Approved,
            ]);
            $firstDayLeave->days()->create([
                'tenant_id' => $tenantId,
                'leave_date' => '2026-06-01',
                'days' => '0.50',
                'is_paid' => false,
            ]);

            // 7. Add a Pending Bonus Adjustment of $5,000
            PayrollAdjustment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Addition,
                'amount' => '5000.0000',
                'effective_pay_period_id' => $period->id,
                'status' => AdjustmentStatus::Pending,
                'reason' => 'Performance achievement award',
            ]);

            // 8. Execute Pay Run via PayRunExecutionService
            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'June run', $userId);
            $this->assertSame(PayRunStatus::Draft, $payRun->status);

            // 9. Batch Calculate
            $calculatedRun = $executionService->calculatePayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Calculated, $calculatedRun->status);
            $this->assertSame(1, $calculatedRun->total_employees);

            $payslip = $calculatedRun->payslips->first();
            $this->assertNotNull($payslip);
            $this->assertSame($employee->id, $payslip->employee_id);
            $this->assertSame('1.50', (string) $payslip->worked_days);
            $this->assertSame('1.50', (string) $payslip->unpaid_leave_days);
            $this->assertSame('1.00', (string) $payslip->absent_days);
            $overtime = $payslip->items->firstWhere('item_code', 'OT_NORMAL');
            $this->assertSame('7531.250000', $overtime?->amount);

            // Calculations verification:
            // Prorated Basic = 200,000
            // Allowances = 10,000 (Transport)
            // Overtime = 7,531.25 (241 minutes at 1,875/hour)
            // Adjustment Bonus = 5,000
            $this->assertSame('222531.250000', (string) $payslip->gross_pay);

            // Deductions:
            // Unpaid leave (1.5 days at 10,000) = 15,000
            // Absent (1 day @ 10,000) = 10,000
            $this->assertSame('25000.000000', (string) $payslip->total_deductions);

            // Statutory: Basic = 200,000 -> 8% EPF Employee = 16,000.000000. Employer 12% = 24,000.000000
            $this->assertSame('16000.000000', (string) $payslip->employee_statutory_deductions);
            $this->assertSame('24000.000000', (string) $payslip->employer_statutory_contributions);

            $this->assertSame('181531.250000', (string) $payslip->net_pay);

            $duplicate = PayrollEmployeeSalaryAssignment::query()->where('employee_id', $employee->id)->sole()->replicate();
            $duplicate->effective_from = '2026-06-15';
            $duplicate->save();
            try {
                $executionService->calculatePayRun((int) $payRun->id, $userId);
                self::fail('An ambiguous salary assignment must stop recalculation.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('EMP-PAY-1', $exception->errors()['salary_assignments'][0]);
            }
            $this->assertSame($payslip->id, $payRun->payslips()->sole()->id);
            $duplicate->update(['is_active' => false]);

            $transportComp->update(['is_taxable' => false]);
            $taxTable = PayrollTaxTable::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'WORKSPACE_2026',
                'name' => 'Workspace withholding', 'effective_year' => 2026,
            ]);
            $taxTable->brackets()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'bracket_order' => 1,
                'threshold_from' => '0', 'rate_percentage' => '10',
            ]);
            PayrollStatutoryRule::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $branchId, 'code' => 'BRANCH_SOCIAL',
                'name' => 'Branch contribution', 'employee_rate_percentage' => '50', 'employer_rate_percentage' => '0',
            ]);
            $recalculated = $executionService->calculatePayRun($payRun->id, $userId);
            $payslip = $recalculated->payslips->sole();
            $this->assertSame('17153.125000', $payslip->tax_deduction);
            $this->assertSame('16000.000000', $payslip->employee_statutory_deductions);
            $this->assertSame('164378.125000', $payslip->net_pay);

            $transportComp->update(['is_statutory_base' => true]);
            $dependentComponent = PayrollSalaryComponent::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'TRANSPORT_SUPPLEMENT',
                'name' => 'Transport supplement', 'type' => SalaryComponentType::Earning, 'calculation_type' => CalculationType::Percentage,
                'is_taxable' => false, 'is_statutory_base' => false,
            ]);
            $structure->items()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'salary_component_id' => $dependentComponent->id,
                'calculation_type' => CalculationType::Percentage, 'amount_or_rate' => '12.50',
                'percentage_basis_component_id' => $transportComp->id, 'sort_order' => 2,
            ]);
            PayrollStatutoryRule::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'code' => 'BASIC_ONLY', 'name' => 'Basic contribution',
                'employee_rate_percentage' => '1', 'employer_rate_percentage' => '0', 'applies_to_component_types' => 'base_salary',
            ]);
            $payslip = $executionService->calculatePayRun($payRun->id, $userId)->payslips->sole();
            $this->assertSame('1250.000000', $payslip->items->firstWhere('item_code', 'TRANSPORT_SUPPLEMENT')?->amount);
            $this->assertSame('2000.000000', $payslip->items->firstWhere('item_code', 'BASIC_ONLY_EE')?->amount);
            $this->assertSame('18800.000000', $payslip->employee_statutory_deductions);

            $excess = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Deduction, 'amount' => '999999.00', 'reason' => 'Synthetic excessive deduction',
            ]);
            try {
                $executionService->calculatePayRun($payRun->id, $userId);
                $this->fail('A negative net payment must be rejected before approval.');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('EMP-PAY-1', $exception->errors()['net_pay'][0]);
            }
            $this->assertSame($payslip->id, $payRun->payslips()->sole()->id);
            $excess->update(['status' => AdjustmentStatus::Cancelled]);

            // 10. Approve Pay Run
            $approvedRun = $executionService->approvePayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Approved, $approvedRun->status);
            $this->assertSame(PayslipStatus::Approved, $payslip->refresh()->status);

            // 11. Test Axiom 6 Immutability Guardrails on Approved Record
            $this->expectException(LogicException::class);
            $payslip->update(['gross_pay' => '300000.0000']);
        });
    }

    public function test_pay_run_payment_gl_journal_posting_and_reversal(): void
    {
        $this->withoutMiddleware();
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-user-'.Str::lower(Str::random(8)).'@example.test',
            ]);

            $journal = FinanceJournalEntry::forceCreate([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'journal_number' => 'JRN-PAYROLL-555',
                'journal_type' => JournalType::General,
                'status' => JournalStatus::Posted,
                'journal_date' => now()->toDateString(),
                'source_module' => 'payroll',
                'source_type' => 'payroll_pay_run',
                'source_id' => 1,
                'source_key' => 'payroll_pay_run:1',
                'total_debit' => '150000.000000',
                'total_credit' => '150000.000000',
            ]);

            // Fake FinancePostingInterface to verify double-entry posting contract
            $fakeFinance = new class($journal->id) implements FinancePostingInterface, FinanceSourceReversalInterface
            {
                public ?PostingContext $lastContext = null;

                public bool $reversed = false;

                public function __construct(private readonly int $journalId) {}

                public function createDraftJournal(PostingContext $request): PostingResultData
                {
                    return new PostingResultData($this->journalId, 'JRN-DRAFT', 'draft', '0.000000', '0.000000');
                }

                public function validatePosting(PostingContext $request): void {}

                public function post(PostingContext $request, ?int $postedBy = null): PostingResultData
                {
                    $this->lastContext = $request;

                    return new PostingResultData($this->journalId, 'JRN-PAYROLL-555', 'posted', '150000.000000', '150000.000000');
                }

                public function postJournal(int $journalId, ?int $postedBy = null): PostingResultData
                {
                    return new PostingResultData($journalId, 'JRN-POSTED', 'posted', '150000.000000', '150000.000000');
                }

                public function reverseJournal(int $journalId, string $reversalDate, ?int $reversedBy = null, ?string $reason = null): PostingResultData
                {
                    $this->reversed = true;

                    return new PostingResultData($this->journalId, 'JRN-REV-556', 'reversed', '150000.000000', '150000.000000');
                }

                public function reverseSource(
                    int $tenantId,
                    ?int $organizationUnitId,
                    string $sourceModule,
                    string $sourceType,
                    int $sourceId,
                    string $reversalDate,
                    ?int $reversedBy = null,
                    ?string $reason = null,
                ): PostingResultData {
                    $this->reversed = true;

                    return new PostingResultData($this->journalId, 'JRN-REV-556', 'reversed', '150000.000000', '150000.000000');
                }
            };

            $this->app->instance(FinancePostingInterface::class, $fakeFinance);
            $this->app->instance(FinanceSourceReversalInterface::class, $fakeFinance);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 20,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'TECH_1',
                'name' => 'Tech',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'R&D', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-GL-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '150000.0000',
                'hourly_rate' => '937.5000',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $adjustmentScope = [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'effective_pay_period_id' => $period->id,
                'adjustment_type' => AdjustmentType::Addition,
                'status' => AdjustmentStatus::Pending,
            ];
            $included = PayrollAdjustment::query()->create($adjustmentScope + ['amount' => '120.00', 'reason' => 'Original pay adjustment']);
            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'GL test', $userId);
            $firstDraft = $executionService->calculatePayRun((int) $payRun->id, $userId)->payslips->sole();
            $this->assertSame($included->id, $firstDraft->adjustmentSources()->sole()->adjustment_id);
            $recalculated = $executionService->calculatePayRun((int) $payRun->id, $userId)->payslips->sole();
            $this->assertNotSame($firstDraft->id, $recalculated->id);
            $this->assertFalse($firstDraft->adjustmentSources()->exists());
            $executionService->approvePayRun((int) $payRun->id, $userId);
            $late = PayrollAdjustment::query()->create($adjustmentScope + ['amount' => '50.00', 'reason' => 'Added after approval']);

            // Payout & GL Post
            $paidRun = $executionService->payPayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $paidRun->status);
            $this->assertSame($journal->id, $paidRun->finance_journal_id);
            $this->assertSame(AdjustmentStatus::Applied, $included->refresh()->status);
            $this->assertSame(AdjustmentStatus::Pending, $late->refresh()->status);
            $this->assertNull($late->applied_payslip_id);

            // Verify Finance Posting Lines Balance & Semantic Profile Contract
            $this->assertNotNull($fakeFinance->lastContext);
            $this->assertSame('payroll_pay_run', $fakeFinance->lastContext->postingProfileCode);
            $this->assertNotNull($fakeFinance->lastContext->currencyId);
            $totalDebit = '0.000000';
            $totalCredit = '0.000000';
            foreach ($fakeFinance->lastContext->lines as $line) {
                $this->assertNotEmpty($line->profileKey);
                $totalDebit = bcadd($totalDebit, $line->debit, 6);
                $totalCredit = bcadd($totalCredit, $line->credit, 6);
            }
            $this->assertSame($totalDebit, $totalCredit, 'Debits and Credits must balance perfectly.');

            // Reversal
            $reversedRun = $executionService->reversePayRun((int) $payRun->id, $userId, 'Overpaid calculation correction');
            $this->assertSame(PayRunStatus::Reversed, $reversedRun->status);
            $this->assertTrue($fakeFinance->reversed);
            $this->assertSame(PayslipStatus::Reversed, $paidRun->payslips()->first()->status);
            $this->assertSame(AdjustmentStatus::Pending, $included->refresh()->status);
            $this->assertNull($included->applied_payslip_id);
            $this->assertSame(AdjustmentStatus::Pending, $late->refresh()->status);
            $this->assertSame($included->id, $recalculated->adjustmentSources()->sole()->adjustment_id);

            $this->actingAs(UserModel::query()->findOrFail($userId));
            $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->withAnyArgs()
                ->andReturnUsing(static fn (int $actorId, int $scopeTenant, string $permission): bool => $actorId === $userId
                    && $scopeTenant === $tenantId && $permission === PayrollAuthorizationService::VIEW_PAYROLL);
            $scope = ['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId];
            $replacement = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'Replacement run', $userId);
            $calculated = $executionService->calculatePayRun((int) $replacement->id, $userId);
            $calculated->payslips->sole()->adjustmentSources()->get()->each->delete();
            $this->postJson("/api/v1/payroll/pay-runs/{$replacement->id}/approve", $scope + ['expected_version' => $calculated->row_version])->assertConflict();
            $executionService->calculatePayRun((int) $replacement->id, $userId);
            $approvedReplacement = $executionService->approvePayRun((int) $replacement->id, $userId);

            $cancelUrl = "/api/v1/payroll/adjustments/{$late->id}/cancel";
            $this->patchJson($cancelUrl, $scope)->assertUnprocessable();
            $this->patchJson($cancelUrl, $scope + ['expected_version' => 99])->assertConflict();
            $this->patchJson($cancelUrl, $scope + ['expected_version' => $late->row_version])->assertOk()
                ->assertJsonPath('data.status', 'cancelled');
            $posting = $fakeFinance->lastContext;
            $this->postJson("/api/v1/payroll/pay-runs/{$replacement->id}/pay", $scope + ['expected_version' => $approvedReplacement->row_version])->assertConflict();
            $this->assertSame(PayRunStatus::Approved, $replacement->refresh()->status);
            $this->assertSame($posting, $fakeFinance->lastContext);
            $this->assertSame(AdjustmentStatus::Pending, $included->refresh()->status);
        });
    }

    public function test_lifecycle_guardrails_prevent_mutation_of_approved_payslip_items_and_applied_adjustments(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 20,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'TECH_G',
                'name' => 'Tech Guard',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'R&D', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-GUARD-1', $dept->id, '2025-01-01', null);

            $payRun = PayrollPayRun::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'pay_run_number' => 'PR-GUARD-1',
                'pay_period_id' => $period->id,
                'salary_structure_id' => $structure->id,
                'status' => PayRunStatus::Approved,
            ]);

            $payslip = PayrollPayslip::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'payslip_number' => 'PS-GUARD-1',
                'pay_run_id' => $payRun->id,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'status' => PayslipStatus::Approved,
            ]);

            $item = PayrollPayslipItem::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'payslip_id' => $payslip->id,
                'item_type' => PayslipItemType::Earning,
                'item_code' => 'BASIC',
                'item_name' => 'Basic Salary',
                'rate' => '1000.0000',
                'hours_or_quantity' => '20.00',
                'amount' => '20000.0000',
            ]);

            // Attempting to modify or delete line item on approved payslip throws LogicException
            try {
                $item->update(['amount' => '25000.0000']);
                $this->fail('Expected LogicException on modifying item of approved payslip.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Line items cannot be modified', $e->getMessage());
            }

            try {
                $item->delete();
                $this->fail('Expected LogicException on deleting item of approved payslip.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Line items cannot be deleted', $e->getMessage());
            }

            // Applied adjustment guardrail
            $adjustment = PayrollAdjustment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Addition,
                'amount' => '2000.0000',
                'status' => AdjustmentStatus::Applied,
                'applied_payslip_id' => $payslip->id,
                'reason' => 'Bonus',
            ]);

            try {
                $adjustment->update(['amount' => '3000.0000']);
                $this->fail('Expected LogicException on modifying applied adjustment.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Applied adjustments cannot be modified directly', $e->getMessage());
            }

            try {
                $adjustment->update(['status' => AdjustmentStatus::Pending, 'amount' => '3000.0000']);
                $this->fail('Expected LogicException on piggybacking amount mutation onto status transition.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Applied adjustments cannot be modified directly', $e->getMessage());
            } finally {
                $adjustment->refresh();
            }

            try {
                $payslip->update(['status' => PayslipStatus::Paid, 'net_pay' => '999999.0000']);
                $this->fail('Expected LogicException on piggybacking net_pay mutation onto payslip status transition.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Approved or Paid payslips cannot be updated directly', $e->getMessage());
            } finally {
                $payslip->refresh();
            }

            try {
                $payRun->update(['status' => PayRunStatus::Paid, 'total_net_pay' => '999999.0000']);
                $this->fail('Expected LogicException on piggybacking total_net_pay mutation onto payRun status transition.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Approved or Paid pay runs cannot have their operational totals modified in place', $e->getMessage());
            } finally {
                $payRun->refresh();
            }

            try {
                $adjustment->delete();
                $this->fail('Expected LogicException on deleting applied adjustment.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Applied adjustments cannot be deleted', $e->getMessage());
            }
        });
    }

    public function test_employee_loan_and_salary_advance_deduction_and_lifecycle_guardrails(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => 'loan-tester-'.Str::lower(Str::random(8)).'@example.test',
        ]);

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId, $userId): void {
            $finance = $this->bindFakeFinance($tenantId, $orgUnitId);
            $loanService = app(PayrollLoanService::class);
            $executionService = app(PayRunExecutionService::class);

            // 1. Setup Employee & Salary
            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Engineering', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-LN-1', $dept->id, '2025-01-01', null);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'LOAN_STRUCT',
                'name' => 'Loan Test Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '100000.0000',
                'hourly_rate' => '625.0000',
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'July 2026',
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31',
                'total_working_days' => 22,
                'cycle_type' => PayrollCycleType::Monthly,
                'is_closed' => false,
            ]);

            // 2. Apply for Loan: $60,000, 12 months, Installment $5,000
            $loan = $loanService->applyLoan([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'loan_type' => LoanType::Loan,
                'principal_amount' => '60000.0000',
                'annual_interest_rate' => '0.00',
                'term_months' => 12,
                'notes' => 'Home equipment loan',
            ]);

            $this->assertSame(LoanStatus::Draft, $loan->status);
            $this->assertEquals('5000.000000', $loan->monthly_installment);

            // Approve and Disburse Loan
            $loanService->approveLoan($loan, $userId);
            $loanService->disburseLoan($loan, '2026-07-01');
            $this->assertSame(LoanStatus::Active, $loan->status);

            // 3. Apply for Salary Advance: $15,000 (1-month immediate recovery)
            $advance = $loanService->applyLoan([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'loan_type' => LoanType::Advance,
                'principal_amount' => '15000.0000',
                'notes' => 'Medical advance',
            ]);

            $loanService->approveLoan($advance, $userId);
            $loanService->disburseLoan($advance, '2026-07-05');
            $this->assertSame(LoanStatus::Active, $advance->status);

            // 4. Calculate Pay Run
            $payRun = $executionService->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'July run', $userId);
            $calculatedRun = $executionService->calculatePayRun($payRun->id, $userId);

            $this->assertSame(PayRunStatus::Calculated, $calculatedRun->status);
            $payslip = PayrollPayslip::query()->with('items')->where('pay_run_id', $payRun->id)->firstOrFail();

            // Total Deductions should include $5,000 loan installment + $15,000 advance = $20,000
            $this->assertEquals('20000.000000', $payslip->total_deductions);
            // Net Pay = $100,000 - $20,000 = $80,000
            $this->assertEquals('80000.000000', $payslip->net_pay);

            $loanItem = $payslip->items->firstWhere('item_code', 'LOAN_REPAYMENT');
            $advanceItem = $payslip->items->firstWhere('item_code', 'SALARY_ADVANCE_RECOVERY');
            $this->assertNotNull($loanItem);
            $this->assertNotNull($advanceItem);
            $this->assertEquals('5000.000000', $loanItem->amount);
            $this->assertEquals('15000.000000', $advanceItem->amount);
            $loanSource = $loanItem->loanSource()->firstOrFail();
            $this->assertSame($loan->id, $loanSource->loan_id);
            $this->assertSame($loan->row_version, $loanSource->loan_version);
            $loanSource->delete();
            try {
                $executionService->approvePayRun($payRun->id, $userId);
                $this->fail('An unlinked legacy deduction cannot be approved.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('without a matching source record', $exception->getMessage());
            }
            $executionService->calculatePayRun($payRun->id, $userId);

            // 5. Approve & Pay Run
            $overlapping = $executionService->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'Overlapping run', $userId);
            $executionService->calculatePayRun($overlapping->id, $userId);
            $executionService->approvePayRun($overlapping->id, $userId);
            $executionService->approvePayRun($payRun->id, $userId);
            $paidRun = $executionService->payPayRun($payRun->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $paidRun->status);

            // Loan should have remaining balance $55,000 and remain Active
            $loan->refresh();
            $this->assertSame(LoanStatus::Active, $loan->status);
            $this->assertEquals('55000.000000', $loan->balance_remaining);
            $this->assertEquals('5000.000000', $loan->total_paid);

            // Advance should have remaining balance $0.00 and transition to Completed
            $advance->refresh();
            $this->assertSame(LoanStatus::Completed, $advance->status);
            $this->assertEquals('0.000000', $advance->balance_remaining);
            $this->assertEquals('15000.000000', $advance->total_paid);

            $firstPayment = $finance->lastContext;
            try {
                $executionService->payPayRun($overlapping->id, $userId);
                $this->fail('An older approved calculation cannot deduct the same advance again.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('loan or salary advance', $exception->getMessage());
            }
            $this->assertSame($firstPayment, $finance->lastContext);
            $this->assertSame(PayRunStatus::Approved, $overlapping->refresh()->status);
            $this->assertSame('15000.000000', $advance->refresh()->total_paid);
            $this->assertSame(1, $advance->repayments()->count());
            $executionService->reversePayRun($overlapping->id, $userId, 'Replace outdated calculation');
            $replacement = $executionService->createPayRun($tenantId, $period->id, $structure->id, 'standard', 'Replacement run', $userId);
            $replacement = $executionService->calculatePayRun($replacement->id, $userId);
            $this->assertSame('0.000000', $replacement->total_deductions);
            $executionService->approvePayRun($replacement->id, $userId);
            try {
                $executionService->payPayRun($replacement->id, $userId);
                $this->fail('An overlapping run cannot pay the same employee a second basic salary for the period.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('basic salary has already been paid', $exception->getMessage());
            }
            $this->assertSame($firstPayment, $finance->lastContext);
            $executionService->reversePayRun($replacement->id, $userId, 'Replace duplicate salary calculation');

            $overlappingPeriod = PayrollPayPeriod::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'Overlapping payroll dates',
                'period_start' => '2026-07-25',
                'period_end' => '2026-08-10',
                'payout_date' => '2026-08-10',
                'total_working_days' => 12,
                'cycle_type' => PayrollCycleType::Monthly,
            ]);
            $alternateRun = $executionService->createPayRun($tenantId, $overlappingPeriod->id, $structure->id, userId: $userId);
            $executionService->calculatePayRun($alternateRun->id, $userId);
            $executionService->approvePayRun($alternateRun->id, $userId);
            try {
                $executionService->payPayRun($alternateRun->id, $userId);
                $this->fail('An overlapping pay period cannot pay the same employee a second basic salary.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('basic salary has already been paid', $exception->getMessage());
            }
            $this->assertSame($firstPayment, $finance->lastContext);

            // 6. Test Lifecycle Guardrails
            try {
                $loan->delete();
                $this->fail('Expected LogicException on deleting active loan.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Cannot delete loan in "active" status', $e->getMessage());
            }

            try {
                $advance->update(['principal_amount' => '20000.0000']);
                $this->fail('Expected LogicException on altering terms of completed loan.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Cannot alter financial terms of a completed loan', $e->getMessage());
            } finally {
                $advance->refresh();
            }

            try {
                $loan->update(['principal_amount' => '70000.0000']);
                $this->fail('Expected LogicException on altering terms of active loan.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Cannot alter financial terms of an active loan', $e->getMessage());
            } finally {
                $loan->refresh();
            }

            $deductedRepayment = $loan->repayments()->firstOrFail();
            try {
                $deductedRepayment->update(['principal_amount' => '9999.0000']);
                $this->fail('Expected LogicException on modifying deducted loan repayment.');
            } catch (LogicException $e) {
                $this->assertStringContainsString('Deducted loan repayment records are immutable audit records', $e->getMessage());
            } finally {
                $deductedRepayment->refresh();
            }

            // 7. Reverse Pay Run
            $reversedRun = $executionService->reversePayRun($payRun->id, $userId, 'Testing reversal');
            $this->assertSame(PayRunStatus::Reversed, $reversedRun->status);
            $loanService->reverseRepayment($deductedRepayment, 'Retried reversal');

            $loan->refresh();
            $this->assertEquals('60000.000000', $loan->balance_remaining);
            $this->assertEquals('0.000000', $loan->total_paid);

            $advance->refresh();
            $this->assertSame(LoanStatus::Active, $advance->status);
            $this->assertEquals('15000.000000', $advance->balance_remaining);
            $this->assertEquals('0.000000', $advance->total_paid);

            $roundedLoan = $loanService->applyLoan([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'loan_type' => LoanType::Loan,
                'principal_amount' => '100.00',
                'term_months' => 3,
            ]);
            $loanService->approveLoan($roundedLoan, $userId);
            $loanService->disburseLoan($roundedLoan, '2026-08-01');
            $historicalDraft = $executionService->createPayRun($tenantId, $period->id, $structure->id, userId: $userId);
            $historical = $executionService->calculatePayRun($historicalDraft->id, $userId);
            $historicalLoanReferences = $historical->payslips->flatMap->items->pluck('item_name')->implode(' ');
            $this->assertStringNotContainsString($roundedLoan->loan_reference, $historicalLoanReferences);
            foreach (['2026-08' => 31, '2026-09' => 30, '2026-10' => 31] as $month => $lastDay) {
                $nextPeriod = PayrollPayPeriod::query()->create([
                    'tenant_id' => $tenantId,
                    'organization_unit_id' => $orgUnitId,
                    'name' => $month,
                    'period_start' => $month.'-01',
                    'period_end' => $month.'-'.$lastDay,
                    'payout_date' => $month.'-'.$lastDay,
                    'total_working_days' => 22,
                    'cycle_type' => PayrollCycleType::Monthly,
                ]);
                $nextRun = $executionService->createPayRun($tenantId, $nextPeriod->id, $structure->id, userId: $userId);
                $executionService->calculatePayRun($nextRun->id, $userId);
                $executionService->approvePayRun($nextRun->id, $userId);
                $executionService->payPayRun($nextRun->id, $userId);
            }

            $roundedLoan->refresh();
            $this->assertSame(LoanStatus::Completed, $roundedLoan->status);
            $this->assertSame('100.000000', $roundedLoan->total_paid);
            $this->assertSame('0.000000', $roundedLoan->balance_remaining);
            $this->assertSame('33.333400', (string) $roundedLoan->repayments()->latest('id')->firstOrFail()->total_repaid);
        });
    }

    public function test_retroactive_pay_arrears_calculation_across_historical_periods(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => 'retro-tester-'.Str::lower(Str::random(8)).'@example.test',
        ]);

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId, $userId): void {
            $this->bindFakeFinance($tenantId, $orgUnitId);
            $executionService = app(PayRunExecutionService::class);
            $retroService = app(PayrollRetroactivePayService::class);

            // 1. Setup Employee & Structure ($100,000 base)
            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Product', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-RETRO-1', $dept->id, '2025-01-01', null);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'RETRO_STRUCT',
                'name' => 'Retro Test Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $assignment = PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '100000.0000',
                'hourly_rate' => '625.0000',
                'payment_method' => PayrollPaymentMethod::BankTransfer,
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            // Past Paid Period (May 2026)
            $mayPeriod = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'May 2026',
                'period_start' => '2026-05-01',
                'period_end' => '2026-05-31',
                'payout_date' => '2026-05-31',
                'total_working_days' => 21,
                'cycle_type' => PayrollCycleType::Monthly,
                'is_closed' => true,
            ]);

            $mayRun = $executionService->createPayRun($tenantId, $mayPeriod->id, $structure->id, 'standard', 'May Run', $userId);
            $executionService->calculatePayRun($mayRun->id, $userId);
            $executionService->approvePayRun($mayRun->id, $userId);
            $executionService->payPayRun($mayRun->id, $userId);

            $mayPayslip = PayrollPayslip::query()->where('pay_run_id', $mayRun->id)->firstOrFail();
            $this->assertEquals('100000.000000', $mayPayslip->gross_pay);

            // Target Upcoming Period (June 2026)
            $junePeriod = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'June 2026',
                'period_start' => '2026-06-01',
                'period_end' => '2026-06-30',
                'payout_date' => '2026-06-30',
                'total_working_days' => 22,
                'cycle_type' => PayrollCycleType::Monthly,
                'is_closed' => false,
            ]);

            // 2. Employee gets retroactive salary increment to $130,000 effective from 2026-05-01
            $assignment->update([
                'base_salary' => '130000.0000',
                'effective_from' => '2026-05-01',
            ]);

            // 3. Compute Arrears
            $adjustment = $retroService->calculateSalaryArrears(
                tenantId: $tenantId,
                employeeId: $employee->id,
                effectiveFromDate: '2026-05-01',
                targetPayPeriodId: $junePeriod->id,
                userId: $userId,
            );

            $this->assertNotNull($adjustment);
            $this->assertSame(AdjustmentType::RetroPay, $adjustment->adjustment_type);
            // Difference is $130,000 - $100,000 = $30,000 for May
            $this->assertEquals('30000.000000', $adjustment->amount);
            $this->assertSame(AdjustmentStatus::Pending, $adjustment->status);
            $source = $adjustment->retroactivePaySources()->firstOrFail();
            $this->assertEquals($mayPayslip->id, $source->historical_payslip_id);
            $this->assertSame('30000.000000', $source->amount);
            $this->assertNull($retroService->calculateSalaryArrears($tenantId, $employee->id, '2026-05-01', $junePeriod->id, $userId));

            // Historical May payslip remains strictly immutable!
            $mayPayslip->refresh();
            $this->assertEquals('100000.000000', $mayPayslip->gross_pay);

            // 4. Calculate June Pay Run - should include $130,000 June basic + $30,000 retro adjustment = $160,000 Gross
            $juneRun = $executionService->createPayRun($tenantId, $junePeriod->id, $structure->id, 'standard', 'June Run', $userId);
            $calculatedJune = $executionService->calculatePayRun($juneRun->id, $userId);

            $this->assertEquals('160000.000000', $calculatedJune->total_gross_pay);
            $junePayslip = PayrollPayslip::query()->with('items')->where('pay_run_id', $juneRun->id)->firstOrFail();

            $retroItem = $junePayslip->items->firstWhere('item_code', 'ADJ_retro_pay');
            $this->assertNotNull($retroItem);
            $this->assertEquals('30000.000000', $retroItem->amount);

            $assignment->update(['base_salary' => '135000.0000']);
            $difference = $retroService->calculateSalaryArrears($tenantId, $employee->id, '2026-05-01', $junePeriod->id, $userId);
            $this->assertNotNull($difference);
            $this->assertSame('5000.000000', $difference->amount);
            $adjustment->update(['status' => AdjustmentStatus::Cancelled]);
            $released = $retroService->calculateSalaryArrears($tenantId, $employee->id, '2026-05-01', $junePeriod->id, $userId);
            $this->assertNotNull($released);
            $this->assertSame('30000.000000', $released->amount);

            $executionService->calculatePayRun($juneRun->id, $userId);
            $executionService->approvePayRun($juneRun->id, $userId);
            $executionService->payPayRun($juneRun->id, $userId);
            try {
                $executionService->reversePayRun($mayRun->id, $userId, 'Reverse the historical pay run');
                $this->fail('The source run cannot be reversed while its retroactive payment is posted.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $executionService->reversePayRun($juneRun->id, $userId, 'Reverse the dependent retroactive payment');
            $executionService->reversePayRun($mayRun->id, $userId, 'Reverse the historical pay run');

            $juneReplacement = $executionService->createPayRun($tenantId, $junePeriod->id, $structure->id, userId: $userId);
            $executionService->calculatePayRun($juneReplacement->id, $userId);
            try {
                $executionService->approvePayRun($juneReplacement->id, $userId);
                $this->fail('A historical payslip must remain paid before a dependent adjustment can be approved.');
            } catch (HttpException $exception) {
                $this->assertSame(409, $exception->getStatusCode());
                $this->assertStringContainsString('historical payslip included in retroactive pay', $exception->getMessage());
            }
        });
    }

    public function test_pay_run_posts_to_real_finance_posting_profile_and_reverses(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-real-gl-'.Str::lower(Str::random(8)).'@example.test',
            ]);
            TenantModel::query()->whereKey($tenantId)->update(['code' => 'AUTOERP']);
            $this->seed(FinanceSeeder::class);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'July 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-07-01',
                'period_end' => '2026-07-31',
                'payout_date' => '2026-07-31',
                'total_working_days' => 22,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'FIN_REAL_1',
                'name' => 'Finance Real Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Operations', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-REAL-GL-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '120000.000000',
                'hourly_rate' => '681.818182',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'Real Finance GL', $userId);
            $executionService->calculatePayRun((int) $payRun->id, $userId);
            $executionService->approvePayRun((int) $payRun->id, $userId);

            $paidRun = $executionService->payPayRun((int) $payRun->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $paidRun->status);
            $this->assertNotNull($paidRun->finance_journal_id);

            $journal = FinanceJournalEntry::query()->with('lines')->findOrFail($paidRun->finance_journal_id);
            $this->assertSame(JournalStatus::Posted, $journal->status);
            $this->assertSame($journal->total_debit, $journal->total_credit);
            $this->assertSame('120000.000000', (string) $journal->total_debit);
            $this->assertGreaterThanOrEqual(2, $journal->lines->count());

            $reversedRun = $executionService->reversePayRun((int) $payRun->id, $userId, 'Real finance reversal check');
            $this->assertSame(PayRunStatus::Reversed, $reversedRun->status);
            $journal->refresh();
            $this->assertSame(JournalStatus::Reversed, $journal->status);

            $additionalEmployee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-REAL-GL-2', $dept->id, '2025-01-01', null);
            PayrollEmployeeSalaryAssignment::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $additionalEmployee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '95000.000000',
                'hourly_rate' => '500.000000',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);
            $replacement = $executionService->createReplacement($tenantId, $reversedRun->id, $userId, $reversedRun->row_version);
            $this->assertSame($reversedRun->id, $replacement->replacementSource()->firstOrFail()->original_pay_run_id);
            $calculated = $executionService->calculatePayRun($replacement->id, $userId);
            $this->assertSame([$employee->id], $calculated->payslips->pluck('employee_id')->all());
            $executionService->approvePayRun($replacement->id, $userId);
            $repaid = $executionService->payPayRun($replacement->id, $userId);
            $this->assertSame(PayRunStatus::Paid, $repaid->status);
            $this->assertNotSame($paidRun->finance_journal_id, $repaid->finance_journal_id);
            $this->assertSame('120000.000000', (string) $repaid->total_net_pay);

            $additionalPay = PayrollAdjustment::query()->create([
                'tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'employee_id' => $employee->id,
                'adjustment_type' => AdjustmentType::Addition, 'amount' => '6000.00', 'effective_pay_period_id' => $period->id,
                'reason' => 'Approved additional payment',
            ]);
            $supplementary = $executionService->createOffCycleRun($tenantId, $orgUnitId, $userId, new CreateOffCyclePayRunData(
                payPeriodId: (int) $period->id, type: PayRunType::Supplementary,
                adjustmentVersions: [$additionalPay->id => $additionalPay->row_version], employeeContribution: '25.00',
                employerContribution: '50.00', withholdingTax: '100.00', assessmentReference: 'Reviewed payment assessment',
            ));
            $this->assertSame('6000.000000', $supplementary->total_gross_pay);
            $this->assertSame('5875.000000', $supplementary->total_net_pay);
            $regularDraft = $executionService->createPayRun($tenantId, $period->id, $structure->id, userId: $userId);
            $regularDraft = $executionService->calculatePayRun($regularDraft->id, $userId);
            $this->assertFalse($regularDraft->payslips->firstWhere('employee_id', $employee->id)->items->contains('item_code', 'ADJ_addition'));
            $executionService->approvePayRun($supplementary->id, $userId);
            $supplementary = $executionService->payPayRun($supplementary->id, $userId);
            $supplementaryJournal = FinanceJournalEntry::query()->findOrFail($supplementary->finance_journal_id);
            $this->assertSame('6050.000000', $supplementaryJournal->total_debit);
            $this->assertSame($supplementaryJournal->total_debit, $supplementaryJournal->total_credit);
            $this->assertSame(AdjustmentStatus::Applied, $additionalPay->refresh()->status);

            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('Reversed pay runs cannot be changed.');
            $reversedRun->update(['total_net_pay' => '1.000000']);
        });
    }

    public function test_payroll_journal_posting_throws_when_tenant_base_currency_is_missing(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId, $orgUnitId): void {
            $userId = TenantUserFixture::create([
                'tenant_id' => $tenantId,
                'email' => 'payroll-nocur-'.Str::lower(Str::random(8)).'@example.test',
            ]);
            TenantModel::query()->whereKey($tenantId)->update(['base_currency_id' => null]);

            $period = PayrollPayPeriod::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'name' => 'August 2026',
                'cycle_type' => PayrollCycleType::Monthly,
                'period_start' => '2026-08-01',
                'period_end' => '2026-08-31',
                'payout_date' => '2026-08-31',
                'total_working_days' => 21,
            ]);

            $structure = PayrollSalaryStructure::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'code' => 'NO_CUR_1',
                'name' => 'No Currency Structure',
                'cycle_type' => PayrollCycleType::Monthly,
                'is_active' => true,
            ]);

            $dept = app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Finance', $orgUnitId));
            $employee = $this->createEmployee($tenantId, $orgUnitId, 'EMP-NOCUR-1', $dept->id, '2025-01-01', null);

            PayrollEmployeeSalaryAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgUnitId,
                'employee_id' => $employee->id,
                'salary_structure_id' => $structure->id,
                'base_salary' => '80000.000000',
                'hourly_rate' => '476.190476',
                'effective_from' => '2026-01-01',
                'is_active' => true,
            ]);

            $executionService = app(PayRunExecutionService::class);
            $payRun = $executionService->createPayRun($tenantId, (int) $period->id, (int) $structure->id, 'standard', 'Missing Currency', $userId);
            $executionService->calculatePayRun((int) $payRun->id, $userId);
            $executionService->approvePayRun((int) $payRun->id, $userId);

            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Tenant base currency must be configured before posting payroll journals.');

            $executionService->payPayRun((int) $payRun->id, $userId);
        });
    }

    private function bindFakeFinance(int $tenantId, int $orgUnitId): object
    {
        $journal = FinanceJournalEntry::forceCreate([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'journal_number' => 'JRN-PAYROLL-TEST-'.Str::upper(Str::random(4)),
            'journal_type' => JournalType::General,
            'status' => JournalStatus::Posted,
            'journal_date' => now()->toDateString(),
            'source_module' => 'payroll',
            'source_type' => 'payroll_pay_run',
            'source_id' => 1,
            'source_key' => 'payroll_pay_run:1',
            'total_debit' => '150000.000000',
            'total_credit' => '150000.000000',
        ]);

        $fakeFinance = new class($journal->id) implements FinancePostingInterface, FinanceSourceReversalInterface
        {
            public ?PostingContext $lastContext = null;

            public bool $reversed = false;

            public function __construct(private readonly int $journalId) {}

            public function createDraftJournal(PostingContext $request): PostingResultData
            {
                return new PostingResultData($this->journalId, 'JRN-DRAFT', 'draft', '0.000000', '0.000000');
            }

            public function validatePosting(PostingContext $request): void {}

            public function post(PostingContext $request, ?int $postedBy = null): PostingResultData
            {
                $this->lastContext = $request;

                return new PostingResultData($this->journalId, 'JRN-PAYROLL-TEST', 'posted', '150000.000000', '150000.000000');
            }

            public function postJournal(int $journalId, ?int $postedBy = null): PostingResultData
            {
                return new PostingResultData($journalId, 'JRN-POSTED', 'posted', '150000.000000', '150000.000000');
            }

            public function reverseJournal(int $journalId, string $reversalDate, ?int $reversedBy = null, ?string $reason = null): PostingResultData
            {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-TEST', 'reversed', '150000.000000', '150000.000000');
            }

            public function reverseSource(
                int $tenantId,
                ?int $organizationUnitId,
                string $sourceModule,
                string $sourceType,
                int $sourceId,
                string $reversalDate,
                ?int $reversedBy = null,
                ?string $reason = null,
            ): PostingResultData {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-TEST', 'reversed', '150000.000000', '150000.000000');
            }
        };

        $this->app->instance(FinancePostingInterface::class, $fakeFinance);
        $this->app->instance(FinanceSourceReversalInterface::class, $fakeFinance);

        return $fakeFinance;
    }

    private function createEmployee(int $tenantId, int $orgUnitId, string $number, int $departmentId, ?string $joinedDate, ?string $resignedDate): HrEmployee
    {
        return app(EmployeeCreationService::class)->create(new CreateEmployeeData(
            tenantId: $tenantId,
            organizationUnitId: $orgUnitId,
            employeeNumber: $number,
            firstName: $number,
            displayName: $number,
            departmentId: $departmentId,
            joinedDate: $joinedDate,
            resignedDate: $resignedDate,
            status: EmployeeStatus::Active,
        ));
    }

    private function scope(): array
    {
        $suffix = Str::upper(Str::random(8));
        $currencyId = CurrencyFixture::create([
            'name' => "Payroll Currency {$suffix}",
            'symbol' => 'P',
        ]);
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => "TEN-PAY-{$suffix}",
            'name' => "Payroll Tenant {$suffix}",
            'slug' => 'pay-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'base_currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $organizationId = (int) OrganizationUnitFixture::create([
            'tenant_id' => $tenantId,
            'name' => "Payroll Org {$suffix}",
            'code' => "ORG-{$suffix}",
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$tenantId, $organizationId, $currencyId];
    }
}
