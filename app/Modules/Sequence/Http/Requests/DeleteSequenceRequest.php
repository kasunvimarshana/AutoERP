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

final class DeleteSequenceRequest extends SequenceScopeRequest
{
    public function rules(): array
    {
        return parent::rules() + ['expected_version' => ['sometimes', 'required', ...$this->positiveIntegerRules()]];
    }

    public function expectedVersion(): ?int
    {
        $version = $this->validated('expected_version');

        return $version === null ? null : (int) $version;
    }
}
