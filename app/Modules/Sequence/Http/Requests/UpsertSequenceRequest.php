<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Sequence\Constants\SequencePeriodType;

final class UpsertSequenceRequest extends SequenceScopeRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'tenant_id' => ['required', 'integer'],
            'organization_unit_id' => ['nullable', 'integer'],
            'document_type' => [$this->isMethod('post') ? 'required' : 'sometimes', 'string', 'max:255'],
            'prefix' => ['nullable', 'string', 'max:255'],
            'suffix' => ['nullable', 'string', 'max:255'],
            'padding' => ['nullable', 'integer', 'min:1', 'max:18'],
            'next_number' => ['nullable', 'integer', 'min:1'],
            'period_type' => ['nullable', Rule::in(SequencePeriodType::values())],
            'period_value' => ['nullable', 'string', 'max:255'],
            'metadata' => ['nullable', 'array'],
            'row_version' => ['nullable', 'integer', 'min:1'],
            'expected_version' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
