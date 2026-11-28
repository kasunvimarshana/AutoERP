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
use Illuminate\Validation\ValidationException;
use Modules\VehicleRental\Constants\RunningChartFields;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Http\Requests\AgreementRequest;
use Modules\VehicleRental\Http\Requests\RunningChartRegisterRequest;
use Modules\VehicleRental\Http\Resources\RunningChartHistoryResource;
use Modules\VehicleRental\Http\Resources\RunningChartRegisterResource;
use Modules\VehicleRental\Http\Resources\RunningChartResource;
use Modules\VehicleRental\Services\RunningChartRegisterService;
use Modules\VehicleRental\Services\RunningChartService;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

final class RunningChartController
{
    public function __construct(private readonly RunningChartService $charts) {}

    public function destroy(AgreementRequest $request, ?int $first = null, ?int $second = null): JsonResponse
    {
        throw new MethodNotAllowedHttpException([], 'Running charts cannot be deleted to preserve physical usage evidence. Use chart reversal instead.');
    }

    public function register(RunningChartRegisterRequest $request, RunningChartRegisterService $register): AnonymousResourceCollection
    {
        return RunningChartRegisterResource::collection($register->list($request->context(), $request->only(['search', 'chart_status', 'from', 'until', 'customer_agreement_id', 'owner_agreement_id', 'vehicle_use_id', 'kind']), $request->perPage()));
    }

    public function index(AgreementRequest $request, int $use): AnonymousResourceCollection
    {
        return RunningChartResource::collection($this->charts->list($request->context(), $use, $request->perPage()));
    }

    public function store(AgreementRequest $request, ?int $use = null): JsonResponse
    {
        $data = $request->validate([
            'vehicle_use_id' => [$use === null ? 'required' : 'nullable', 'integer', 'min:1'],
            'corrects_chart_id' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($use !== null && isset($data['vehicle_use_id']) && (int) $data['vehicle_use_id'] !== $use) {
            throw ValidationException::withMessages(['vehicle_use_id' => ['Vehicle use in request payload does not match route URL parameter.']]);
        }
        $useId = $use ?? (int) $data['vehicle_use_id'];

        return (new RunningChartResource($this->charts->create($request->context(), $useId, $request->expectedVersion(), $request->only(RunningChartFields::MUTABLE), isset($data['corrects_chart_id']) ? (int) $data['corrects_chart_id'] : null)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(AgreementRequest $request, int $first, ?int $second = null): RunningChartResource
    {
        $useId = $second !== null ? $first : null;
        $chartId = $second ?? $first;

        return new RunningChartResource($this->charts->find($request->context(), $chartId, $useId));
    }

    public function update(AgreementRequest $request, int $first, ?int $second = null): RunningChartResource
    {
        $useId = $second !== null ? $first : null;
        $chartId = $second ?? $first;

        return new RunningChartResource($this->charts->change($request->context(), $chartId, $request->expectedVersion(), RunningChartAction::Update, $request->only(RunningChartFields::MUTABLE), useId: $useId));
    }

    public function transition(AgreementRequest $request, int $first, string|int $second, ?string $third = null): RunningChartResource
    {
        $useId = $third !== null ? $first : null;
        $chartId = $third !== null ? (int) $second : $first;
        $action = $third ?? (string) $second;

        return new RunningChartResource($this->charts->change($request->context(), $chartId, $request->expectedVersion(), RunningChartAction::from($action), reason: $request->input('reason'), useId: $useId));
    }

    public function history(AgreementRequest $request, int $first, ?int $second = null): AnonymousResourceCollection
    {
        $useId = $second !== null ? $first : null;
        $chartId = $second ?? $first;

        return RunningChartHistoryResource::collection($this->charts->find($request->context(), $chartId, $useId)->history()->with('actor')->paginate($request->perPage()));
    }
}
