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
use Illuminate\Support\Facades\Validator;
use Modules\Core\Contracts\TenantEntitlementReaderInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Hr\Services\AttendanceAnomalyService;
use Modules\Tenant\Constants\TenantStatus;
use Modules\Tenant\Models\TenantModel;

final class DetectMissingPunchesCommand extends Command
{
    protected $signature = 'hr:detect-missing-punches {--tenant= : Specific Tenant ID} {--date= : Attendance date to scan (defaults to yesterday)}';

    protected $description = 'Scan attendance records to detect missing in/out punches, unpaired breaks, and duration anomalies.';

    public function handle(
        AttendanceAnomalyService $anomalyService,
        TenantExecutionContextInterface $tenancy,
        TenantEntitlementReaderInterface $entitlements,
    ): int {
        $validator = Validator::make($this->options(), [
            'tenant' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::INVALID;
        }
        $tenantId = $this->option('tenant');
        $date = $this->option('date');
        $tenantIds = $tenancy->runAsControlPlane(static fn () => TenantModel::query()
            ->where('status', TenantStatus::ACTIVE)
            ->when($tenantId !== null, static fn ($query) => $query->whereKey((int) $tenantId))
            ->orderBy('id')->pluck('id')->all());
        if ($tenantId !== null && $tenantIds === []) {
            $this->error('The requested tenant is unavailable.');

            return self::FAILURE;
        }

        $totalDetected = 0;

        foreach ($tenantIds as $tenantId) {
            if (! $entitlements->featureEnabled((int) $tenantId, TenantFeature::HR)) {
                continue;
            }

            $result = $tenancy->runForTenant((int) $tenantId, static fn () => $anomalyService->scanAnomalies((int) $tenantId, $date));
            $totalDetected += $result['anomalies_detected'];

            $this->info("Tenant #{$tenantId}: scanned {$result['total_scanned']} records, detected {$result['anomalies_detected']} anomalies.");
        }

        $this->info("Complete: {$totalDetected} total anomalies detected and flagged for regularization.");

        return self::SUCCESS;
    }
}
