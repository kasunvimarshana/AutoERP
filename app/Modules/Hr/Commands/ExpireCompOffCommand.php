<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Commands;

use Illuminate\Console\Command;
use Modules\Core\Contracts\TenantEntitlementReaderInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Hr\Services\CompOffEntitlementService;
use Modules\Tenant\Constants\TenantStatus;
use Modules\Tenant\Models\TenantModel;

final class ExpireCompOffCommand extends Command
{
    protected $signature = 'hr:expire-comp-off {--tenant= : Specific tenant ID}';

    protected $description = 'Expire unused compensatory off credits after the supporting claims expire.';

    public function handle(
        CompOffEntitlementService $compOff,
        TenantExecutionContextInterface $tenancy,
        TenantEntitlementReaderInterface $entitlements,
    ): int {
        $tenant = $this->option('tenant');
        if ($tenant !== null && filter_var($tenant, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            $this->error('Enter a valid tenant ID.');

            return self::INVALID;
        }

        $tenantIds = $tenancy->runAsControlPlane(static fn () => TenantModel::query()->where('status', TenantStatus::ACTIVE)
            ->when($tenant !== null, static fn ($query) => $query->whereKey((int) $tenant))->orderBy('id')->pluck('id')->all());
        if ($tenant !== null && $tenantIds === []) {
            $this->error('The requested tenant is unavailable.');

            return self::FAILURE;
        }

        foreach ($tenantIds as $tenantId) {
            if ($entitlements->featureEnabled((int) $tenantId, TenantFeature::HR)) {
                $count = $tenancy->runForTenant((int) $tenantId, static fn (): int => $compOff->expireForTenant((int) $tenantId));
                $this->info("Tenant {$tenantId} recorded {$count} compensatory off expirations.");
            }
        }

        return self::SUCCESS;
    }
}
