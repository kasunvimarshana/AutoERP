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
use Modules\Core\Contracts\TenantAccessProvisionerInterface;
use Modules\Finance\Contracts\FinancePostingInterface;
use Modules\Finance\Contracts\FinanceSourceReversalInterface;
use Modules\Finance\DTOs\PostingContext;
use Modules\Finance\DTOs\PostingResultData;
use Modules\Finance\Enums\JournalStatus;
use Modules\Finance\Enums\JournalType;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Hr\DTOs\CreateEmployeeData;
use Modules\Hr\DTOs\HrDepartmentData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Services\EmployeeCreationService;
use Modules\Hr\Services\HrDepartmentService;
use Modules\Payroll\Enums\PayRunStatus;
use Modules\User\Constants\UserGuard;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class PayrollApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trustTenantScopedRequestContextFromPayload();
    }

    public function test_api_crud_endpoints_and_pay_run_workflow(): void
    {
        [$tenantId, $orgUnitId] = $this->scope();
        $email = 'payroll-api-'.Str::lower(Str::random(8)).'@example.test';
        $userId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => $email,
            'password' => 'secret-password',
        ]);

        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'user_id' => $userId,
            'status' => 'active',
            'is_default' => true,
            'default_marker' => 'default',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        TenantAuthenticationFixture::provision($tenantId, $userId, $email);

        $provisioned = $this->withTenantExecutionContext(
            $tenantId,
            static fn (): array => app(TenantAccessProvisionerInterface::class)->provision($tenantId),
        );
        DB::table('user_roles')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'role_id' => $provisioned['role_id'],
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $token = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $orgUnitId,
            'identifier' => $email,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Tenant-Id' => (string) $tenantId,
        ];

        // Mock Finance posting
        $journal = $this->withTenantExecutionContext($tenantId, fn () => FinanceJournalEntry::forceCreate([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'journal_number' => 'JRN-API-101',
            'journal_type' => JournalType::General,
            'status' => JournalStatus::Posted,
            'journal_date' => now()->toDateString(),
            'source_module' => 'payroll',
            'source_type' => 'payroll_pay_run',
            'source_id' => 1,
            'source_key' => 'payroll_pay_run:api:1',
            'total_debit' => '100000.000000',
            'total_credit' => '100000.000000',
        ]));

        $fakeFinance = new class($journal->id) implements FinancePostingInterface, FinanceSourceReversalInterface
        {
            public bool $reversed = false;

            public function __construct(private readonly int $journalId) {}

            public function createDraftJournal(PostingContext $request): PostingResultData
            {
                return new PostingResultData($this->journalId, 'JRN-DRAFT', 'draft', '0.000000', '0.000000');
            }

            public function validatePosting(PostingContext $request): void {}

            public function post(PostingContext $request, ?int $postedBy = null): PostingResultData
            {
                return new PostingResultData($this->journalId, 'JRN-API-101', 'posted', '100000.000000', '100000.000000');
            }

            public function postJournal(int $journalId, ?int $postedBy = null): PostingResultData
            {
                return new PostingResultData($journalId, 'JRN-POSTED', 'posted', '100000.000000', '100000.000000');
            }

            public function reverseJournal(int $journalId, string $reversalDate, ?int $reversedBy = null, ?string $reason = null): PostingResultData
            {
                $this->reversed = true;

                return new PostingResultData($this->journalId, 'JRN-REV-101', 'reversed', '100000.000000', '100000.000000');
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

                return new PostingResultData($this->journalId, 'JRN-REV-101', 'reversed', '100000.000000', '100000.000000');
            }
        };

        $this->app->instance(FinancePostingInterface::class, $fakeFinance);
        $this->app->instance(FinanceSourceReversalInterface::class, $fakeFinance);

        // 1. Create Component via API
        $compResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/components', [
            'tenant_id' => $tenantId,
            'code' => 'HOUSING',
            'name' => 'Housing Allowance',
            'type' => 'earning',
            'calculation_type' => 'fixed',
            'is_taxable' => true,
            'is_statutory_base' => false,
        ]);
        $compResp->assertStatus(201);
        $compId = $compResp->json('data.id');

        // 2. List Components (paginated)
        $listComp = $this->withHeaders($headers)->getJson("/api/v1/payroll/components?tenant_id={$tenantId}&per_page=10");
        $listComp->assertStatus(200);
        $this->assertNotEmpty($listComp->json('data'));
        $this->assertSame(10, $listComp->json('per_page'));

        // 2b. Update Component with optimistic concurrency check
        $compVersion = (int) ($compResp->json('data.row_version') ?? 1);
        $this->withHeaders($headers)->putJson("/api/v1/payroll/components/{$compId}", [
            'tenant_id' => $tenantId,
            'expected_version' => $compVersion + 99,
            'name' => 'Stale Update',
        ])->assertStatus(409);

        $updateCompResp = $this->withHeaders($headers)->putJson("/api/v1/payroll/components/{$compId}", [
            'tenant_id' => $tenantId,
            'expected_version' => $compVersion,
            'name' => 'Housing Allowance Updated',
        ])->assertStatus(200);
        $this->assertSame($compVersion + 1, (int) $updateCompResp->json('data.row_version'));

        // 3. Create Structure via API
        $structResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/structures', [
            'tenant_id' => $tenantId,
            'code' => 'EXECUTIVE',
            'name' => 'Executive Grade Structure',
            'cycle_type' => 'monthly',
            'items' => [
                [
                    'salary_component_id' => $compId,
                    'calculation_type' => 'fixed',
                    'amount_or_rate' => 25000,
                    'sort_order' => 1,
                ],
            ],
        ]);
        $structResp->assertStatus(201);
        $structId = $structResp->json('data.id');

        $this->withHeaders($headers)->putJson("/api/v1/payroll/structures/{$structId}", [
            'tenant_id' => $tenantId, 'expected_version' => $structResp->json('data.row_version'),
            'items' => [['salary_component_id' => $compId, 'calculation_type' => 'formula', 'amount_or_rate' => '1']],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.calculation_type');
        $this->withHeaders($headers)->putJson("/api/v1/payroll/structures/{$structId}", [
            'tenant_id' => $tenantId, 'expected_version' => $structResp->json('data.row_version'),
            'items' => [['salary_component_id' => $compId, 'calculation_type' => 'percentage', 'amount_or_rate' => '5', 'percentage_basis_component_id' => $compId]],
        ])->assertUnprocessable()->assertJsonValidationErrors('items.0.percentage_basis_component_id');

        // 4. Create Employee & Assign Compensation
        $dept = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(HrDepartmentService::class)->create(new HrDepartmentData($tenantId, 'DEP-'.Str::random(4), 'Executive', $orgUnitId))
        );
        $employee = $this->withTenantExecutionContext(
            $tenantId,
            fn () => app(EmployeeCreationService::class)->create(new CreateEmployeeData(
                tenantId: $tenantId,
                organizationUnitId: $orgUnitId,
                employeeNumber: 'EMP-API-1',
                firstName: 'Ruwan',
                displayName: 'Ruwan Silva',
                departmentId: $dept->id,
                status: EmployeeStatus::Active,
            ))
        );

        $this->withTenantExecutionContext($tenantId, fn () => app(EmployeeCreationService::class)->create(new CreateEmployeeData(
            tenantId: $tenantId, employeeNumber: 'EMP-API-SHARED', firstName: 'Shared', displayName: 'Shared Employee', status: EmployeeStatus::Active,
        )));
        $workspaceQuery = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'for_salary_assignment' => 1]);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/employees/lookup?'.$workspaceQuery)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.employee_number', 'EMP-API-1');

        $assignResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'salary_structure_id' => $structId,
            'base_salary' => 150000,
            'hourly_rate' => 937.5,
            'effective_from' => '2026-01-01',
        ]);
        $assignResp->assertStatus(201);

        $assignmentId = (int) $assignResp->json('data.id');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/assignments/{$assignmentId}?tenant_id={$tenantId}")
            ->assertOk()->assertJsonPath('data.employee.display_name', 'Ruwan Silva')
            ->assertJsonMissingPath('data.employee.user_id')->assertJsonMissingPath('data.employee.email');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/assignments', [
            'tenant_id' => $tenantId, 'employee_id' => $employee->id, 'salary_structure_id' => $structId,
            'base_salary' => 160000, 'effective_from' => '2026-05-01',
        ])->assertUnprocessable()->assertJsonValidationErrors('effective_from');
        $this->withHeaders($headers)->putJson("/api/v1/payroll/assignments/{$assignmentId}", [
            'tenant_id' => $tenantId, 'base_salary' => 160000,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->withHeaders($headers)->putJson("/api/v1/payroll/assignments/{$assignmentId}", [
            'tenant_id' => $tenantId, 'expected_version' => $assignResp->json('data.row_version'), 'effective_to' => '2025-12-31',
        ])->assertUnprocessable()->assertJsonValidationErrors('effective_to');

        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', [
            'tenant_id' => $tenantId, 'code' => 'OVERLAPPING', 'name' => 'Overlapping bands', 'effective_year' => 2026,
            'brackets' => [
                ['bracket_order' => 1, 'threshold_from' => '0', 'threshold_to' => '200000', 'rate_percentage' => '10'],
                ['bracket_order' => 2, 'threshold_from' => '100000', 'rate_percentage' => '20'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('brackets.1.threshold_from');

        $validTax = [
            'tenant_id' => $tenantId, 'code' => 'FUTURE', 'name' => 'Future tax bands', 'effective_year' => 2030,
            'brackets' => [['bracket_order' => 1, 'threshold_from' => '0', 'rate_percentage' => '5']],
        ];
        $taxResponse = $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', $validTax)->assertCreated();
        $this->withHeaders($headers)->postJson('/api/v1/payroll/tax-tables', array_replace($validTax, ['code' => 'DUPLICATE_YEAR']))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_year');
        $this->withHeaders($headers)->putJson('/api/v1/payroll/tax-tables/'.$taxResponse->json('data.id'), [
            'tenant_id' => $tenantId, 'expected_version' => $taxResponse->json('data.row_version'), 'brackets' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('brackets');

        // 5. Create Pay Period
        $periodResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/periods', [
            'tenant_id' => $tenantId,
            'name' => 'May 2026 Monthly',
            'cycle_type' => 'monthly',
            'period_start' => '2026-05-01',
            'period_end' => '2026-05-31',
            'payout_date' => '2026-05-31',
            'total_working_days' => 21,
        ]);
        $periodResp->assertStatus(201);
        $periodId = $periodResp->json('data.id');
        $otherPeriod = $this->withHeaders($headers)->postJson('/api/v1/payroll/periods', [
            'tenant_id' => $tenantId,
            'name' => 'June 2026 Monthly',
            'cycle_type' => 'monthly',
            'period_start' => '2026-06-01',
            'period_end' => '2026-06-30',
            'payout_date' => '2026-06-30',
            'total_working_days' => 22,
        ])->assertCreated()->json('data.id');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/periods?tenant_id={$tenantId}&search=May&per_page=1")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $periodId);
        $this->withHeaders($headers)->getJson("/api/v1/payroll/periods?tenant_id={$tenantId}&per_page=1&page=2")
            ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('data.0.id', $periodId);

        // 6. Create Pay Run
        $payRunResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId,
            'pay_period_id' => $periodId,
            'salary_structure_id' => $structId,
        ]);
        $payRunResp->assertStatus(201);
        $payRunId = $payRunResp->json('data.id');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId,
            'pay_period_id' => $otherPeriod,
        ])->assertCreated();
        $this->withHeaders($headers)->getJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}&pay_period_id={$periodId}&per_page=1")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $payRunId);

        // 7. Calculate Pay Run via API (with optimistic concurrency check)
        $payRunVersion = (int) $payRunResp->json('data.row_version');
        foreach (['calculate', 'approve', 'pay', 'reverse'] as $action) {
            $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/{$action}", [
                'tenant_id' => $tenantId,
                'reason' => 'Payroll review',
            ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        }
        $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/calculate", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion + 99,
        ])->assertStatus(409);

        $calcResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/calculate", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $calcResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Calculated->value, $calcResp->json('data.status'));
        $this->assertSame(1, $calcResp->json('data.total_employees'));
        $payRunVersion = (int) $calcResp->json('data.row_version');

        // 7b. Recalculate Pay Run (verifies draft payslip + item replacement under restrictOnDelete)
        $recalcResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/calculate", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $recalcResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Calculated->value, $recalcResp->json('data.status'));
        $this->assertSame(1, $recalcResp->json('data.total_employees'));
        $payRunVersion = (int) $recalcResp->json('data.row_version');

        // 8. Approve Pay Run
        $appResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/approve", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $appResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Approved->value, $appResp->json('data.status'));
        $payRunVersion = (int) $appResp->json('data.row_version');

        // 9. Pay and Post to GL
        $payResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/pay", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
        ]);
        $payResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Paid->value, $payResp->json('data.status'));
        $payRunVersion = (int) $payResp->json('data.row_version');

        // 10. List Payslips
        $slipResp = $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips?tenant_id={$tenantId}&pay_run_id={$payRunId}");
        $slipResp->assertStatus(200);
        $this->assertCount(1, $slipResp->json('data'));
        $slipId = $slipResp->json('data.0.id');

        // 11. View Individual Payslip
        $showSlip = $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips/{$slipId}?tenant_id={$tenantId}");
        $showSlip->assertStatus(200);
        $this->assertNotEmpty($showSlip->json('data.items'));
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($showSlip->json('data.employee')));
        $runNumber = $payRunResp->json('data.pay_run_number');
        $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips?tenant_id={$tenantId}&search={$runNumber}")
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $slipId);
        $this->withHeaders($headers)->getJson("/api/v1/payroll/payslips?tenant_id={$tenantId}&search=unmatched-statement")
            ->assertOk()->assertJsonPath('total', 0);

        // 12. Reverse Pay Run
        $revResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/pay-runs/{$payRunId}/reverse", [
            'tenant_id' => $tenantId,
            'expected_version' => $payRunVersion,
            'reason' => 'Audit review reversal',
        ]);
        $revResp->assertStatus(200);
        $this->assertSame(PayRunStatus::Reversed->value, $revResp->json('data.status'));
        $this->assertTrue($fakeFinance->reversed);

        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId, 'pay_period_id' => $periodId, 'pay_run_type' => 'correction',
        ])->assertUnprocessable()->assertJsonValidationErrors('pay_run_type');
        $replacementPath = "/api/v1/payroll/pay-runs/{$payRunId}/replacement";
        $replacementRequest = ['tenant_id' => $tenantId, 'expected_version' => (int) $revResp->json('data.row_version')];
        $this->withHeaders($headers)->postJson($replacementPath, array_replace($replacementRequest, ['expected_version' => $payRunVersion]))
            ->assertConflict();
        $replacement = $this->withHeaders($headers)->postJson($replacementPath, $replacementRequest)
            ->assertCreated()->assertJsonPath('data.pay_run_type', 'correction')
            ->assertJsonPath('data.replacement_source.original.id', $payRunId)->json('data');
        $this->withHeaders($headers)->postJson($replacementPath, $replacementRequest)
            ->assertOk()->assertJsonPath('data.id', $replacement['id']);
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/'.$replacement['id'].'/calculate', [
            'tenant_id' => $tenantId, 'expected_version' => $replacement['row_version'],
        ])->assertOk()->assertJsonPath('data.total_employees', 1);

        // 13. Loan Application, Approval, and Disbursement API
        $loanResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/loans', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'loan_type' => 'loan',
            'principal_amount' => 50000,
            'term_months' => 10,
            'annual_interest_rate' => 0,
            'notes' => 'API test loan',
        ]);
        $loanResp->assertStatus(201);
        $loanId = $loanResp->json('data.id');
        $draftLoanVersion = (int) $loanResp->json('data.row_version');
        $this->assertSame('draft', $loanResp->json('data.status'));

        // List Loans
        $listLoansResp = $this->withHeaders($headers)->getJson("/api/v1/payroll/loans?tenant_id={$tenantId}&per_page=1000");
        $listLoansResp->assertOk()->assertJsonPath('data.per_page', 100)->assertJsonPath('data.data.0.id', $loanId);
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($listLoansResp->json('data.data.0.employee')));

        // Approve Loan
        $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/approve", [
            'tenant_id' => $tenantId,
        ])->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $apprLoanResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/approve", [
            'tenant_id' => $tenantId,
            'expected_version' => $draftLoanVersion,
        ]);
        $apprLoanResp->assertStatus(200);
        $this->assertSame('approved', $apprLoanResp->json('data.status'));

        // Disburse Loan
        $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/disburse", [
            'tenant_id' => $tenantId,
            'disbursed_date' => '2026-06-01',
            'expected_version' => $draftLoanVersion,
        ])->assertConflict();
        $disbLoanResp = $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/disburse", [
            'tenant_id' => $tenantId,
            'disbursed_date' => '2026-06-01',
            'expected_version' => (int) $apprLoanResp->json('data.row_version'),
        ]);
        $disbLoanResp->assertStatus(200);
        $this->assertSame('active', $disbLoanResp->json('data.status'));
        $this->withHeaders($headers)->postJson("/api/v1/payroll/loans/{$loanId}/cancel", [
            'tenant_id' => $tenantId,
            'reason' => 'Outdated approval version',
            'expected_version' => (int) $apprLoanResp->json('data.row_version'),
        ])->assertConflict();

        // 14. Retroactive Arrears API
        $retroResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments/calculate-retro-arrears', [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'effective_from_date' => '2026-05-01',
            'target_pay_period_id' => $periodId,
        ]);
        $retroResp->assertOk()->assertJsonPath('data', null);

        $employeeLookup = http_build_query(['tenant_id' => $tenantId, 'organization_unit_id' => $orgUnitId, 'search' => $employee->employee_number]);
        $identity = $this->withHeaders($headers)->getJson('/api/v1/payroll/employees/lookup?'.$employeeLookup)
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $employee->id)->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'employee_number', 'display_name'], array_keys($identity));

        $adjustment = [
            'tenant_id' => $tenantId,
            'employee_id' => $employee->id,
            'adjustment_type' => 'reimbursement',
            'amount' => '125.50',
            'effective_pay_period_id' => $otherPeriod,
            'reason' => 'Approved reimbursement',
        ];
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($adjustment, ['employee_id' => 999999999]))
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($adjustment, ['effective_pay_period_id' => 999999999]))
            ->assertUnprocessable()->assertJsonValidationErrors('effective_pay_period_id');
        $storedAdjustment = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', $adjustment)
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data');
        $cancelAdjustmentPath = '/api/v1/payroll/adjustments/'.$storedAdjustment['id'].'/cancel';
        $this->withHeaders($headers)->patchJson($cancelAdjustmentPath, [
            'tenant_id' => $tenantId, 'expected_version' => $storedAdjustment['row_version'] + 1,
        ])->assertConflict();
        $this->withHeaders($headers)->patchJson($cancelAdjustmentPath, [
            'tenant_id' => $tenantId, 'expected_version' => $storedAdjustment['row_version'],
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');

        $bonus = $this->withHeaders($headers)->postJson('/api/v1/payroll/adjustments', array_replace($adjustment, [
            'adjustment_type' => 'bonus', 'reason' => 'Approved one-time bonus',
        ]))->assertCreated()->json('data');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs', [
            'tenant_id' => $tenantId, 'pay_period_id' => $otherPeriod, 'pay_run_type' => 'bonus',
        ])->assertUnprocessable()->assertJsonValidationErrors('pay_run_type');
        $offCycle = [
            'tenant_id' => $tenantId,
            'pay_period_id' => $otherPeriod,
            'pay_run_type' => 'bonus',
            'adjustments' => [['id' => $bonus['id'], 'expected_version' => $bonus['row_version']]],
            'withholding_tax' => '25.00',
            'employee_contribution' => '10.00',
            'employer_contribution' => '12.00',
            'assessment_reference' => 'Reviewed supplemental assessment 1',
        ];
        $bonusDraft = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle)
            ->assertCreated()->assertJsonPath('data.status', 'calculated')
            ->assertJsonPath('data.payslips.0.prorated_basic_salary', '0.000000')
            ->assertJsonPath('data.total_gross_pay', '125.500000')->assertJsonPath('data.total_net_pay', '90.500000')->json('data');
        $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle)->assertConflict();
        $offCycleDraftPath = '/api/v1/payroll/pay-runs/'.$bonusDraft['id'].'/off-cycle';
        $this->withHeaders($headers)->deleteJson($offCycleDraftPath, [
            'tenant_id' => $tenantId, 'expected_version' => $bonusDraft['row_version'] + 1,
        ])->assertConflict();
        $this->withHeaders($headers)->deleteJson($offCycleDraftPath, [
            'tenant_id' => $tenantId, 'expected_version' => $bonusDraft['row_version'],
        ])->assertNoContent();
        $reviewedRun = $this->withHeaders($headers)->postJson('/api/v1/payroll/pay-runs/off-cycle', $offCycle)->assertCreated()->json('data');
        $reviewedPath = '/api/v1/payroll/pay-runs/'.$reviewedRun['id'];
        $approvedBonus = $this->withHeaders($headers)->postJson($reviewedPath.'/approve', [
            'tenant_id' => $tenantId, 'expected_version' => $reviewedRun['row_version'],
        ])->assertOk()->json('data');
        $this->withHeaders($headers)->postJson($reviewedPath.'/pay', [
            'tenant_id' => $tenantId, 'expected_version' => $approvedBonus['row_version'],
        ])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->assertDatabaseHas('payroll_adjustments', ['id' => $bonus['id'], 'status' => 'applied']);

        // 15. Unprivileged user is rejected with 403 by tenant.permission middleware
        $unprivEmail = 'payroll-unpriv-'.Str::lower(Str::random(8)).'@example.test';
        $unprivUserId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => $unprivEmail,
            'password' => 'secret-password',
        ]);
        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'user_id' => $unprivUserId,
            'status' => 'active',
            'is_default' => true,
            'default_marker' => 'default',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantAuthenticationFixture::provision($tenantId, $unprivUserId, $unprivEmail);
        $unprivToken = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $orgUnitId,
            'identifier' => $unprivEmail,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        $this->withHeaders([
            'Authorization' => "Bearer {$unprivToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->getJson("/api/v1/payroll/components?tenant_id={$tenantId}")->assertStatus(403);

        // 16. Granular permission check: user with only payroll.view can read pay-runs but cannot create/calculate
        $viewEmail = 'payroll-view-'.Str::lower(Str::random(8)).'@example.test';
        $viewUserId = TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => $viewEmail,
            'password' => 'secret-password',
        ]);
        DB::table('user_organization_units')->insert([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgUnitId,
            'user_id' => $viewUserId,
            'status' => 'active',
            'is_default' => true,
            'default_marker' => 'default',
            'row_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        TenantAuthenticationFixture::provision($tenantId, $viewUserId, $viewEmail);
        $guardName = UserGuard::TENANT_API;
        $roleName = 'Payroll View Only '.Str::upper(Str::random(4));
        $viewOnlyRoleId = (int) DB::table('roles')->insertGetId([
            'tenant_id' => $tenantId,
            'name' => $roleName,
            'active_name_key' => Str::lower($roleName),
            'guard_name' => $guardName,
            'is_system' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $viewPermId = (int) DB::table('permissions')
            ->where('tenant_id', $tenantId)
            ->where('guard_name', $guardName)
            ->where('name', 'payroll.view')
            ->value('id');
        DB::table('role_permissions')->insert([
            'tenant_id' => $tenantId,
            'role_id' => $viewOnlyRoleId,
            'permission_id' => $viewPermId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('user_roles')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $viewUserId,
            'role_id' => $viewOnlyRoleId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $viewToken = (string) $this->withHeader('X-Tenant-Id', (string) $tenantId)->postJson('/api/v1/auth/login', [
            'organization_unit_id' => $orgUnitId,
            'identifier' => $viewEmail,
            'password' => 'secret-password',
        ])->assertOk()->json('token');

        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->getJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}")->assertOk();
        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->getJson('/api/v1/payroll/employees/lookup?'.$employeeLookup)->assertForbidden();

        $this->withHeaders([
            'Authorization' => "Bearer {$viewToken}",
            'X-Tenant-Id' => (string) $tenantId,
        ])->postJson("/api/v1/payroll/pay-runs?tenant_id={$tenantId}", [
            'pay_period_id' => $periodId,
            'salary_structure_id' => $structId,
        ])->assertStatus(403);

        // 16. Soft-delete an unused Salary Structure and verify child items remain intact for audit
        $tempStructResp = $this->withHeaders($headers)->postJson('/api/v1/payroll/structures', [
            'tenant_id' => $tenantId,
            'code' => 'TEMP-DEL',
            'name' => 'Temporary Structure',
            'cycle_type' => 'monthly',
            'items' => [
                [
                    'salary_component_id' => $compId,
                    'calculation_type' => 'fixed',
                    'amount_or_rate' => 5000,
                    'sort_order' => 1,
                ],
            ],
        ]);
        $tempStructResp->assertStatus(201);
        $tempStructId = (int) $tempStructResp->json('data.id');

        $this->withHeaders($headers)
            ->deleteJson("/api/v1/payroll/structures/{$tempStructId}?tenant_id={$tenantId}")
            ->assertUnprocessable()->assertJsonValidationErrors('expected_version');
        $this->withHeaders($headers)
            ->deleteJson("/api/v1/payroll/structures/{$tempStructId}?tenant_id={$tenantId}", [
                'expected_version' => $tempStructResp->json('data.row_version'),
            ])
            ->assertOk();

        $this->assertSoftDeleted('payroll_salary_structures', ['id' => $tempStructId]);
        $this->assertDatabaseHas('payroll_salary_structure_items', ['salary_structure_id' => $tempStructId]);

        $this->withTenantExecutionContext($tenantId, fn () => $employee->delete());
        $historicEmployeeSearch = http_build_query(['tenant_id' => $tenantId, 'search' => $employee->employee_number, 'status' => 'reversed']);
        $this->withHeaders($headers)->getJson('/api/v1/payroll/payslips?'.$historicEmployeeSearch)
            ->assertOk()->assertJsonPath('data.0.id', $slipId)->assertJsonPath('data.0.employee.id', $employee->id);
    }

    private function scope(): array
    {
        $suffix = Str::upper(Str::random(8));
        $currencyId = CurrencyFixture::create([
            'name' => "API Currency {$suffix}",
            'symbol' => 'A',
        ]);
        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => "TEN-API-{$suffix}",
            'name' => "API Tenant {$suffix}",
            'slug' => 'api-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'base_currency_id' => $currencyId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $organizationId = (int) OrganizationUnitFixture::create([
            'tenant_id' => $tenantId,
            'name' => "API Org {$suffix}",
            'code' => "ORG-{$suffix}",
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        ActiveTenantSubscriptionFixture::create($tenantId);

        return [$tenantId, $organizationId, $currencyId];
    }
}
