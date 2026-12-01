<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Modules\Auth\Http\Requests\ListSessionsRequest;
use Modules\Auth\Http\Requests\RevokeSessionRequest;
use Modules\Auth\Http\Responses\AuthResponseFactory;
use Modules\Auth\Services\TenantSessionService;
use Modules\Core\Contracts\CurrentUserContextAccessorInterface;

final class TenantSessionController extends Controller
{
    public function __construct(
        private readonly TenantSessionService $sessions,
        private readonly AuthResponseFactory $responses,
        private readonly CurrentUserContextAccessorInterface $currentUser,
    ) {}

    public function index(ListSessionsRequest $request): JsonResponse
    {
        $token = $this->currentUser->requireCurrent()->tokenPayload();

        return $this->responses->success([
            'data' => $this->sessions->listForUser(
                (int) $token['tenant_id'],
                (int) $token['tenant_user_id'],
            ),
        ]);
    }

    public function revoke(RevokeSessionRequest $request, string $session): JsonResponse
    {
        $token = $this->currentUser->requireCurrent()->tokenPayload();
        $this->sessions->revokeByPublicId(
            (int) $token['tenant_id'],
            (int) $token['tenant_user_id'],
            $session,
            (string) ($request->validated('reason') ?? 'User revoked session.'),
        );

        return $this->responses->success();
    }
}
