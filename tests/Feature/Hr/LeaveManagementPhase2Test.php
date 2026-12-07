<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Tests\Feature\Hr;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Configuration\Constants\ConfigurationKey;
use Modules\Configuration\Contracts\ConfigurationResolverInterface;
use Modules\Core\Contracts\PermissionCheckerInterface;
use Modules\Hr\Enums\AttendanceLockStatus;
use Modules\Hr\Enums\AttendanceStatus;
use Modules\Hr\Enums\CompOffStatus;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Enums\LeaveAccrualFrequency;
use Modules\Hr\Enums\LeaveRequestStatus;
use Modules\Hr\Enums\ShiftAssignmentType;
use Modules\Hr\Models\HrAttendanceRecord;
use Modules\Hr\Models\HrCompOffClaim;
use Modules\Hr\Models\HrDepartment;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmploymentType;
use Modules\Hr\Models\HrHoliday;
use Modules\Hr\Models\HrHolidayCalendar;
use Modules\Hr\Models\HrLeaveBalance;
use Modules\Hr\Models\HrLeavePolicy;
use Modules\Hr\Models\HrLeaveRequest;
use Modules\Hr\Models\HrLeaveType;
use Modules\Hr\Models\HrShift;
use Modules\Hr\Models\HrShiftAssignment;
use Modules\Hr\Services\HrAuthorizationService;
use Modules\Hr\Services\LeaveManagementService;
use Modules\User\Models\UserModel;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantUserFixture;
use Tests\TestCase;

final class LeaveManagementPhase2Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')
            ->withAnyArgs()->andReturnUsing(static fn (int $userId, int $tenantId, string $permission): bool => $permission === HrAuthorizationService::MANAGE_LEAVES);
    }

    public function test_leave_evidence_is_uploaded_privately_and_retained_with_the_request(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        Storage::fake('tenant_private');
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $manager = $this->createUser($tenant);
            $owner = $this->createUser($tenant);
            $other = $this->createUser($tenant);
            $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->withAnyArgs()
                ->andReturnUsing(static fn (int $userId, int $tenantId, string $permission): bool => $userId === $manager && $permission === HrAuthorizationService::MANAGE_LEAVES);
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'LEAVE-FILE']);
            $employee = $this->createEmployee($tenant, $org, 'Owner', 'DOC-OWNER');
            $employee->update(['user_id' => $owner]);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $type = HrLeaveType::query()->create($scope + [
                'code' => 'DOCUMENTED', 'name' => 'Documented leave', 'is_paid' => false,
                'requires_attachment' => true, 'attachment_mandatory_after_days' => 1,
            ]);
            $leave = $scope + [
                'employee_id' => $employee->id, 'leave_type_id' => $type->id,
                'start_date' => '2026-11-20', 'end_date' => '2026-11-20', 'reason' => 'Documented leave',
            ];
            $body = "%PDF-1.4\nHR test evidence\n%%EOF";
            $file = static fn (): UploadedFile => UploadedFile::fake()->createWithContent('evidence.pdf', $body);
            $documentUrl = "/api/v1/hr/employees/{$employee->id}/documents";

            $this->actingAs(UserModel::query()->findOrFail($manager));
            $metadataId = $this->postJson($documentUrl, $scope + ['document_type' => 'other', 'file_path' => 'Legacy register'])
                ->assertCreated()->assertJsonPath('data.has_file', false)->json('data.id');
            $uploadedId = $this->post($documentUrl, $scope + ['document_type' => 'other', 'file' => $file()], ['Accept' => 'application/json'])
                ->assertCreated()->assertJsonPath('data.has_file', true)->assertJsonPath('data.file_path', null)->json('data.id');
            $this->getJson("{$documentUrl}/{$uploadedId}/file?".http_build_query($scope))
                ->assertOk()->assertDownload("employee-document-{$uploadedId}.pdf");

            $this->actingAs(UserModel::query()->findOrFail($owner));
            $this->postJson('/api/v1/hr/leave-requests', $leave + ['attachment_document_id' => $metadataId])->assertUnprocessable();
            $optionsUrl = '/api/v1/hr/leave-requests/attachments/'.$employee->id.'?'.http_build_query($scope);
            $this->getJson($optionsUrl)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $uploadedId);
            $this->post('/api/v1/hr/leave-requests', $leave + [
                'attachment_file' => UploadedFile::fake()->createWithContent('evidence.pdf', 'plain text'),
            ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('attachment_file');
            $requestId = $this->post('/api/v1/hr/leave-requests', $leave + ['attachment_file' => $file()], ['Accept' => 'application/json'])
                ->assertCreated()->json('data.id');
            $document = HrLeaveRequest::query()->findOrFail($requestId)->attachmentDocument()->firstOrFail();
            $attachmentUrl = "/api/v1/hr/leave-requests/{$requestId}/attachment?".http_build_query($scope);
            $response = $this->getJson($attachmentUrl)->assertOk()->assertDownload("employee-document-{$document->id}.pdf");
            self::assertSame($body, $response->streamedContent());

            $this->post('/api/v1/hr/leave-requests', $leave + ['attachment_file' => $file()], ['Accept' => 'application/json'])->assertUnprocessable();
            self::assertSame(2, $employee->documents()->whereNotNull('file_path')->where('file_path', 'like', 'hr-file:%')->count());
            self::assertCount(2, Storage::disk('tenant_private')->allFiles());

            $this->actingAs(UserModel::query()->findOrFail($other));
            $this->getJson($attachmentUrl)->assertNotFound();
            $this->getJson("{$documentUrl}/{$document->id}/file?".http_build_query($scope))->assertNotFound();
            $this->getJson("/api/v1/hr/leave-requests/{$requestId}?".http_build_query($scope))->assertNotFound();
            $this->getJson('/api/v1/hr/leave-requests?'.http_build_query($scope))->assertOk()->assertJsonCount(0, 'data');

            $this->actingAs(UserModel::query()->findOrFail($manager));
            $this->getJson($attachmentUrl)->assertOk();
            $this->getJson('/api/v1/hr/leave-requests?'.http_build_query($scope))->assertOk()->assertJsonPath('data.0.can_download_attachment', true);
            $this->post("{$documentUrl}/{$document->id}", $scope + [
                '_method' => 'PUT', 'document_type' => 'other', 'expected_version' => 1, 'file' => $file(),
            ], ['Accept' => 'application/json'])->assertUnprocessable();
            $this->deleteJson("{$documentUrl}/{$document->id}", $scope + ['expected_version' => 1])->assertUnprocessable();
            self::assertCount(2, Storage::disk('tenant_private')->allFiles());

            $requestUrl = "/api/v1/hr/leave-requests/{$requestId}";
            $this->patchJson($requestUrl.'/action', $scope + [
                'expected_version' => 1, 'approve' => true, 'notes' => 'Reviewed supporting evidence',
            ])->assertOk()->assertJsonPath('data.status', 'approved');
            $this->actingAs(UserModel::query()->findOrFail($owner));
            $this->postJson($requestUrl.'/cancel', $scope + ['expected_version' => 2, 'reason' => 'Change of plans'])
                ->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.row_version', 3)
                ->assertJsonPath('data.approver_id', $manager)->assertJsonPath('data.action_notes', 'Reviewed supporting evidence')
                ->assertJsonPath('data.cancellation.cancelled_by', $owner)->assertJsonPath('data.cancellation.previous_status', 'approved')
                ->assertJsonPath('data.cancellation.reason', 'Change of plans')->assertJsonPath('data.cancellation.actor.id', $owner)
                ->assertJsonStructure(['data' => ['cancellation' => ['cancelled_at']]]);
            $this->postJson($requestUrl.'/cancel', $scope + ['expected_version' => 2, 'reason' => 'Duplicate submission'])->assertConflict();
            self::assertSame(1, HrLeaveRequest::query()->findOrFail($requestId)->cancellation()->count());
            $this->getJson($requestUrl.'?'.http_build_query($scope))->assertOk()->assertJsonPath('data.cancellation.reason', 'Change of plans');
            $this->getJson($attachmentUrl)->assertOk();
            $this->actingAs(UserModel::query()->findOrFail($manager));
            UserModel::query()->findOrFail($owner)->delete();
            $this->getJson($requestUrl.'?'.http_build_query($scope))->assertOk()->assertJsonPath('data.cancellation.actor.id', $owner);
        });
    }

    public function test_leave_reads_are_scoped_to_the_employee_or_a_workspace_manager(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $manager = $this->createUser($tenant);
            $owner = $this->createUser($tenant);
            $this->mock(PermissionCheckerInterface::class)->shouldReceive('allows')->withAnyArgs()
                ->andReturnUsing(static fn (int $userId, int $tenantId, string $permission): bool => $userId === $manager && $permission === HrAuthorizationService::MANAGE_LEAVES);
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'LEAVE-READ']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Branch', 'code' => 'LEAVE-BRANCH']);
            $employee = $this->createEmployee($tenant, $office, 'Owner', 'READ-OWNER');
            $employee->update(['user_id' => $owner]);
            $peer = $this->createEmployee($tenant, $office, 'Coworker', 'READ-PEER');
            $outsider = $this->createEmployee($tenant, $branch, 'Colleague', 'READ-BRANCH');
            $type = HrLeaveType::query()->create(['tenant_id' => $tenant, 'code' => 'PRIVATE', 'name' => 'Private leave']);

            foreach ([$employee, $peer, $outsider] as $person) {
                $fields = ['tenant_id' => $tenant, 'organization_unit_id' => $person->organization_unit_id, 'employee_id' => $person->id];
                HrLeaveBalance::query()->create($fields + ['leave_type_id' => $type->id, 'calendar_year' => 2026]);
                HrLeaveRequest::query()->create($fields + [
                    'leave_type_id' => $type->id, 'total_days' => '1.00', 'start_date' => '2026-11-20',
                    'end_date' => '2026-11-20', 'reason' => 'Personal leave',
                ]);
                HrCompOffClaim::query()->create($fields + ['worked_date' => '2026-11-21', 'reason' => 'Weekend work']);
            }

            foreach (['leave-balances', 'leave-requests', 'comp-off/claims'] as $route) {
                $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $office, 'calendar_year' => 2026];
                $url = "/api/v1/hr/{$route}?";
                $this->actingAs(UserModel::query()->findOrFail($owner));
                $this->getJson($url.http_build_query($scope))->assertOk()->assertJsonCount(1, 'data')
                    ->assertJsonPath('data.0.employee_id', $employee->id);
                $this->getJson($url.http_build_query($scope + ['employee_id' => $peer->id]))->assertOk()->assertJsonCount(0, 'data');
                $this->actingAs(UserModel::query()->findOrFail($manager));
                $this->getJson($url.http_build_query($scope))->assertOk()->assertJsonCount(2, 'data');
                $this->getJson($url.http_build_query($scope + ['employee_id' => $outsider->id]))->assertOk()->assertJsonCount(0, 'data');
            }
        });
    }

    public function test_leave_type_search_paginates_active_workspace_matches(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'TYPE-SEARCH']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Branch', 'code' => 'TYPE-BRANCH']);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $office];
            HrLeaveType::query()->create($scope + ['code' => 'OPEN', 'name' => 'Amber leave']);
            HrLeaveType::query()->create($scope + ['code' => 'AMBER-CODE', 'name' => 'Extended leave']);
            HrLeaveType::query()->create($scope + ['code' => 'RETIRED', 'name' => 'Amber retired', 'status' => 'inactive']);
            HrLeaveType::query()->create([...$scope, 'organization_unit_id' => $branch, 'code' => 'BRANCH', 'name' => 'Amber branch']);

            $filters = $scope + ['search' => 'amber', 'status' => 'active', 'per_page' => 1];
            $url = '/api/v1/hr/leave-types?';
            $this->getJson($url.http_build_query($filters))->assertOk()->assertJsonPath('total', 2)
                ->assertJsonPath('data.0.code', 'OPEN');
            $this->getJson($url.http_build_query($filters + ['page' => 2]))->assertOk()
                ->assertJsonPath('data.0.code', 'AMBER-CODE');

            $this->postJson('/api/v1/hr/leave-types', $scope + [
                'code' => 'OVERFLOW', 'name' => 'Invalid threshold', 'attachment_mandatory_after_days' => 65_536,
            ])->assertUnprocessable()->assertJsonValidationErrors('attachment_mandatory_after_days');
            $active = HrLeaveType::query()->where('code', 'OPEN')->firstOrFail();
            $this->patchJson("/api/v1/hr/leave-types/{$active->id}", $scope + [
                'expected_version' => 1, 'attachment_mandatory_after_days' => null,
            ])->assertOk()->assertJsonPath('data.attachment_mandatory_after_days', 2);
        });
    }

    public function test_leave_policy_validates_workspace_references_and_effective_date_updates(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $this->actingAs(UserModel::query()->findOrFail($this->createUser($tenant)));
            $office = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Office', 'code' => 'POLICY-WRITE']);
            $branch = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'Branch', 'code' => 'POLICY-BR']);
            $shared = HrLeaveType::query()->create(['tenant_id' => $tenant, 'code' => 'SHARED', 'name' => 'Shared leave']);
            $foreign = ['tenant_id' => $tenant, 'organization_unit_id' => $branch];
            $branchType = HrLeaveType::query()->create($foreign + ['code' => 'BRANCH', 'name' => 'Branch leave']);
            $branchDepartment = HrDepartment::query()->create($foreign + ['code' => 'BRANCH', 'name' => 'Branch department']);
            $branchEmploymentType = HrEmploymentType::query()->create($foreign + ['code' => 'BRANCH', 'name' => 'Branch employee']);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $office];
            $payload = $scope + [
                'name' => 'Year-end leave', 'annual_allocation_days' => '10.00',
                'effective_from' => '2026-12-01', 'effective_to' => '2026-12-31',
            ];
            $foreignReferences = ['leave_type_id' => $branchType->id, 'department_id' => $branchDepartment->id, 'employment_type_id' => $branchEmploymentType->id];
            $url = '/api/v1/hr/leave-policies';
            $this->postJson($url, $payload + $foreignReferences)->assertUnprocessable()->assertJsonValidationErrors(array_keys($foreignReferences));
            $policyId = $this->postJson($url, $payload + ['leave_type_id' => $shared->id])->assertCreated()->json('data.id');
            $this->patchJson("{$url}/{$policyId}", $scope + ['expected_version' => 1, 'max_consecutive_days' => 65_536])
                ->assertUnprocessable()->assertJsonValidationErrors('max_consecutive_days');
            $this->patchJson("{$url}/{$policyId}", $scope + ['expected_version' => 1] + $foreignReferences)
                ->assertUnprocessable()->assertJsonValidationErrors(array_keys($foreignReferences));
            $this->patchJson("{$url}/{$policyId}", $scope + ['expected_version' => 1, 'effective_from' => '2027-01-01'])
                ->assertUnprocessable()->assertJsonValidationErrors('effective_to');
            $this->patchJson("{$url}/{$policyId}", $scope + ['expected_version' => 1, 'effective_from' => 'December 7, 2026', 'max_consecutive_days' => null])
                ->assertOk()->assertJsonPath('data.effective_from', '2026-12-07T00:00:00.000000Z')
                ->assertJsonPath('data.max_consecutive_days', 10)
                ->assertJsonPath('data.row_version', 2);
        });
    }

    public function test_periodic_accrual_closes_periods_and_prorates_the_first_installment(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();
        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'HQ', 'code' => 'HQ-ACCRUAL']);
            $this->mock(ConfigurationResolverInterface::class)->shouldReceive('value')
                ->with(ConfigurationKey::WORKSPACE_TIMEZONE, $tenant, $org)->andReturn('Asia/Colombo')->byDefault();
            $employee = $this->createEmployee($tenant, $org, 'Periodic worker', 'EMP-PERIODIC');
            $employee->update(['joined_date' => '2026-02-15']);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $types = [];
            foreach ([LeaveAccrualFrequency::MonthlyProrated, LeaveAccrualFrequency::Quarterly] as $frequency) {
                $type = HrLeaveType::query()->create($scope + ['code' => $frequency->value, 'name' => $frequency->value, 'is_paid' => true]);
                HrLeavePolicy::query()->create($scope + [
                    'name' => $frequency->value, 'leave_type_id' => $type->id, 'effective_from' => '2026-01-01',
                    'accrual_frequency' => $frequency, 'annual_allocation_days' => $frequency === LeaveAccrualFrequency::Quarterly ? '16.00' : '18.00',
                ]);
                $types[$frequency->value] = $type;
            }
            $monthly = $types[LeaveAccrualFrequency::MonthlyProrated->value];
            $quarterly = $types[LeaveAccrualFrequency::Quarterly->value];
            $leave = $scope + ['employee_id' => $employee->id, 'start_date' => '2026-03-09', 'end_date' => '2026-03-09', 'reason' => 'Time off'];

            $this->travelTo(CarbonImmutable::parse('2026-02-28 18:29:59', 'UTC'));
            $this->postJson('/api/v1/hr/leave-requests', $leave + ['leave_type_id' => $monthly->id])->assertUnprocessable();
            $this->travelTo(CarbonImmutable::parse('2026-02-28 18:30:00', 'UTC'));
            app(LeaveManagementService::class)->refreshEntitlementsForTenant($tenant);

            $monthlyBalance = $employee->leaveBalances()->where('leave_type_id', $monthly->id)->firstOrFail();
            self::assertSame('0.75', $monthlyBalance->accrued_days);
            self::assertSame(1, $monthlyBalance->installments()->count());
            $this->postJson('/api/v1/hr/leave-requests', $leave + ['leave_type_id' => $monthly->id])->assertUnprocessable();
            $this->postJson('/api/v1/hr/leave-requests', $leave + ['leave_type_id' => $quarterly->id])->assertUnprocessable();

            $this->travelTo(CarbonImmutable::parse('2026-04-01 00:00:00', 'Asia/Colombo'));
            app(LeaveManagementService::class)->refreshEntitlementsForTenant($tenant);
            app(LeaveManagementService::class)->refreshEntitlementsForTenant($tenant);
            self::assertSame('2.25', $monthlyBalance->refresh()->accrued_days);
            self::assertSame(2, $monthlyBalance->installments()->count());
            $quarterBalance = $employee->leaveBalances()->where('leave_type_id', $quarterly->id)->firstOrFail();
            self::assertSame('2.00', $quarterBalance->accrued_days);
            self::assertSame(2, $quarterBalance->installments()->count());
            $this->postJson('/api/v1/hr/leave-requests', array_replace($leave, [
                'leave_type_id' => $monthly->id, 'start_date' => '2026-04-09', 'end_date' => '2026-04-09',
            ]))->assertCreated();
            self::assertSame('1.00', $monthlyBalance->refresh()->pending_approval_days);
        });
        $this->artisan('hr:refresh-leave-entitlements', ['--tenant' => $tenant])->assertSuccessful();
    }

    public function test_carry_forward_reserves_earliest_and_expires_unspent_or_released_days(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-02-20 12:00:00', 'UTC'));
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'HQ', 'code' => 'HQ-CARRY']);
            $employee = $this->createEmployee($tenant, $org, 'Carry worker', 'EMP-CARRY');
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $type = HrLeaveType::query()->create($scope + ['code' => 'CARRY', 'name' => 'Carry leave', 'is_paid' => true]);
            HrLeavePolicy::query()->create($scope + [
                'name' => 'Carry leave', 'leave_type_id' => $type->id, 'effective_from' => '2026-01-01',
                'accrual_frequency' => LeaveAccrualFrequency::NoAccrual, 'annual_allocation_days' => '0.00',
                'max_carry_forward_days' => '2.00', 'carry_forward_expiry_months' => 3,
            ]);
            $source = $employee->leaveBalances()->create($scope + [
                'leave_type_id' => $type->id, 'calendar_year' => 2026, 'accrued_days' => '4.00', 'current_balance' => '4.00',
            ]);
            app(LeaveManagementService::class)->refreshEntitlementsForTenant($tenant);
            self::assertSame('2.00', $source->refresh()->current_balance);
            $target = $employee->leaveBalances()->where('calendar_year', 2027)->firstOrFail();
            self::assertSame('2.00', $target->carried_forward_days);
            self::assertSame('2027-04-01', $target->carryover()->firstOrFail()->expires_on->toDateString());

            $leave = $scope + ['employee_id' => $employee->id, 'leave_type_id' => $type->id, 'reason' => 'Use carry days'];
            $this->postJson('/api/v1/hr/leave-requests', $leave + ['start_date' => '2027-04-01', 'end_date' => '2027-04-01'])
                ->assertUnprocessable();
            $id = $this->postJson('/api/v1/hr/leave-requests', $leave + ['start_date' => '2027-03-01', 'end_date' => '2027-03-01'])
                ->assertCreated()->json('data.id');
            self::assertSame('1.00', HrLeaveRequest::query()->findOrFail($id)->days()->firstOrFail()->carried_forward_days);

            $this->travelTo(CarbonImmutable::parse('2027-04-01 12:00:00', 'UTC'));
            app(LeaveManagementService::class)->refreshEntitlementsForTenant($tenant);
            self::assertSame('1.00', $target->refresh()->current_balance);
            self::assertSame('1.00', $target->expired_days);
            $this->patchJson("/api/v1/hr/leave-requests/{$id}/action", $scope + ['expected_version' => 1, 'approve' => false])->assertOk();
            self::assertSame('0.00', $target->refresh()->current_balance);
            self::assertSame('2.00', $target->expired_days);
            self::assertSame('0.00', $target->pending_approval_days);
            self::assertSame('2.00', $source->refresh()->current_balance);
        });
    }

    public function test_comp_off_is_reserved_across_years_and_expires_when_returned_after_validity(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-07 12:00:00', 'UTC'));
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenant = $this->tenant();

        $this->withTenantExecutionContext($tenant, function () use ($tenant): void {
            $user = $this->createUser($tenant);
            $this->actingAs(UserModel::query()->findOrFail($user));
            $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'name' => 'HQ', 'code' => 'HQ-OFF']);
            $employee = $this->createEmployee($tenant, $org, 'Comp-off worker', 'EMP-OFF');
            $employee->attendanceRecords()->create([
                'tenant_id' => $tenant, 'organization_unit_id' => $org, 'attendance_date' => '2026-12-06',
                'status' => AttendanceStatus::RestDay, 'total_worked_minutes' => 480,
            ]);
            $scope = ['tenant_id' => $tenant, 'organization_unit_id' => $org];
            $claimId = $this->postJson('/api/v1/hr/comp-off/claim', $scope + [
                'employee_id' => $employee->id, 'worked_date' => '2026-12-06', 'reason' => 'Weekend cover',
            ])->assertCreated()->json('data.id');
            $this->patchJson("/api/v1/hr/comp-off/claims/{$claimId}/action", $scope + ['expected_version' => 1, 'approve' => true])
                ->assertOk()->assertJsonPath('data.status', 'approved');

            $balance = $employee->leaveBalances()->where('calendar_year', 2026)->firstOrFail();
            $leave = ['employee_id' => $employee->id, 'leave_type_id' => $balance->leave_type_id, 'reason' => 'Use earned time off'];
            $this->postJson('/api/v1/hr/leave-requests', $scope + $leave + ['start_date' => '2027-04-01', 'end_date' => '2027-04-01'])->assertUnprocessable();
            $requestId = $this->postJson('/api/v1/hr/leave-requests', $scope + $leave + ['start_date' => '2027-01-05', 'end_date' => '2027-01-05'])
                ->assertCreated()->json('data.id');
            self::assertSame('1.00', $balance->refresh()->pending_approval_days);
            self::assertFalse($employee->leaveBalances()->where('calendar_year', 2027)->exists());

            $this->patchJson("/api/v1/hr/leave-requests/{$requestId}/action", $scope + ['expected_version' => 1, 'approve' => true])->assertOk();
            $claim = HrCompOffClaim::query()->findOrFail($claimId);
            self::assertSame(CompOffStatus::Used, $claim->status);
            self::assertSame('1.00', $balance->refresh()->used_days);

            $this->travelTo(CarbonImmutable::parse('2027-04-01 12:00:00', 'UTC'));
            $this->postJson("/api/v1/hr/leave-requests/{$requestId}/cancel", $scope + ['expected_version' => 2, 'reason' => 'Cancelled by employee'])->assertOk();
            self::assertSame(CompOffStatus::Expired, $claim->refresh()->status);
            self::assertSame('0.00', $balance->refresh()->used_days);
            self::assertSame('0.00', $balance->current_balance);
            self::assertSame('1.00', $balance->expired_days);
            self::assertSame(2, $claim->allocations()->count());
        });
    }

    public function test_leave_type_soft_delete_unique_code_reuse_and_balance_guard(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-LT']);

            // 1. Create COMP_OFF leave type, soft-delete it, then re-create with the same code
            $createRes = $this->postJson('/api/v1/hr/leave-types', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'COMP_OFF',
                'name' => 'Compensatory Off',
                'is_paid' => true,
                'is_compensatory' => true,
            ])->assertStatus(201);

            $ltId = (int) $createRes->json('data.id');
            $this->deleteJson("/api/v1/hr/leave-types/{$ltId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
            ])->assertStatus(204);

            // Soft-deleted leave type cannot be referenced by policies or leave requests
            $empCheck = $this->createEmployee($tenantId, $orgId, 'Soft Delete Guard Emp', 'EMP-LT-00');
            $this->postJson('/api/v1/hr/leave-policies', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'leave_type_id' => $ltId,
                'name' => 'Orphan Policy',
                'annual_allocation_days' => '10.00',
                'effective_from' => '2026-01-01',
            ])->assertStatus(422);

            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $empCheck->id,
                'leave_type_id' => $ltId,
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-01',
                'reason' => 'Deleted leave type',
            ])->assertStatus(422);

            $recreateRes = $this->postJson('/api/v1/hr/leave-types', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'COMP_OFF',
                'name' => 'Compensatory Off Reborn',
                'is_paid' => true,
                'is_compensatory' => true,
            ])->assertStatus(201);

            $recreatedId = (int) $recreateRes->json('data.id');
            $this->assertNotSame($ltId, $recreatedId);

            // 2. Balance guard: leave type referenced by HrLeaveBalance cannot be deleted
            $employee = $this->createEmployee($tenantId, $orgId, 'Nimal Perera', 'EMP-LT-01');
            HrLeaveBalance::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'leave_type_id' => $recreatedId,
                'calendar_year' => 2026,
                'opening_balance' => '0.00',
                'accrued_days' => '2.00',
                'carried_forward_days' => '0.00',
                'used_days' => '0.00',
                'pending_approval_days' => '0.00',
                'expired_days' => '0.00',
                'current_balance' => '2.00',
            ]);

            $this->deleteJson("/api/v1/hr/leave-types/{$recreatedId}", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
            ])->assertStatus(422);
        });
    }

    public function test_leave_policy_enforcement_probation_max_consecutive_allocation_and_effective_dates(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-POL']);

            $probationType = HrEmploymentType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'PROBATION',
                'name' => 'Probationary Staff',
            ]);
            $permanentType = HrEmploymentType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'PERMANENT',
                'name' => 'Permanent Staff',
            ]);

            $probationEmp = $this->createEmployee($tenantId, $orgId, 'Probation Emp', 'EMP-POL-1', employmentTypeId: (int) $probationType->id);
            $permanentEmp = $this->createEmployee($tenantId, $orgId, 'Permanent Emp', 'EMP-POL-2', employmentTypeId: (int) $permanentType->id);

            $annualType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'ANNUAL-POL',
                'name' => 'Annual Leave',
                'is_paid' => true,
                'status' => 'active',
            ]);

            // Policy effective 2026-01-01 to 2026-12-31, max 3 consecutive days, 5 annual days, probation restricted
            $this->postJson('/api/v1/hr/leave-policies', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'leave_type_id' => $annualType->id,
                'name' => '2026 Annual Policy',
                'annual_allocation_days' => '5.00',
                'max_consecutive_days' => 3,
                'probation_restricted' => true,
                'effective_from' => '2026-01-01',
                'effective_to' => '2026-12-31',
            ])->assertStatus(201);

            // 1. Probation employee rejected
            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $probationEmp->id,
                'leave_type_id' => $annualType->id,
                'start_date' => '2026-06-10',
                'end_date' => '2026-06-10',
                'reason' => 'Personal',
            ])->assertStatus(422);

            // 2. Out-of-effective-range rejected (2027-02-01)
            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $permanentEmp->id,
                'leave_type_id' => $annualType->id,
                'start_date' => '2027-02-01',
                'end_date' => '2027-02-01',
                'reason' => 'Next year',
            ])->assertStatus(422);

            // 3. Exceeding max_consecutive_days (4 days > 3) rejected
            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $permanentEmp->id,
                'leave_type_id' => $annualType->id,
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-04',
                'reason' => 'Too long',
            ])->assertStatus(422);

            // 4. Valid 3-day leave auto-seeds balance from policy (5.00) and succeeds
            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $permanentEmp->id,
                'leave_type_id' => $annualType->id,
                'start_date' => '2026-06-01',
                'end_date' => '2026-06-03',
                'reason' => 'Vacation 1',
            ])->assertStatus(201)
                ->assertJsonPath('data.total_days', '3.00');

            // 5. Second 3-day leave exceeds annual_allocation_days (3 + 3 = 6 > 5) -> rejected
            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $permanentEmp->id,
                'leave_type_id' => $annualType->id,
                'start_date' => '2026-07-01',
                'end_date' => '2026-07-03',
                'reason' => 'Vacation 2',
            ])->assertStatus(422);
        });
    }

    public function test_cross_year_leave_balance_split_and_server_side_total_days_with_holidays_and_sandwich_rule(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-XY']);
            $employee = $this->createEmployee($tenantId, $orgId, 'Cross Year Emp', 'EMP-XY-1');

            $leaveType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'ANNUAL-XY',
                'name' => 'Annual Leave',
                'is_paid' => true,
                'sandwich_rule_applied' => false,
                'status' => 'active',
            ]);

            // Holiday on 2027-01-01
            $cal2027 = HrHolidayCalendar::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'CAL-2027',
                'name' => '2027 Calendar',
                'calendar_year' => 2027,
                'is_default' => true,
            ]);
            HrHoliday::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'calendar_id' => $cal2027->id,
                'name' => 'New Year Day',
                'holiday_date' => '2027-01-01',
                'is_mandatory' => true,
                'is_comp_off_eligible' => true,
            ]);

            $bal2026 = HrLeaveBalance::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'calendar_year' => 2026,
                'opening_balance' => '0.00',
                'accrued_days' => '5.00',
                'carried_forward_days' => '0.00',
                'used_days' => '0.00',
                'pending_approval_days' => '0.00',
                'expired_days' => '0.00',
                'current_balance' => '5.00',
            ]);
            $bal2027 = HrLeaveBalance::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'calendar_year' => 2027,
                'opening_balance' => '0.00',
                'accrued_days' => '5.00',
                'carried_forward_days' => '0.00',
                'used_days' => '0.00',
                'pending_approval_days' => '0.00',
                'expired_days' => '0.00',
                'current_balance' => '5.00',
            ]);

            // Apply Dec 30, 2026 to Jan 02, 2027 with bogus client total_days = 1.00.
            // 2027-01-01 is a holiday and sandwich_rule_applied=false -> 2026: 2 days (Dec 30, 31), 2027: 1 day (Jan 02) = 3.00 days!
            $applyRes = $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'leave_type_id' => $leaveType->id,
                'start_date' => '2026-12-30',
                'end_date' => '2027-01-02',
                'total_days' => '1.00',
                'reason' => 'Year-end break',
            ])->assertStatus(201);

            $applyRes->assertJsonPath('data.total_days', '3.00')
                ->assertJsonPath('data.row_version', 1);
            $reqId = (int) $applyRes->json('data.id');

            $bal2026->refresh();
            $bal2027->refresh();
            $this->assertSame('2.00', (string) $bal2026->pending_approval_days);
            $this->assertSame('1.00', (string) $bal2027->pending_approval_days);

            $holiday = $cal2027->holidays()->whereDate('holiday_date', '2027-01-01')->firstOrFail();
            $holiday->update(['holiday_date' => '2027-01-03']);

            // Stale OCC on action -> 409
            $this->patchJson("/api/v1/hr/leave-requests/{$reqId}/action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
                'approve' => true,
            ])->assertStatus(409);

            // Approve with valid expected_version=1 -> deducts 2.00 from 2026 and 1.00 from 2027
            $this->patchJson("/api/v1/hr/leave-requests/{$reqId}/action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'approve' => true,
            ])->assertStatus(200)
                ->assertJsonPath('data.status', LeaveRequestStatus::Approved->value);

            $bal2026->refresh();
            $bal2027->refresh();
            $this->assertSame('2.00', (string) $bal2026->used_days);
            $this->assertSame('3.00', (string) $bal2026->current_balance);
            $this->assertSame('1.00', (string) $bal2027->used_days);
            $this->assertSame('4.00', (string) $bal2027->current_balance);
            $this->assertFalse($employee->attendanceRecords()->whereDate('attendance_date', '2027-01-01')->exists());
            $this->assertSame(AttendanceStatus::OnLeave, $employee->attendanceRecords()->whereDate('attendance_date', '2027-01-02')->firstOrFail()->status);

            // Cancel with valid expected_version=2 -> restores 2.00 to 2026 and 1.00 to 2027
            $this->postJson("/api/v1/hr/leave-requests/{$reqId}/cancel", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 2,
                'reason' => 'Plans changed',
            ])->assertStatus(200)
                ->assertJsonPath('data.status', LeaveRequestStatus::Cancelled->value);

            $bal2026->refresh();
            $bal2027->refresh();
            $this->assertSame('0.00', (string) $bal2026->used_days);
            $this->assertSame('5.00', (string) $bal2026->current_balance);
            $this->assertSame('0.00', (string) $bal2027->used_days);
            $this->assertSame('5.00', (string) $bal2027->current_balance);

            // Sandwich rule = true includes the holiday -> 4.00 days
            $holiday->update(['holiday_date' => '2027-01-01']);
            $sandwichType = HrLeaveType::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'SANDWICH',
                'name' => 'Sandwich Leave',
                'is_paid' => false,
                'sandwich_rule_applied' => true,
                'status' => 'active',
            ]);

            $this->postJson('/api/v1/hr/leave-requests', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'leave_type_id' => $sandwichType->id,
                'start_date' => '2026-12-30',
                'end_date' => '2027-01-02',
                'reason' => 'Sandwich test',
            ])->assertStatus(201)
                ->assertJsonPath('data.total_days', '4.00');
        });
    }

    public function test_comp_off_claim_requires_qualifying_holiday_or_rest_day_attendance_and_prevents_duplicates(): void
    {
        $this->withoutMiddleware();
        $this->trustTenantScopedRequestContextFromPayload();
        $tenantId = $this->tenant();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $userId = $this->createUser($tenantId);
            $this->actingAs(UserModel::query()->findOrFail($userId));
            $orgId = OrganizationUnitFixture::create(['tenant_id' => $tenantId, 'name' => 'HQ', 'code' => 'HQ-CO']);
            $employee = $this->createEmployee($tenantId, $orgId, 'CompOff Emp', 'EMP-CO-1');

            $shift = HrShift::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DAY-CO',
                'name' => 'Day Shift',
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'status' => 'active',
            ]);

            // Monday (2026-11-23) is a regular working day
            HrShiftAssignment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'shift_id' => $shift->id,
                'assignment_type' => ShiftAssignmentType::Recurring,
                'day_of_week' => 1,
                'assigned_by' => $userId,
                'assigned_at' => now(),
            ]);

            // 1. No attendance record on 2026-11-22 -> rejected
            $this->postJson('/api/v1/hr/comp-off/claim', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'worked_date' => '2026-11-22',
                'claimed_days' => '1.00',
                'reason' => 'No attendance',
            ])->assertStatus(422);

            // 2. Worked on a regular working day (Monday 2026-11-23) -> rejected
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-23',
                'shift_id' => $shift->id,
                'status' => AttendanceStatus::Present,
                'total_worked_minutes' => 480,
                'lock_status' => AttendanceLockStatus::Open,
            ]);
            $this->postJson('/api/v1/hr/comp-off/claim', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'worked_date' => '2026-11-23',
                'claimed_days' => '1.00',
                'reason' => 'Regular working day',
            ])->assertStatus(422);

            // 3. Worked on Sunday rest day (2026-11-22) -> accepted & linked to attendance record
            $restRecord = HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'attendance_date' => '2026-11-22',
                'status' => AttendanceStatus::RestDay,
                'total_worked_minutes' => 480,
                'lock_status' => AttendanceLockStatus::Open,
            ]);

            $claimRes = $this->postJson('/api/v1/hr/comp-off/claim', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'worked_date' => '2026-11-22',
                'claimed_days' => '1.00',
                'reason' => 'Sunday maintenance',
            ])->assertStatus(201);

            $claimId = (int) $claimRes->json('data.id');
            $claimRes->assertJsonPath('data.attendance_record_id', $restRecord->id)
                ->assertJsonPath('data.row_version', 1);

            // Unscheduled employee with Present status on a non-holiday cannot claim comp-off
            $unscheduledEmp = $this->createEmployee($tenantId, $orgId, 'Unscheduled Emp', 'EMP-CO-2');
            HrAttendanceRecord::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $unscheduledEmp->id,
                'attendance_date' => '2026-11-24',
                'status' => AttendanceStatus::Present,
                'total_worked_minutes' => 480,
                'lock_status' => AttendanceLockStatus::Open,
            ]);
            $this->postJson('/api/v1/hr/comp-off/claim', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $unscheduledEmp->id,
                'worked_date' => '2026-11-24',
                'claimed_days' => '1.00',
                'reason' => 'Normal day without schedule',
            ])->assertStatus(422);

            // 4. Duplicate claim for 2026-11-22 -> rejected
            $this->postJson('/api/v1/hr/comp-off/claim', [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'employee_id' => $employee->id,
                'worked_date' => '2026-11-22',
                'claimed_days' => '1.00',
                'reason' => 'Duplicate claim',
            ])->assertStatus(422);

            // 5. OCC stale check on actionCompOffClaim -> 409
            $this->patchJson("/api/v1/hr/comp-off/claims/{$claimId}/action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 99,
                'approve' => true,
            ])->assertStatus(409);

            // 6. Approve with valid expected_version=1 -> credits COMP_OFF balance
            $this->patchJson("/api/v1/hr/comp-off/claims/{$claimId}/action", [
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'expected_version' => 1,
                'approve' => true,
            ])->assertStatus(200)
                ->assertJsonPath('data.status', CompOffStatus::Approved->value);

            $this->assertTrue(
                HrLeaveBalance::query()
                    ->where('tenant_id', $tenantId)
                    ->where('employee_id', $employee->id)
                    ->whereHas('leaveType', fn ($q) => $q->where('code', 'COMP_OFF'))
                    ->where('current_balance', '1.00')
                    ->exists()
            );
        });
    }

    private function tenant(): int
    {
        $now = now();
        $code = Str::upper(Str::random(6));

        $tenantId = (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => $code,
            'name' => 'Leave Phase2 Tenant '.$code,
            'slug' => 'leave-phase2-'.strtolower($code),
            'status' => 'active',
            'status_changed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        ActiveTenantSubscriptionFixture::create($tenantId);

        return $tenantId;
    }

    private function createUser(int $tenantId): int
    {
        return TenantUserFixture::create([
            'tenant_id' => $tenantId,
            'email' => 'leave-admin-'.Str::lower(Str::random(6)).'@example.test',
        ]);
    }

    private function createEmployee(
        int $tenantId,
        int $orgId,
        string $name,
        string $number,
        ?int $departmentId = null,
        ?int $employmentTypeId = null,
    ): HrEmployee {
        if ($departmentId === null) {
            $dept = HrDepartment::create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $orgId,
                'code' => 'DEPT-'.Str::upper(Str::random(4)),
                'name' => 'Operations',
            ]);
            $departmentId = (int) $dept->id;
        }

        return HrEmployee::create([
            'tenant_id' => $tenantId,
            'organization_unit_id' => $orgId,
            'employee_number' => $number,
            'first_name' => $name,
            'display_name' => $name,
            'department_id' => $departmentId,
            'employment_type_id' => $employmentTypeId,
            'status' => EmployeeStatus::Active,
        ]);
    }
}
