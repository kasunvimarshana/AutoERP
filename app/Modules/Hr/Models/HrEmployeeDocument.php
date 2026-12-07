<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\TenantOwnedModel;
use Modules\Hr\Enums\EmployeeDocumentStatus;
use Modules\Hr\Enums\EmployeeDocumentType;

final class HrEmployeeDocument extends TenantOwnedModel
{
    use SoftDeletes;

    public const FILE_PATH_PREFIX = 'hr-file:';

    protected $table = 'hr_employee_documents';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_merge(parent::casts(), ['tenant_id' => 'integer', 'organization_unit_id' => 'integer', 'employee_id' => 'integer', 'document_type' => EmployeeDocumentType::class, 'issued_date' => 'date', 'expiry_date' => 'date', 'status' => EmployeeDocumentStatus::class]);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(HrEmployee::class, 'employee_id');
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(HrLeaveRequest::class, 'attachment_document_id');
    }

    public static function fileDirectory(int $employeeId): string
    {
        return "hr/employees/{$employeeId}/documents";
    }

    public function uploadedFileKey(): ?string
    {
        $prefix = self::FILE_PATH_PREFIX.self::fileDirectory((int) $this->employee_id).'/';
        $path = (string) $this->file_path;
        if (! str_starts_with($path, $prefix)
            || preg_match('#\A(?:leave/)?(?:pdf|jpg|png)/[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}\z#i', substr($path, strlen($prefix))) !== 1) {
            return null;
        }

        return substr($path, strlen(self::FILE_PATH_PREFIX));
    }

    public function isLeaveUpload(): bool
    {
        return str_starts_with($this->uploadedFileKey() ?? '', self::fileDirectory((int) $this->employee_id).'/leave/');
    }
}
