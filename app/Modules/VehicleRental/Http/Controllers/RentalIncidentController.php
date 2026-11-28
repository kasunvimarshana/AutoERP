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
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Modules\VehicleRental\Enums\IncidentReviewAction;
use Modules\VehicleRental\Enums\IncidentStatus;
use Modules\VehicleRental\Enums\IncidentType;
use Modules\VehicleRental\Http\Requests\RentalIncidentRequest;
use Modules\VehicleRental\Http\Resources\IncidentRunningChartOptionResource;
use Modules\VehicleRental\Http\Resources\IncidentVehicleUseOptionResource;
use Modules\VehicleRental\Http\Resources\RentalIncidentHistoryResource;
use Modules\VehicleRental\Http\Resources\RentalIncidentResource;
use Modules\VehicleRental\Services\RentalIncidentService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

final class RentalIncidentController
{
    public function __construct(private readonly RentalIncidentService $incidents) {}

    public function vehicleUseOptions(RentalIncidentRequest $request): AnonymousResourceCollection
    {
        return IncidentVehicleUseOptionResource::collection($this->incidents->vehicleUseOptions(
            $request->context(), $request->input('search'), $request->perPage(),
        ));
    }

    public function runningChartOptions(RentalIncidentRequest $request, int $use): AnonymousResourceCollection
    {
        return IncidentRunningChartOptionResource::collection($this->incidents->runningChartOptions(
            $request->context(), $use, $request->perPage(),
        ));
    }

    public function index(RentalIncidentRequest $request): AnonymousResourceCollection
    {
        $status = $request->input('status') !== null ? IncidentStatus::tryFrom((string) $request->input('status')) : null;
        $type = $request->input('incident_type') !== null ? IncidentType::tryFrom((string) $request->input('incident_type')) : null;

        return RentalIncidentResource::collection($this->incidents->list(
            $request->context(),
            $request->perPage(),
            $request->input('search'),
            $status,
            $type,
        ));
    }

    public function store(RentalIncidentRequest $request): JsonResponse
    {
        $data = $request->only([
            'vehicle_use_id', 'expected_use_version', 'running_chart_id', 'incident_type',
            'occurred_on', 'evidence_reference', 'description',
        ]);

        return (new RentalIncidentResource($this->incidents->create($request->context(), $data)))
            ->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(RentalIncidentRequest $request, int $incident): RentalIncidentResource
    {
        return new RentalIncidentResource($this->incidents->find($request->context(), $incident));
    }

    public function history(RentalIncidentRequest $request, int $incident): AnonymousResourceCollection
    {
        return RentalIncidentHistoryResource::collection($this->incidents->history(
            $request->context(), $incident, $request->perPage(),
        ));
    }

    public function review(RentalIncidentRequest $request, int $incident, string $action): RentalIncidentResource
    {
        return new RentalIncidentResource($this->incidents->review(
            $request->context(),
            $incident,
            $request->expectedVersion(),
            IncidentReviewAction::from($action),
            (string) $request->input('reason', ''),
        ));
    }

    public function destroy(?int $incident = null): JsonResponse
    {
        throw new MethodNotAllowedHttpException([], 'Rental incidents cannot be deleted to preserve legal and risk evidence.');
    }
}
