<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TenantPrivateFileServiceInterface;
use Modules\Hr\DTOs\EmployeeDocumentData;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeDocument;

final class EmployeeDocumentService
{
    public function __construct(
        private readonly EmployeeValidationService $validator,
        private readonly TenantPrivateFileServiceInterface $files,
    ) {}

    public function create(HrEmployee $employee, EmployeeDocumentData $data, ?string $uploadedPath = null): HrEmployeeDocument
    {
        $this->validator->assertDateRange($data->issuedDate, $data->expiryDate);

        return $employee->documents()->create($this->attributes($employee, $data) + [
            'file_path' => $uploadedPath ?? $this->legacyPath($data),
            'row_version' => 1,
        ]);
    }

    public function update(HrEmployee $employee, HrEmployeeDocument $document, EmployeeDocumentData $data, ?string $uploadedPath = null): HrEmployeeDocument
    {
        $this->owned($employee, $document);
        $this->validator->assertDateRange($data->issuedDate, $data->expiryDate);
        $oldKey = $document->uploadedFileKey();
        $path = $uploadedPath ?? ($oldKey === null ? $this->legacyPath($data) ?? $document->file_path : $document->file_path);
        $document->fill($this->attributes($employee, $data, false) + ['file_path' => $path]);
        if ($document->isDirty(['document_type', 'document_number', 'file_path', 'issued_date']) && $document->leaveRequests()->exists()) {
            throw new InvalidArgumentException('This document supports a leave request. Add a new document to replace its content.');
        }
        $document->save();

        if ($uploadedPath !== null && $oldKey !== null) {
            $tenantId = (int) $employee->tenant_id;
            $this->files->scheduleCleanup($tenantId, $oldKey, 'An employee document file was replaced.');
            DB::afterCommit(fn () => $this->files->processCleanup($tenantId, $oldKey));
        }

        return $document->refresh();
    }

    public function delete(HrEmployee $employee, HrEmployeeDocument $document): void
    {
        $this->owned($employee, $document);
        if ($document->leaveRequests()->exists()) {
            throw new InvalidArgumentException('This document supports a leave request and must be retained.');
        }
        $document->delete();
    }

    private function attributes(HrEmployee $employee, EmployeeDocumentData $data, bool $scope = true): array
    {
        return [...($scope ? ['tenant_id' => $employee->tenant_id, 'organization_unit_id' => $employee->organization_unit_id] : []), 'document_type' => $data->documentType, 'document_number' => $data->documentNumber, 'issued_date' => $data->issuedDate, 'expiry_date' => $data->expiryDate, 'status' => $data->status, 'notes' => $data->notes];
    }

    private function legacyPath(EmployeeDocumentData $data): ?string
    {
        if ($data->filePath !== null && str_starts_with($data->filePath, HrEmployeeDocument::FILE_PATH_PREFIX)) {
            throw new InvalidArgumentException('Upload the file to link it to the employee document.');
        }

        return $data->filePath;
    }

    private function owned(HrEmployee $employee, HrEmployeeDocument $row): void
    {
        if ((int) $row->employee_id !== (int) $employee->getKey()) {
            throw new InvalidArgumentException('Employee document does not belong to the employee.');
        }
    }
}
