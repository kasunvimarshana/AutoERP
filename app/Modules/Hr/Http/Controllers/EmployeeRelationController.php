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

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Modules\Hr\Http\Requests\EmployeeRelationRequest;
use Modules\Hr\Http\Requests\ListEmployeeRequest;
use Modules\Hr\Http\Resources\EmployeeAddressResource;
use Modules\Hr\Http\Resources\EmployeeAvailabilityResource;
use Modules\Hr\Http\Resources\EmployeeCertificationAssignmentResource;
use Modules\Hr\Http\Resources\EmployeeContactResource;
use Modules\Hr\Http\Resources\EmployeeDocumentResource;
use Modules\Hr\Http\Resources\EmployeeLicenseAssignmentResource;
use Modules\Hr\Http\Resources\EmployeeRateResource;
use Modules\Hr\Http\Resources\EmployeeSkillAssignmentResource;
use Modules\Hr\Http\Resources\EmployeeStatusHistoryResource;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Services\EmployeeAddressService;
use Modules\Hr\Services\EmployeeAvailabilityService;
use Modules\Hr\Services\EmployeeCertificationService;
use Modules\Hr\Services\EmployeeContactService;
use Modules\Hr\Services\EmployeeDocumentFiles;
use Modules\Hr\Services\EmployeeDocumentService;
use Modules\Hr\Services\EmployeeLicenseService;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Hr\Services\EmployeeRateService;
use Modules\Hr\Services\EmployeeRelationQueryService;
use Modules\Hr\Services\EmployeeSkillService;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class EmployeeRelationController
{
    public function __construct(private readonly EmployeeQueryService $employees, private readonly EmployeeRelationQueryService $relations, private readonly EmployeeContactService $contacts, private readonly EmployeeAddressService $addresses, private readonly EmployeeDocumentService $documents, private readonly EmployeeSkillService $skills, private readonly EmployeeCertificationService $certifications, private readonly EmployeeLicenseService $licenses, private readonly EmployeeRateService $rates, private readonly EmployeeAvailabilityService $availability) {}

    public function contacts(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeContactResource::collection($this->relations->paginate($this->employee($r, $employee), 'contacts', $r->perPage()));
    }

    public function storeContact(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->mutate($r, $employee, fn (HrEmployee $employee): JsonResponse => $this->created(
            new EmployeeContactResource($this->contacts->create($employee, $r->contactData($r->validated()))),
        ));
    }

    public function updateContact(EmployeeRelationRequest $r, int $employee, int $contact): JsonResource
    {
        return $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $contact): JsonResource {
            $record = $this->lockedRelation($employee, 'contacts', $contact, (int) $r->validated('expected_version'));
            $record->row_version = (int) $record->row_version + 1;

            return new EmployeeContactResource($this->contacts->update($employee, $record, $r->contactData($r->validated())));
        });
    }

    public function destroyContact(EmployeeRelationRequest $r, int $employee, int $contact): JsonResponse
    {
        $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $contact): void {
            $record = $this->lockedRelation($employee, 'contacts', $contact, (int) $r->validated('expected_version'));
            $this->contacts->delete($employee, $record);
        });

        return response()->json(null, 204);
    }

    public function addresses(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeAddressResource::collection($this->relations->paginate($this->employee($r, $employee), 'addresses', $r->perPage()));
    }

    public function storeAddress(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->mutate($r, $employee, fn (HrEmployee $employee): JsonResponse => $this->created(
            new EmployeeAddressResource($this->addresses->create($employee, $r->addressData($r->validated()))),
        ));
    }

    public function updateAddress(EmployeeRelationRequest $r, int $employee, int $address): JsonResource
    {
        return $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $address): JsonResource {
            $record = $this->lockedRelation($employee, 'addresses', $address, (int) $r->validated('expected_version'));
            $record->row_version = (int) $record->row_version + 1;

            return new EmployeeAddressResource($this->addresses->update($employee, $record, $r->addressData($r->validated())));
        });
    }

    public function destroyAddress(EmployeeRelationRequest $r, int $employee, int $address): JsonResponse
    {
        $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $address): void {
            $record = $this->lockedRelation($employee, 'addresses', $address, (int) $r->validated('expected_version'));
            $this->addresses->delete($employee, $record);
        });

        return response()->json(null, 204);
    }

    public function documents(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeDocumentResource::collection($this->relations->paginate($this->employee($r, $employee), 'documents', $r->perPage()));
    }

    public function downloadDocument(ListEmployeeRequest $r, int $employee, int $document, EmployeeDocumentFiles $files): StreamedResponse
    {
        $record = $this->employee($r, $employee)->documents()->findOrFail($document);
        abort_if($record->isLeaveUpload(), 404);

        return $files->download($record);
    }

    public function storeDocument(EmployeeRelationRequest $r, int $employee, EmployeeDocumentFiles $files): JsonResponse
    {
        return $files->withUpload($this->employee($r, $employee), $r->file('file'), 'file',
            fn (?string $path): JsonResponse => $this->mutate($r, $employee, fn (HrEmployee $record): JsonResponse => $this->created(
                new EmployeeDocumentResource($this->documents->create($record, $r->documentData($r->validated()), $path)),
            )),
        );
    }

    public function updateDocument(EmployeeRelationRequest $r, int $employee, int $document, EmployeeDocumentFiles $files): JsonResource
    {
        return $files->withUpload($this->employee($r, $employee), $r->file('file'), 'file',
            fn (?string $path): JsonResource => $this->mutate($r, $employee, function (HrEmployee $record) use ($r, $document, $path): JsonResource {
                $existing = $this->lockedRelation($record, 'documents', $document, (int) $r->validated('expected_version'));
                $existing->row_version = (int) $existing->row_version + 1;

                return new EmployeeDocumentResource($this->documents->update($record, $existing, $r->documentData($r->validated()), $path));
            }),
        );
    }

    public function destroyDocument(EmployeeRelationRequest $r, int $employee, int $document): JsonResponse
    {
        $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $document): void {
            $record = $this->lockedRelation($employee, 'documents', $document, (int) $r->validated('expected_version'));
            $this->documents->delete($employee, $record);
        });

        return response()->json(null, 204);
    }

    public function skills(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeSkillAssignmentResource::collection($this->relations->paginate($this->employee($r, $employee), 'skillAssignments', $r->perPage()));
    }

    public function storeSkill(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->mutate($r, $employee, fn (HrEmployee $employee): JsonResponse => $this->created(
            new EmployeeSkillAssignmentResource($this->skills->create($employee, $r->skillData($r->validated()))->load('skill')),
        ));
    }

    public function updateSkill(EmployeeRelationRequest $r, int $employee, int $assignment): JsonResource
    {
        return $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $assignment): JsonResource {
            $record = $this->lockedRelation($employee, 'skillAssignments', $assignment, (int) $r->validated('expected_version'));
            $record->row_version = (int) $record->row_version + 1;

            return new EmployeeSkillAssignmentResource($this->skills->update($employee, $record, $r->skillData($r->validated())));
        });
    }

    public function destroySkill(EmployeeRelationRequest $r, int $employee, int $assignment): JsonResponse
    {
        $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $assignment): void {
            $record = $this->lockedRelation($employee, 'skillAssignments', $assignment, (int) $r->validated('expected_version'));
            $this->skills->delete($employee, $record);
        });

        return response()->json(null, 204);
    }

    public function certifications(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeCertificationAssignmentResource::collection($this->relations->paginate($this->employee($r, $employee), 'certificationAssignments', $r->perPage()));
    }

    public function storeCertification(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->mutate($r, $employee, fn (HrEmployee $employee): JsonResponse => $this->created(
            new EmployeeCertificationAssignmentResource($this->certifications->create($employee, $r->certificationData($r->validated()))->load('certification')),
        ));
    }

    public function updateCertification(EmployeeRelationRequest $r, int $employee, int $assignment): JsonResource
    {
        return $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $assignment): JsonResource {
            $record = $this->lockedRelation($employee, 'certificationAssignments', $assignment, (int) $r->validated('expected_version'));
            $record->row_version = (int) $record->row_version + 1;

            return new EmployeeCertificationAssignmentResource($this->certifications->update($employee, $record, $r->certificationData($r->validated())));
        });
    }

    public function destroyCertification(EmployeeRelationRequest $r, int $employee, int $assignment): JsonResponse
    {
        $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $assignment): void {
            $record = $this->lockedRelation($employee, 'certificationAssignments', $assignment, (int) $r->validated('expected_version'));
            $this->certifications->delete($employee, $record);
        });

        return response()->json(null, 204);
    }

    public function licenses(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeLicenseAssignmentResource::collection($this->relations->paginate($this->employee($r, $employee), 'licenseAssignments', $r->perPage()));
    }

    public function storeLicense(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->mutate($r, $employee, fn (HrEmployee $employee): JsonResponse => $this->created(
            new EmployeeLicenseAssignmentResource($this->licenses->create($employee, $r->licenseData($r->validated()))->load('license')),
        ));
    }

    public function updateLicense(EmployeeRelationRequest $r, int $employee, int $assignment): JsonResource
    {
        return $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $assignment): JsonResource {
            $record = $this->lockedRelation($employee, 'licenseAssignments', $assignment, (int) $r->validated('expected_version'));
            $record->row_version = (int) $record->row_version + 1;

            return new EmployeeLicenseAssignmentResource($this->licenses->update($employee, $record, $r->licenseData($r->validated())));
        });
    }

    public function destroyLicense(EmployeeRelationRequest $r, int $employee, int $assignment): JsonResponse
    {
        $this->mutate($r, $employee, function (HrEmployee $employee) use ($r, $assignment): void {
            $record = $this->lockedRelation($employee, 'licenseAssignments', $assignment, (int) $r->validated('expected_version'));
            $this->licenses->delete($employee, $record);
        });

        return response()->json(null, 204);
    }

    public function rates(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeRateResource::collection($this->relations->paginate($this->employee($r, $employee), 'rates', $r->perPage()));
    }

    public function storeRate(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->mutate($r, $employee, fn (HrEmployee $employee): JsonResponse => $this->created(
            new EmployeeRateResource($this->rates->create($employee, $r->rateData($r->validated()))->load('currency')),
        ));
    }

    public function availability(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeAvailabilityResource::collection($this->relations->paginate($this->employee($r, $employee), 'availabilities', $r->perPage()));
    }

    public function storeAvailability(EmployeeRelationRequest $r, int $employee): JsonResponse
    {
        return $this->created(new EmployeeAvailabilityResource($this->availability->create($this->employee($r, $employee), $r->availabilityData($r->validated()), (int) $r->validated('row_version'))));
    }

    public function statusHistory(ListEmployeeRequest $r, int $employee): AnonymousResourceCollection
    {
        return EmployeeStatusHistoryResource::collection($this->relations->paginate($this->employee($r, $employee), 'statusHistories', $r->perPage()));
    }

    private function employee(ListEmployeeRequest|EmployeeRelationRequest $r, int $id): HrEmployee
    {
        return $this->employees->employee($id, $r->tenantId(), $r->organizationUnitId());
    }

    private function created(JsonResource $resource): JsonResponse
    {
        return $resource->response()->setStatusCode(201);
    }

    private function mutate(EmployeeRelationRequest $request, int $employeeId, Closure $write): mixed
    {
        return DB::transaction(function () use ($request, $employeeId, $write): mixed {
            $employee = $this->employees->employee($employeeId, $request->tenantId(), $request->organizationUnitId(), lock: true);

            return $write($employee);
        }, attempts: 3);
    }

    private function lockedRelation(HrEmployee $employee, string $relation, int $id, int $expectedVersion): Model
    {
        $record = $this->relations->lock($employee, $relation, $id);
        if ((int) $record->row_version !== $expectedVersion) {
            throw new ConflictHttpException('This employee record has changed. Reload before continuing.');
        }

        return $record;
    }
}
