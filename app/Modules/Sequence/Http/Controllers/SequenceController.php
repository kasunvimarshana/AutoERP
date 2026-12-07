<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Core\Results\Error;
use Modules\Sequence\Constants\SequenceErrorCode;
use Modules\Sequence\Http\Requests\DeleteSequenceRequest;
use Modules\Sequence\Http\Requests\GenerateSequenceNumberRequest;
use Modules\Sequence\Http\Requests\ListSequenceRequest;
use Modules\Sequence\Http\Requests\PreviewSequenceNumberRequest;
use Modules\Sequence\Http\Requests\SequenceScopeRequest;
use Modules\Sequence\Http\Requests\UpsertSequenceRequest;
use Modules\Sequence\Http\Resources\SequenceResource;
use Modules\Sequence\Services\Sequences\CreateSequenceService;
use Modules\Sequence\Services\Sequences\DeleteSequenceService;
use Modules\Sequence\Services\Sequences\GenerateSequenceNumberService;
use Modules\Sequence\Services\Sequences\GetSequenceService;
use Modules\Sequence\Services\Sequences\ListSequencesService;
use Modules\Sequence\Services\Sequences\PreviewSequenceNumberService;
use Modules\Sequence\Services\Sequences\UpdateSequenceService;

final class SequenceController extends Controller
{
    public function __construct(
        private readonly ListSequencesService $listSequences,
        private readonly GetSequenceService $getSequence,
        private readonly CreateSequenceService $createSequence,
        private readonly UpdateSequenceService $updateSequence,
        private readonly DeleteSequenceService $deleteSequence,
        private readonly PreviewSequenceNumberService $previewSequenceNumber,
        private readonly GenerateSequenceNumberService $generateSequenceNumber,
    ) {}

    public function index(ListSequenceRequest $request): JsonResponse
    {
        $page = $this->listSequences->execute($request->validated());

        return response()->json([
            'data' => SequenceResource::collection($page->items)->resolve(),
            'meta' => $page->paginationMeta(),
        ]);
    }

    public function show(SequenceScopeRequest $request, int|string $sequence): JsonResponse|SequenceResource
    {
        $result = $this->getSequence->execute($sequence, $request->tenantId(), $request->sequenceOrganizationUnitId());

        return $result->isFailure() ? $this->failure($result->errorOrFail()) : new SequenceResource($result->valueOrFail());
    }

    public function store(UpsertSequenceRequest $request): JsonResponse
    {
        $result = $this->createSequence->execute($request->validated());

        return $result->isFailure()
            ? $this->failure($result->errorOrFail())
            : (new SequenceResource($result->valueOrFail()))->response()->setStatusCode(201);
    }

    public function update(UpsertSequenceRequest $request, int|string $sequence): JsonResponse|SequenceResource
    {
        $result = $this->updateSequence->execute($sequence, $request->validated(), $request->tenantId(), $request->sequenceOrganizationUnitId());

        return $result->isFailure() ? $this->failure($result->errorOrFail()) : new SequenceResource($result->valueOrFail());
    }

    public function destroy(DeleteSequenceRequest $request, int|string $sequence): JsonResponse
    {
        $result = $this->deleteSequence->execute($sequence, $request->tenantId(), $request->sequenceOrganizationUnitId(), $request->expectedVersion());

        return $result->isFailure() ? $this->failure($result->errorOrFail()) : response()->json(null, 204);
    }

    public function previewNumber(PreviewSequenceNumberRequest $request): JsonResponse
    {
        $result = $this->previewSequenceNumber->execute($request->validated());

        return $result->isFailure() ? $this->failure($result->errorOrFail()) : response()->json($result->valueOrFail());
    }

    public function generateNumber(GenerateSequenceNumberRequest $request): JsonResponse
    {
        $result = $this->generateSequenceNumber->execute(
            $request->safe()->except('idempotency_key'),
            idempotencyKey: $request->validated('idempotency_key'),
            actorId: $request->userId(),
        );

        return $result->isFailure() ? $this->failure($result->errorOrFail()) : response()->json($result->valueOrFail());
    }

    private function failure(Error $error): JsonResponse
    {
        $status = match ($error->code) {
            SequenceErrorCode::NOT_FOUND => 404,
            SequenceErrorCode::CONFLICT, SequenceErrorCode::CONCURRENCY_CONFLICT => 409,
            SequenceErrorCode::INTERNAL_ERROR => 500,
            default => 422,
        };

        return response()->json(['message' => $error->message], $status);
    }
}
