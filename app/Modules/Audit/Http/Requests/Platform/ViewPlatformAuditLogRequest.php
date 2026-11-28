<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Http\Requests\Platform;

use Illuminate\Foundation\Http\FormRequest;
use Modules\Audit\Services\Platform\PlatformAuditAuthorizationService;

final class ViewPlatformAuditLogRequest extends FormRequest
{
    public function authorize(): bool
    {
        return app(PlatformAuditAuthorizationService::class)->canView();
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [];
    }
}
