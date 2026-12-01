<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Requests;

final class UpdateRentalExpenseRequest extends StoreRentalExpenseRequest
{
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            ...array_map(static fn (array $rules): array => ['sometimes', ...$rules], parent::rules()),
        ];
    }
}
