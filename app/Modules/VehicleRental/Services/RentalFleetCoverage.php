<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Vehicle\Enums\VehicleOwnerType;
use Modules\Vehicle\Models\VehicleOwnership;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Models\OwnerAgreement;

final class RentalFleetCoverage
{
    /** @return Builder<VehicleOwnership> */
    public function company(int $tenantId, CarbonImmutable $from, CarbonImmutable $until): Builder
    {
        return VehicleOwnership::query()->forTenant($tenantId)->forOwnerType(VehicleOwnerType::Company)
            ->where('started_at', '<', OperationalTime::database($until))
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', OperationalTime::database($from)));
    }

    /** @return Builder<OwnerAgreement> */
    public function leases(int $tenantId, ?int $organizationUnitId, string $from, string $through): Builder
    {
        return OwnerAgreement::query()->forTenant($tenantId)
            ->where('organization_unit_id', $organizationUnitId)
            ->whereIn('status', [AgreementStatus::Active, AgreementStatus::Closed])
            ->where('starts_on', '<=', $through)
            ->where(fn (Builder $q) => $q->whereNull('ends_on')->orWhere('ends_on', '>=', $from))
            ->where(fn (Builder $q) => $q->whereNull('closed_on')->orWhere('closed_on', '>=', $from));
    }
}
