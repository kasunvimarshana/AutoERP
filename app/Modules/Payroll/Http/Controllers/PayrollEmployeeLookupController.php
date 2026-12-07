<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payroll\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Hr\Services\EmployeeQueryService;
use Modules\Payroll\Http\Requests\PayrollRequest;

final class PayrollEmployeeLookupController
{
    public function __invoke(PayrollRequest $request, EmployeeQueryService $employees): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'for_salary_assignment' => ['sometimes', 'boolean'],
        ]);

        return response()->json($employees->lookupActiveIdentity(
            $request->tenantId(),
            $request->organizationUnitId(),
            trim($validated['search'] ?? ''),
            $request->perPage(),
            includeShared: ! $request->boolean('for_salary_assignment'),
        ));
    }
}
