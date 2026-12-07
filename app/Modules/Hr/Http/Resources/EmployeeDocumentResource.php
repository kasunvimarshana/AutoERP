<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Http\Resources;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class EmployeeDocumentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $hasFile = $this->uploadedFileKey() !== null;

        return [
            'id' => $this->getKey(),
            'row_version' => (int) $this->row_version,
            'document_type' => $this->document_type instanceof BackedEnum ? $this->document_type->value : $this->document_type,
            'document_number' => $this->document_number,
            'issued_date' => $this->issued_date?->toDateString(),
            'expiry_date' => $this->expiry_date?->toDateString(),
            'file_path' => $hasFile ? null : $this->file_path,
            'has_file' => $hasFile,
            'can_download_file' => $hasFile && ! $this->isLeaveUpload(),
            'status' => $this->status instanceof BackedEnum ? $this->status->value : $this->status,
            'notes' => $this->notes,
        ];
    }
}
