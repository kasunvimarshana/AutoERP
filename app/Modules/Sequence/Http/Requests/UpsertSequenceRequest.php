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
use Illuminate\Validation\Validator;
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
            'padding' => ['nullable', ...$this->positiveIntegerRules(), 'max:18'],
            'next_number' => ['nullable', ...$this->positiveIntegerRules()],
            'period_type' => ['nullable', Rule::in(SequencePeriodType::values())],
            'period_value' => ['nullable', 'string', 'max:255'],
            'at_date' => $this->businessDateRules(),
            'metadata' => ['nullable', 'array'],
            'row_version' => ['nullable', ...$this->positiveIntegerRules()],
            'expected_version' => ['nullable', ...$this->positiveIntegerRules()],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $data = $validator->getData();
                if (! $this->isMethod('post')
                    && isset($data['expected_version'], $data['row_version'])
                    && ! $validator->errors()->hasAny(['expected_version', 'row_version'])
                    && (int) $data['expected_version'] !== (int) $data['row_version']) {
                    $validator->errors()->add('row_version', 'The row version must match the expected version when both are supplied.');
                }
            },
        ];
    }
}
