<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\VehicleRental\Http\Requests\VehicleDriverReassignmentRequest;
use Modules\VehicleRental\Services\VehicleDriverReassignmentService;
use Symfony\Component\HttpFoundation\Response;

final class VehicleDriverReassignmentController
{
    public function __construct(private readonly VehicleDriverReassignmentService $service) {}

    public function index(VehicleDriverReassignmentRequest $request): JsonResponse
    {
        $agreementId = $request->validated('customer_agreement_id');
        $reassignments = $this->service->listReassignments(
            $request->context(),
            $agreementId === null ? null : (int) $agreementId,
            $request->perPage(),
        );

        return response()->json([
            'data' => $reassignments->items(),
            'meta' => [
                'current_page' => $reassignments->currentPage(),
                'last_page' => $reassignments->lastPage(),
                'per_page' => $reassignments->perPage(),
                'total' => $reassignments->total(),
                'from' => $reassignments->firstItem(),
                'to' => $reassignments->lastItem(),
            ],
        ]);
    }

    public function reassignDriver(VehicleDriverReassignmentRequest $request, int $chart): JsonResponse
    {
        $driverId = (int) $request->input('driver_employee_id');
        $reason = (string) $request->input('reason');
        $expectedVersion = $request->expectedVersion();

        $reassignment = $this->service->reassignRunningChartDriver(
            $request->context(),
            $chart,
            $driverId,
            $reason,
            $expectedVersion
        );

        return response()->json(['data' => $reassignment], Response::HTTP_CREATED);
    }

    public function reassignUseDriver(VehicleDriverReassignmentRequest $request, int $use): JsonResponse
    {
        $driverId = (int) $request->input('driver_employee_id');
        $effectiveAt = (string) ($request->input('effective_at') ?? now()->toDateTimeString());
        $reason = (string) $request->input('reason');
        $expectedVersion = $request->expectedVersion();

        $reassignment = $this->service->reassignVehicleUseDriver(
            $request->context(),
            $use,
            $driverId,
            $effectiveAt,
            $reason,
            $expectedVersion
        );

        return response()->json(['data' => $reassignment], Response::HTTP_CREATED);
    }

    public function replaceVehicle(VehicleDriverReassignmentRequest $request, int $use): JsonResponse
    {
        $reassignment = $this->service->replaceVehicle(
            $request->context(),
            $use,
            $request->validated(),
            $request->expectedVersion()
        );

        return response()->json(['data' => $reassignment], Response::HTTP_CREATED);
    }
}
