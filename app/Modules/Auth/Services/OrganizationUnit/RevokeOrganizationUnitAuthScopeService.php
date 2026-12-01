<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Services\OrganizationUnit;

use Modules\Auth\Services\TenantTokenService;
use Modules\Core\Contracts\OrganizationUnitAuthScopeRevokerInterface;

final readonly class RevokeOrganizationUnitAuthScopeService implements OrganizationUnitAuthScopeRevokerInterface
{
    public function __construct(private TenantTokenService $tokens) {}

    public function revokeForUserOrganizationUnit(int $tenantId, int $userId, int $organizationUnitId): void
    {
        if ($tenantId < 1 || $userId < 1 || $organizationUnitId < 1) {
            throw new \InvalidArgumentException('Valid tenant, user, and organization-unit identifiers are required.');
        }

        $this->tokens->revokeUserSessions($tenantId, $userId, 'Organization-unit access was removed.', $organizationUnitId);
    }
}
