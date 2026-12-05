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

final class GenerateSequenceNumberRequest extends PreviewSequenceNumberRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'metadata' => ['nullable', 'array'],
            'idempotency_key' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $this->merge(['idempotency_key' => $this->header('Idempotency-Key')]);
    }
}
