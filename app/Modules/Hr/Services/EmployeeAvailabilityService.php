<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\DTOs\EmployeeAvailabilityData;
use Modules\Hr\Enums\EmployeeStatus;
use Modules\Hr\Models\HrEmployee;
use Modules\Hr\Models\HrEmployeeAvailability;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class EmployeeAvailabilityService
{
    public function __construct(private readonly TimezoneResolverInterface $timezones) {}

    public function create(HrEmployee $employee, EmployeeAvailabilityData $data, ?int $expectedVersion = null): HrEmployeeAvailability
    {
        return DB::transaction(function () use ($employee, $data, $expectedVersion): HrEmployeeAvailability {
            $current = HrEmployee::query()->whereKey($employee->getKey())->lockForUpdate()->firstOrFail();
            if ($expectedVersion !== null && $current->row_version !== $expectedVersion) {
                throw new ConflictHttpException('The employee changed. Reload before recording availability.');
            }
            if ($current->status === EmployeeStatus::Terminated) {
                throw new InvalidArgumentException('Availability cannot be changed for a terminated employee.');
            }

            $today = $this->timezones->today((int) $current->tenant_id, $current->organization_unit_id);
            $starts = $data->startsAt === null ? null : CarbonImmutable::parse($data->startsAt, $today->getTimezone());
            $ends = $data->endsAt === null ? null : CarbonImmutable::parse($data->endsAt, $today->getTimezone());
            if ($starts !== null && $ends !== null && $starts->greaterThan($ends)) {
                throw new InvalidArgumentException('Availability end time must be on or after the start time.');
            }
            $date = $data->availabilityDate === null ? null : CarbonImmutable::parse($data->availabilityDate)->toDateString();

            $row = $current->availabilities()->create([
                'tenant_id' => $current->tenant_id,
                'organization_unit_id' => $current->organization_unit_id,
                'availability_date' => $date,
                'availability_status' => $data->availabilityStatus,
                'source_type' => $data->sourceType,
                'source_id' => $data->sourceId,
                'reason' => $data->reason,
                'starts_at' => $starts?->setTimezone(date_default_timezone_get()),
                'ends_at' => $ends?->setTimezone(date_default_timezone_get()),
            ]);

            if ($starts === null && $ends === null && ($date === null || $date === $today->toDateString())
                && $current->availability_status !== $data->availabilityStatus) {
                $current->update(['availability_status' => $data->availabilityStatus, 'row_version' => $current->row_version + 1]);
            }

            return $row;
        });
    }

    public function updateCurrent(HrEmployee $employee, EmployeeAvailabilityData $data, int $expectedVersion): HrEmployee
    {
        $this->create($employee, $data, $expectedVersion);

        return $employee->refresh();
    }
}
