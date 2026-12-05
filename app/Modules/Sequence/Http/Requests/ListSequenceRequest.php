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

final class ListSequenceRequest extends SequenceScopeRequest
{
    public function rules(): array
    {
        $maxPerPage = (int) config('sequence.pagination.max_per_page', 200);

        return parent::rules() + [
            'tenant_id' => ['required', 'integer'],
            'organization_unit_id' => ['nullable', 'integer'],
            'document_type' => ['nullable', 'string', 'max:255'],
            'period_type' => ['nullable', Rule::in(SequencePeriodType::values())],
            'period_value' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', ...$this->positiveIntegerRules(), 'max:'.intdiv(PHP_INT_MAX, $maxPerPage)],
            'per_page' => ['nullable', ...$this->positiveIntegerRules(), 'max:'.$maxPerPage],
        ];
    }
}
