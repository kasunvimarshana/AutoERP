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

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Contracts\TenantPrivateFileServiceInterface;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeDocument;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class EmployeeDocumentFiles
{
    private const EXTENSIONS = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    private const MAX_KB = 10240;

    public function __construct(private readonly TenantPrivateFileServiceInterface $files) {}

    /** @return list<string> */
    public static function uploadRules(): array
    {
        return ['nullable', 'file', 'mimetypes:'.implode(',', array_keys(self::EXTENSIONS)), 'max:'.self::MAX_KB];
    }

    public function withUpload(HrEmployee $employee, ?UploadedFile $file, string $field, Closure $write, bool $leaveEvidence = false): mixed
    {
        if ($file === null) {
            return $write(null);
        }

        $extension = self::EXTENSIONS[$file->getMimeType()] ?? null;
        if ($extension === null) {
            throw ValidationException::withMessages([$field => 'Upload a PDF, JPEG, or PNG file.']);
        }
        $tenantId = (int) $employee->tenant_id;
        $directory = HrEmployeeDocument::fileDirectory((int) $employee->id);
        try {
            $stored = $this->files->storeFile(
                $tenantId,
                $directory.($leaveEvidence ? '/leave/' : '/').$extension,
                $file->getPathname(),
                $file->getClientOriginalName(),
                array_keys(self::EXTENSIONS),
                self::MAX_KB * 1024,
            );
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages([$field => $exception->getMessage()]);
        }

        try {
            return $write(HrEmployeeDocument::FILE_PATH_PREFIX.$stored['object_key']);
        } catch (Throwable $exception) {
            $this->files->discardUnreferenced($tenantId, $stored['object_key'], 'Employee document transaction failed.');

            throw $exception;
        }
    }

    public function download(HrEmployeeDocument $document): StreamedResponse
    {
        $key = $document->uploadedFileKey();
        abort_if($key === null, 404, 'This document has no uploaded file.');

        $extension = basename(dirname($key));
        $stream = $this->files->readStream((int) $document->tenant_id, $key);

        return response()->streamDownload(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, "employee-document-{$document->id}.{$extension}", [
            'Content-Type' => array_search($extension, self::EXTENSIONS, true),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
