<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\Payment\Http\Requests;

use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Payment\Services\PaymentAuthorizationService;

final class PreviewChequeTemplateRequest extends TenantScopedRequest
{
    public function authorize(): bool
    {
        if (! parent::authorize()) {
            return false;
        }

        $authorization = app(PaymentAuthorizationService::class);
        $userId = $this->currentUserId();
        $tenantId = $this->tenantId();

        return $authorization->can($userId, $tenantId, PaymentPermission::TEMPLATES_CREATE)
            || $authorization->can($userId, $tenantId, PaymentPermission::TEMPLATES_UPDATE);
    }

    public function rules(): array
    {
        return UpsertChequeTemplateRequest::layoutRules(['required']);
    }
}
