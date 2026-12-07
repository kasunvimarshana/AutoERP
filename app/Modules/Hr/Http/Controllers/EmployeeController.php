<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Http\Requests\ChangeEmployeeStatusRequest;
use Modules\Hr\Http\Requests\EmployeeActionRequest;
use Modules\Hr\Http\Requests\EmployeeRelationRequest;
use Modules\Hr\Http\Requests\ListEmployeeRequest;
use Modules\Hr\Http\Requests\StoreEmployeeRequest;
use Modules\Hr\Http\Requests\StoreEmployeeWithRelationsRequest;
use Modules\Hr\Http\Requests\UpdateEmployeeRequest;
use Modules\Hr\Http\Resources\EmployeeResource;
use Modules\Hr\Http\Resources\EmployeeSummaryResource;
use Modules\Hr\Services\EmployeeAccountService;
use Modules\Hr\Services\EmployeeAvailabilityService;
use Modules\Hr\Services\EmployeeCreationService;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Hr\Services\EmployeeStatusService;
use Modules\Hr\Services\EmployeeUpdateService;
use Modules\User\Models\UserModel;

final class EmployeeController
{
    public function __construct(private readonly EmployeeQueryService $queries, private readonly EmployeeCreationService $creation, private readonly EmployeeUpdateService $updates, private readonly EmployeeStatusService $statuses, private readonly EmployeeAvailabilityService $availability) {}

    public function index(ListEmployeeRequest $request): AnonymousResourceCollection
    {
        return EmployeeSummaryResource::collection($this->queries->paginate($request->validated(), $request->tenantId(), $request->organizationUnitId(), $request->perPage()));
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        return $this->created($this->creation->create($request->toData()));
    }

    public function storeWithRelations(StoreEmployeeWithRelationsRequest $request): JsonResponse
    {
        return $this->created($this->creation->create($request->toData()));
    }

    public function show(ListEmployeeRequest $request, int $employee): EmployeeResource
    {
        return new EmployeeResource($this->queries->find($employee, $request->tenantId(), $request->organizationUnitId()));
    }

    public function update(UpdateEmployeeRequest $request, int $employee): EmployeeResource
    {
        return new EmployeeResource($this->updates->update($this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId()), $request->toData()));
    }

    public function destroy(EmployeeActionRequest $request, int $employee): JsonResponse
    {
        $this->queries->delete($this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId()), $request->rowVersion());

        return response()->json(null, 204);
    }

    public function activate(EmployeeActionRequest $request, int $employee): EmployeeResource
    {
        return $this->changeTo($request, $employee, EmployeeStatus::Active);
    }

    public function deactivate(EmployeeActionRequest $request, int $employee): EmployeeResource
    {
        return $this->changeTo($request, $employee, EmployeeStatus::Inactive);
    }

    public function changeStatus(ChangeEmployeeStatusRequest $request, int $employee): EmployeeResource
    {
        $person = $this->statuses->change($this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId()), $request->toData());

        return new EmployeeResource($person->load(['department', 'designation', 'employmentType', 'reportingManager']));
    }

    public function changeAvailability(EmployeeRelationRequest $request, int $employee): EmployeeResource
    {
        $person = $this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId());
        $person = $this->availability->updateCurrent($person, $request->availabilityData($request->validated()), (int) $request->validated('row_version'));

        return new EmployeeResource($person->load(['department', 'designation', 'employmentType', 'reportingManager']));
    }

    public function lookup(ListEmployeeRequest $request, ?string $kind = null): AnonymousResourceCollection
    {
        return EmployeeSummaryResource::collection($this->queries->lookup($request->validated(), $request->tenantId(), $request->organizationUnitId(), $request->perPage(), $kind ?? 'all'));
    }

    public function lookupSelf(ListEmployeeRequest $request): AnonymousResourceCollection
    {
        return EmployeeSummaryResource::collection($this->queries->lookup(
            $request->validated(), $request->tenantId(), $request->organizationUnitId(), $request->perPage(), 'all', (int) $request->userId(),
        ));
    }

    public function account(TenantScopedRequest $request, int $employee): JsonResponse
    {
        $person = $this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId());
        $account = $person->user()->first(['id', 'first_name', 'last_name', 'email']);

        return response()->json(['data' => $account === null ? null : $this->accountOption($account)]);
    }

    public function accountLookup(TenantScopedRequest $request, int $employee, EmployeeAccountService $accounts): JsonResponse
    {
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:100']]);
        $person = $this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId());
        $options = $accounts->lookup($person, $request->organizationUnitId(), trim((string) ($validated['search'] ?? '')), $request->perPage());

        return response()->json($options->through($this->accountOption(...)));
    }

    public function linkAccount(TenantScopedRequest $request, int $employee, EmployeeAccountService $accounts): EmployeeResource
    {
        $validated = $request->validate(['row_version' => ['required', 'integer', 'min:1'], 'user_id' => ['present', 'nullable', 'integer', 'min:1']]);
        $person = $this->queries->employee($employee, $request->tenantId(), $request->organizationUnitId());
        $userId = isset($validated['user_id']) ? (int) $validated['user_id'] : null;
        $person = $accounts->link($person, $request->organizationUnitId(), $userId, (int) $validated['row_version']);

        return new EmployeeResource($person->load(['department', 'designation', 'employmentType', 'reportingManager']));
    }

    /** @return array{id: int, name: string, code: string} */
    private function accountOption(UserModel $account): array
    {
        return ['id' => (int) $account->getKey(), 'name' => $account->name, 'code' => $account->email];
    }

    private function changeTo(EmployeeActionRequest $request, int $id, EmployeeStatus $status): EmployeeResource
    {
        return new EmployeeResource($this->statuses->changeTo($this->queries->employee($id, $request->tenantId(), $request->organizationUnitId()), $status, $request->rowVersion(), $request->currentUserId()));
    }

    private function created($employee): JsonResponse
    {
        return (new EmployeeResource($employee))->response()->setStatusCode(201);
    }
}
