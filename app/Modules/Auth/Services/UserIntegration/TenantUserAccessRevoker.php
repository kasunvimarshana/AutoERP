<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Services\UserIntegration;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Services\Credentials\PasswordCredentialService;
use Modules\Auth\Services\TenantTokenService;
use Modules\User\Contracts\TenantUserAccessRevokerInterface;

final readonly class TenantUserAccessRevoker implements TenantUserAccessRevokerInterface
{
    public function __construct(
        private TenantTokenService $tokens,
        private PasswordCredentialService $credentials,
    ) {}

    public function revokeSessionsForUser(int $tenantId, int $userId, string $reason): void
    {
        if ($tenantId < 1 || $userId < 1 || trim($reason) === '') {
            throw new \InvalidArgumentException('Tenant, user, and revocation reason are required.');
        }

        $this->tokens->revokeUserSessions($tenantId, $userId, $reason);
    }

    public function revokeAllForUser(int $tenantId, int $userId, string $reason): void
    {
        DB::transaction(function () use ($tenantId, $userId, $reason): void {
            $this->revokeSessionsForUser($tenantId, $userId, $reason);
            $this->credentials->revokeTenantUser($tenantId, $userId);
        }, 3);
    }
}
