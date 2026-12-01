<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Http\Requests\TenantScopedRequest;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentMethodType;

final class ListPaymentMethodRequest extends TenantScopedRequest
{
    public function rules(): array
    {
        return [
            'tenant_id' => ['required', 'integer', 'min:1'],
            'organization_unit_id' => ['nullable', 'integer', 'min:1'],
            'direction' => ['nullable', Rule::enum(PaymentDirection::class)],
            'method_type' => ['nullable', Rule::enum(PaymentMethodType::class)],
            'is_active' => ['nullable', 'boolean'],
            'include_overrides' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
            'expected_version' => [$this->isMethod('get') ? 'sometimes' : 'required', 'integer', 'min:1'],
        ];
    }
}
