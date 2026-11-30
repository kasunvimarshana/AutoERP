<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Constants\OperationalFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementStatus;
use Modules\VehicleRental\Enums\BillingCycleStatus;
use Modules\VehicleRental\Enums\DriverIdentitySource;
use Modules\VehicleRental\Enums\RunningChartAction;
use Modules\VehicleRental\Enums\RunningChartEntryType;
use Modules\VehicleRental\Enums\RunningChartStatus;
use Modules\VehicleRental\Enums\VehicleUseStatus;
use Modules\VehicleRental\Models\BillingCycleChart;
use Modules\VehicleRental\Models\CustomerUsageCharge;
use Modules\VehicleRental\Models\OwnerUsageCharge;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleUse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class RunningChartService
{
    public function __construct(
        private readonly RentalAuthorization $authorization,
        private readonly AgreementValidation $contextValidation,
        private readonly RunningChartValidation $validation,
        private readonly OdometerContinuity $odometerContinuity,
        private readonly RunningChartNumberService $numbers,
        private readonly RentalCalendar $calendar,
        private readonly OwnerSettlementBillingService $ownerSettlements,
    ) {}

    public function list(AgreementContext $context, int $useId, int $perPage): LengthAwarePaginator
    {
        $this->authorization->assertChart($context, RunningChartAction::Create, false);
        VehicleUse::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($useId);

        return RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)->where('vehicle_use_id', $useId)->with(['vehicleUse.customerAgreement', 'vehicleUse.ownerAgreement', 'correctsChart', 'correctedByChart'])->orderByDesc('starts_at')->orderByDesc('id')->paginate($perPage);
    }

    public function find(AgreementContext $context, int $id, ?int $useId = null): RunningChart
    {
        $this->authorization->assertChart($context, RunningChartAction::Create, false);

        $query = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId);
        if ($useId !== null) {
            $query->where('vehicle_use_id', $useId);
        }

        return $query->with(['vehicleUse.customerAgreement', 'vehicleUse.ownerAgreement', 'correctsChart', 'correctedByChart'])->findOrFail($id);
    }

    public function delete(AgreementContext $context, int $id): never
    {
        $this->authorization->assertChart($context, RunningChartAction::Create, true);
        throw new \LogicException('Preserve Running Chart evidence. Use reversal.');
    }

    public function create(AgreementContext $context, int $useId, int $expectedUseVersion, array $input, ?int $corrects = null): RunningChart
    {
        $this->authorization->assertChart($context, RunningChartAction::Create, true);
        $this->contextValidation->assertContext($context);

        return $this->atomic(function () use ($context, $useId, $expectedUseVersion, $input, $corrects): RunningChart {
            $use = $this->lockedUse($context, $useId);
            $this->version($use->row_version, $expectedUseVersion);
            if ($corrects !== null) {
                $original = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->findOrFail($corrects);
                if ((int) $original->vehicle_use_id !== $useId || $original->status !== RunningChartStatus::Reversed) {
                    throw ValidationException::withMessages(['corrects_chart_id' => ['Select a reversed chart from the same vehicle use.']]);
                }
            }
            $reference = $input['reference'] ?? null;
            $generateReference = $reference === null || (is_string($reference) && trim($reference) === '');
            $data = $this->validation->validate($generateReference ? array_replace($input, ['reference' => null]) : $input, $context, $use, $generateReference);
            $this->assertCoverage($use, $data['starts_at'], $data['ends_at']);
            $this->assertUniqueChartPeriod($use, $data);
            if ($generateReference) {
                $data['reference'] = $this->numbers->next($context, $this->calendar->civilDate($context, OperationalTime::parse($data['starts_at_input'], 'starts_at')));
            }
            $chart = new RunningChart;
            $chart->forceFill(array_merge($data, ['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId, 'vehicle_use_id' => $useId, 'vehicle_use_version' => $use->row_version, 'corrects_chart_id' => $corrects, 'status' => RunningChartStatus::Draft, 'row_version' => AgreementFields::INITIAL_VERSION]))->save();
            $this->record($chart, $context, RunningChartAction::Create);

            return $chart->load(['vehicleUse.customerAgreement', 'vehicleUse.ownerAgreement', 'correctsChart', 'correctedByChart']);
        });
    }

    public function change(AgreementContext $context, int $id, int $expectedVersion, RunningChartAction $action, array $input = [], ?string $reason = null, ?int $useId = null): RunningChart
    {
        $this->authorization->assertChart($context, $action, true);
        $this->contextValidation->assertContext($context);

        return $this->atomic(function () use ($context, $id, $expectedVersion, $action, $input, $reason, $useId): RunningChart {
            $query = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId);
            if ($useId !== null) {
                $query->where('vehicle_use_id', $useId);
            }
            $snapshot = $query->findOrFail($id);
            $use = $this->lockedUse($context, (int) $snapshot->vehicle_use_id);
            if ($action === RunningChartAction::Finalize) {
                $this->lockDriverTimeline($context, $snapshot);
            }
            $chartQuery = RunningChart::query()->forContext($context->tenantId, $context->organizationUnitId);
            if ($useId !== null) {
                $chartQuery->where('vehicle_use_id', $useId);
            }
            $chart = $chartQuery->lockForUpdate()->findOrFail($id);
            $this->version($chart->row_version, $expectedVersion);
            if ($action === RunningChartAction::Update && $chart->status === RunningChartStatus::Draft) {
                $existing = [
                    'reference' => $chart->reference,
                    'entry_type' => $chart->entry_type?->value,
                    'starts_at' => $chart->starts_at_input,
                    'ends_at' => $chart->ends_at_input,
                    'start_odometer' => $chart->start_odometer,
                    'end_odometer' => $chart->end_odometer,
                    'garage_km' => $chart->garage_km,
                    'commercial_km' => $chart->commercial_km,
                    'ac_mode' => $chart->ac_mode?->value,
                    'normal_ot_minutes' => $chart->normal_ot_minutes,
                    'double_ot_minutes' => $chart->double_ot_minutes,
                    'triple_ot_minutes' => $chart->triple_ot_minutes,
                    'night_outs' => $chart->night_outs,
                    'driver_identity_source' => $chart->driver_identity_source?->value,
                    'driver_employee_id' => $chart->driver_employee_id,
                    'driver_name_snapshot' => $chart->driver_name_snapshot,
                    'driver_reference_snapshot' => $chart->driver_reference_snapshot,
                    'driver_observation' => $chart->driver_observation,
                    'notes' => $chart->notes,
                ];
                $mergedInput = array_merge($existing, $input);
                $reference = $mergedInput['reference'];
                if ($reference === null || (is_string($reference) && trim($reference) === '')) {
                    $mergedInput['reference'] = $chart->reference;
                }
                $data = $this->validation->validate($mergedInput, $context, $use);
                $this->assertCoverage($use, $data['starts_at'], $data['ends_at']);
                if ($chart->entry_type->value !== $data['entry_type']
                    || $chart->getRawOriginal('starts_at') !== $data['starts_at']
                    || $chart->getRawOriginal('ends_at') !== $data['ends_at']) {
                    $this->assertUniqueChartPeriod($use, $data, $chart->id);
                }
                $chart->forceFill($data);
            } elseif ($action === RunningChartAction::Discard && $chart->status === RunningChartStatus::Draft) {
                Validator::make(['reason' => trim($reason ?? '')], ['reason' => ['required', 'string', 'max:'.AgreementFields::NOTES_LENGTH]])->validate();
                $chart->status = RunningChartStatus::Discarded;
            } elseif ($action === RunningChartAction::Finalize && $chart->status === RunningChartStatus::Draft) {
                if ($use->status === VehicleUseStatus::Planned) {
                    throw ValidationException::withMessages(['status' => ['Hand over the vehicle before finalizing running charts.']]);
                }
                if ($use->status === VehicleUseStatus::Cancelled) {
                    throw ValidationException::withMessages(['status' => ['Cannot finalize running charts for a cancelled vehicle assignment.']]);
                }
                $use->loadMissing(['customerAgreement', 'ownerAgreement']);
                if (($chart->entry_type === RunningChartEntryType::Customer || $chart->entry_type === RunningChartEntryType::Combined)
                    && $use->customerAgreement?->status === AgreementStatus::Draft) {
                    throw ValidationException::withMessages(['status' => ['Activate the customer agreement before finalizing running charts.']]);
                }
                if (($chart->entry_type === RunningChartEntryType::Owner || $chart->entry_type === RunningChartEntryType::Combined)
                    && $use->ownerAgreement?->status === AgreementStatus::Draft) {
                    throw ValidationException::withMessages(['status' => ['Activate the owner agreement before finalizing running charts.']]);
                }
                $startsAt = $chart->starts_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
                $endsAt = $chart->ends_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
                $this->assertCoverage($use, $startsAt, $endsAt);

                $tz = $this->calendar->timezone($context);
                $now = $this->calendar->now($context)->addMinutes(OperationalFields::CLOCK_DRIFT_TOLERANCE_MINUTES);
                if ($chart->starts_at->setTimezone($tz)->greaterThan($now)) {
                    throw ValidationException::withMessages(['starts_at' => ['Usage has not started yet. Running charts can only be finalized as physical evidence after the trip has concluded.']]);
                }
                if ($chart->ends_at->setTimezone($tz)->greaterThan($now)) {
                    throw ValidationException::withMessages(['ends_at' => ['Usage is currently ongoing. Running charts can only be finalized as physical evidence after the trip has concluded.']]);
                }

                $chart->starts_at = $startsAt;
                $chart->ends_at = $endsAt;
                $timeline = RunningChart::query()->forTenant($context->tenantId)->whereKeyNot($chart->id)->where('status', RunningChartStatus::Finalized->value)
                    ->whereIn('entry_type', $chart->entry_type->overlappingTypes())
                    ->whereHas('vehicleUse', fn ($q) => $q->where('vehicle_id', $use->vehicle_id));
                if ((clone $timeline)->where('starts_at', '<', $chart->ends_at)->where('ends_at', '>', $chart->starts_at)->lockForUpdate()->first(['id']) !== null) {
                    throw new ConflictHttpException('Finalized usage already covers this vehicle period.');
                }
                $this->assertDriverAvailable($context, $chart);
                $this->odometerContinuity->assertReading($context->tenantId, (int) $use->vehicle_id, $chart->starts_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT), $chart->start_odometer, $chart->entry_type);
                $this->odometerContinuity->assertReading($context->tenantId, (int) $use->vehicle_id, $chart->ends_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT), $chart->end_odometer, $chart->entry_type);
                $chart->vehicle_use_version = $use->row_version;
                $chart->status = RunningChartStatus::Finalized;
                $chart->finalized_at = now();
            } elseif ($action === RunningChartAction::Reverse && $chart->status === RunningChartStatus::Finalized) {
                Validator::make(['reason' => $reason], ['reason' => ['required', 'string', 'max:'.AgreementFields::NOTES_LENGTH]])->validate();
                if (trim($reason ?? '') === '') {
                    throw ValidationException::withMessages(['reason' => ['Explain the reversal.']]);
                }
                $isAttachedToFinalizedCycle = BillingCycleChart::query()
                    ->where('tenant_id', $context->tenantId)
                    ->where('running_chart_id', $chart->id)
                    ->whereHas('billingCycle', fn ($q) => $q->where('status', BillingCycleStatus::Finalized))
                    ->exists();

                if ($isAttachedToFinalizedCycle) {
                    throw new ConflictHttpException('Cannot reverse a running chart that has been billed in a finalized billing cycle.');
                }

                $isAttachedToOpenCycle = BillingCycleChart::query()
                    ->where('tenant_id', $context->tenantId)
                    ->where('running_chart_id', $chart->id)
                    ->whereHas('billingCycle', fn ($q) => $q->where('status', '!=', BillingCycleStatus::Cancelled))
                    ->lockForUpdate()
                    ->first(['id']) !== null;

                if ($isAttachedToOpenCycle) {
                    throw new ConflictHttpException('Remove this running chart from the open billing cycle before reversing it.');
                }
                $this->ownerSettlements->assertChartCanReverse($context, $chart);

                foreach ([CustomerUsageCharge::class, OwnerUsageCharge::class] as $charges) {
                    if ($charges::query()->forTenant($context->tenantId)->where('running_chart_id', $chart->id)->whereNull('voided_at')->lockForUpdate()->exists()) {
                        throw new ConflictHttpException('Release the invoices and void all customer and owner usage charges before reversing this chart.');
                    }
                }
                $chart->status = RunningChartStatus::Reversed;
                $chart->reversed_at = now();
            } else {
                throw ValidationException::withMessages(['status' => ['Invalid action. Finalized evidence cannot be edited.']]);
            }
            $chart->row_version++;
            $chart->save();
            $this->record($chart, $context, $action, $reason);

            return $chart->load(['vehicleUse.customerAgreement', 'vehicleUse.ownerAgreement', 'correctsChart', 'correctedByChart']);
        });
    }

    private function assertUniqueChartPeriod(VehicleUse $use, array $data, ?int $exceptId = null): void
    {
        // The vehicle and dispatch rows are already locked. Use a locking read so
        // a create that waited on the vehicle sees the preceding committed chart.
        $duplicate = RunningChart::query()->forContext($use->tenant_id, $use->organization_unit_id)
            ->where('vehicle_use_id', $use->id)
            ->whereIn('status', [RunningChartStatus::Draft, RunningChartStatus::Finalized])
            ->whereIn('entry_type', RunningChartEntryType::from($data['entry_type'])->overlappingTypes())
            ->where('starts_at', $data['starts_at'])
            ->where('ends_at', $data['ends_at'])
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->lockForUpdate()
            ->first(['id', 'status']);

        if ($duplicate !== null) {
            throw new ConflictHttpException($duplicate->status === RunningChartStatus::Draft
                ? 'A draft already records this vehicle period for the selected billing side. Open the existing chart to edit it.'
                : 'A finalized chart already records this vehicle period for the selected billing side. Review the existing chart.');
        }
    }

    private function lockDriverTimeline(AgreementContext $context, RunningChart $chart): void
    {
        $timeline = $this->driverIdentityQuery($context, $chart);
        if ($timeline === null) {
            return;
        }

        // Lock every row for this identity in stable order before the current chart row. Two
        // concurrent finalizations for the same driver therefore serialize before overlap checks.
        $timeline->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function assertDriverAvailable(AgreementContext $context, RunningChart $chart): void
    {
        $conflicts = $this->driverIdentityQuery($context, $chart);
        if ($conflicts === null) {
            return;
        }

        $query = $conflicts->whereKeyNot($chart->id)
            ->where('status', RunningChartStatus::Finalized->value)
            ->where('starts_at', '<', $chart->ends_at)
            ->where('ends_at', '>', $chart->starts_at);

        if ($chart->entry_type === RunningChartEntryType::Customer) {
            $query->where(function (Builder $q) use ($chart): void {
                $q->whereHas('vehicleUse', fn ($u) => $u->where('vehicle_id', '!=', $chart->vehicleUse->vehicle_id))
                    ->orWhereIn('entry_type', [RunningChartEntryType::Customer->value, RunningChartEntryType::Combined->value]);
            });
        } elseif ($chart->entry_type === RunningChartEntryType::Owner) {
            $query->where(function (Builder $q) use ($chart): void {
                $q->whereHas('vehicleUse', fn ($u) => $u->where('vehicle_id', '!=', $chart->vehicleUse->vehicle_id))
                    ->orWhereIn('entry_type', [RunningChartEntryType::Owner->value, RunningChartEntryType::Combined->value]);
            });
        }

        if ($query->first(['id']) !== null) {
            throw new ConflictHttpException('This driver already has finalized Rental usage during the selected period.');
        }
    }

    private function driverIdentityQuery(AgreementContext $context, RunningChart $chart): ?Builder
    {
        if ($chart->driver_identity_source === null) {
            return null;
        }

        $query = RunningChart::query()->forTenant($context->tenantId);
        if ($chart->driver_identity_source === DriverIdentitySource::Employee) {
            return $query->where('driver_identity_source', DriverIdentitySource::Employee->value)
                ->where('driver_employee_id', $chart->driver_employee_id);
        }

        return $query->where('driver_identity_source', DriverIdentitySource::External->value)
            ->where('driver_reference_snapshot', $chart->driver_reference_snapshot);
    }

    private function lockedUse(AgreementContext $context, int $id): VehicleUse
    {
        $snapshot = VehicleUse::query()->forContext($context->tenantId, $context->organizationUnitId)->findOrFail($id);
        Vehicle::query()->withTrashed()->where('tenant_id', $context->tenantId)->lockForUpdate()->findOrFail($snapshot->vehicle_id);

        return VehicleUse::query()->forContext($context->tenantId, $context->organizationUnitId)->lockForUpdate()->findOrFail($id);
    }

    private function assertCoverage(VehicleUse $use, string &$start, string &$end): void
    {
        if (! in_array($use->status, [VehicleUseStatus::Planned, VehicleUseStatus::InCustody, VehicleUseStatus::Returned], true)) {
            throw ValidationException::withMessages(['period' => ['Usage must fall within actual customer custody.']]);
        }

        $usageStart = CarbonImmutable::createFromFormat(OperationalFields::DATABASE_TIMESTAMP_FORMAT, $start, OperationalFields::UTC);
        $usageEnd = CarbonImmutable::createFromFormat(OperationalFields::DATABASE_TIMESTAMP_FORMAT, $end, OperationalFields::UTC);

        if ($use->handed_over_at !== null) {
            $handover = CarbonImmutable::createFromFormat(OperationalFields::DATABASE_TIMESTAMP_FORMAT, $use->handed_over_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT), OperationalFields::UTC);
            if ($usageStart < $handover) {
                if ($usageStart >= $handover->subMinute()) {
                    $start = $use->handed_over_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
                    $usageStart = $handover;
                } else {
                    throw ValidationException::withMessages([
                        'period' => ['Usage must fall within actual customer custody.'],
                        'starts_at' => ['Usage must fall within actual customer custody.'],
                    ]);
                }
            }
        } elseif ($use->status === VehicleUseStatus::Planned) {
            $plannedStart = CarbonImmutable::createFromFormat(OperationalFields::DATABASE_TIMESTAMP_FORMAT, $use->starts_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT), OperationalFields::UTC);
            if ($usageStart < $plannedStart) {
                if ($usageStart >= $plannedStart->subMinute()) {
                    $start = $use->starts_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
                    $usageStart = $plannedStart;
                } else {
                    throw ValidationException::withMessages([
                        'period' => ['Usage must fall within planned assignment period.'],
                        'starts_at' => ['Usage must fall within planned assignment period.'],
                    ]);
                }
            }
        }

        if ($use->returned_at !== null) {
            $return = CarbonImmutable::createFromFormat(OperationalFields::DATABASE_TIMESTAMP_FORMAT, $use->returned_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT), OperationalFields::UTC);
            if ($usageStart >= $return) {
                throw ValidationException::withMessages([
                    'period' => ['Usage must fall within actual customer custody.'],
                    'starts_at' => ['Usage cannot start after vehicle return.'],
                ]);
            }
            if ($usageEnd > $return) {
                if ($usageEnd <= $return->addMinute()) {
                    $end = $use->returned_at->format(OperationalFields::DATABASE_TIMESTAMP_FORMAT);
                    $usageEnd = $return;
                } else {
                    throw ValidationException::withMessages([
                        'period' => ['Usage must fall within actual customer custody.'],
                        'ends_at' => ['Usage must fall within actual customer custody.'],
                    ]);
                }
            }
        }

        if ($usageEnd <= $usageStart) {
            throw ValidationException::withMessages(['ends_at' => ['Usage end must follow usage start.']]);
        }
    }

    private function version(int $actual, int $expected): void
    {
        if ($actual !== $expected) {
            throw new ConflictHttpException('This record changed. Reload before continuing.');
        }
    }

    private function record(RunningChart $chart, AgreementContext $context, RunningChartAction $action, ?string $reason = null): void
    {
        $chart->history()->make()->forceFill(['tenant_id' => $context->tenantId, 'actor_id' => $context->actorId, 'row_version' => $chart->row_version, 'action' => $action->value, 'reason' => $reason, 'snapshot' => $chart->attributesToArray(), 'recorded_at' => now()])->save();
    }

    private function atomic(callable $operation): RunningChart
    {
        try {
            return DB::transaction($operation);
        } catch (UniqueConstraintViolationException $error) {
            throw new ConflictHttpException('Chart reference or correction already exists. Reload and review.', $error);
        }
    }
}
