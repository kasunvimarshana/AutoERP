<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Services;

use InvalidArgumentException;
use Modules\Audit\Constants\AuditValidationCheck;
use Modules\Audit\Contracts\AuditCheckConfigInterface;
use Modules\Core\Contracts\OrganizationUnitDirectoryInterface;
use Modules\Core\Contracts\TenantDirectoryInterface;

final readonly class AuditOwnershipValidator
{
    private AuditCheckConfigInterface $config;

    public function __construct(
        private TenantDirectoryInterface $tenants,
        private OrganizationUnitDirectoryInterface $organizationUnits,
        ?AuditCheckConfigInterface $config = null,
    ) {
        $this->config = $config ?? new AuditCheckConfig;
    }

    /** @return array{tenant_name:string|null,organization_unit_name:string|null} */
    public function validatePlatformTarget(?int $tenantId): array
    {
        if ($tenantId === null) {
            return ['tenant_name' => null, 'organization_unit_name' => null];
        }

        return $this->validateSystemScope($tenantId, null);
    }

    /** @return array{tenant_name:string|null,organization_unit_name:string|null} */
    public function validateSystemScope(int $tenantId, ?int $organizationUnitId): array
    {
        $tenant = $this->tenants->summary($tenantId);

        $checkTenant = $this->config->isValidationEnabled()
            && $this->config->isValidationCheckEnabled(AuditValidationCheck::OwnershipTenantExists);

        if ($checkTenant && $tenant === null) {
            throw new InvalidArgumentException('Audit tenant scope does not exist.');
        }

        $tenantName = $tenant['name'] ?? null;
        $organizationName = null;

        if ($organizationUnitId !== null) {
            $organization = $this->organizationUnits->ownershipSummary($tenantId, $organizationUnitId);

            $checkOrg = $this->config->isValidationEnabled()
                && $this->config->isValidationCheckEnabled(AuditValidationCheck::OwnershipOrganizationScope);

            if ($checkOrg && $organization === null) {
                throw new InvalidArgumentException('Audit organization unit does not belong to the tenant scope.');
            }

            $organizationName = $organization['name'] ?? null;
        }

        return [
            'tenant_name' => $tenantName,
            'organization_unit_name' => $organizationName,
        ];
    }
}
