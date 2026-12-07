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
use Modules\Hr\Services\LeaveManagementService;
use Modules\Tenant\Constants\TenantStatus;
use Modules\Tenant\Models\TenantModel;

final class RefreshLeaveEntitlementsCommand extends Command
{
    protected $signature = 'hr:refresh-leave-entitlements {--tenant= : Specific tenant ID}';

    protected $description = 'Post elapsed leave accruals, carry unused balances forward, and expire unused carry-forward leave.';

    public function handle(
        LeaveManagementService $leave,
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
        foreach ($tenantIds as $id) {
            if ($entitlements->featureEnabled((int) $id, TenantFeature::HR)) {
                $count = $tenancy->runForTenant((int) $id, static fn (): int => $leave->refreshEntitlementsForTenant((int) $id));
                $this->info("Tenant {$id} checked {$count} leave balances.");
            }
        }

        return self::SUCCESS;
    }
}
