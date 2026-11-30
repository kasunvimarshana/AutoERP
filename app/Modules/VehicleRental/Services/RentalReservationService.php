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
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Customer\Models\Customer;
use Modules\ReferenceData\Models\CurrencyModel;
use Modules\Sequence\Services\Sequences\GenerateSequenceNumberService;
use Modules\Vehicle\Models\Vehicle;
use Modules\Vehicle\Models\VehicleCategory;
use Modules\Vehicle\Services\VehicleAvailabilityService;
use Modules\VehicleRental\Constants\AgreementFields;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\DriverMode;
use Modules\VehicleRental\Enums\RentalBasis;
use Modules\VehicleRental\Enums\RentalReservationStatus;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\RentalReservation;
use Modules\VehicleRental\Models\RentalReservationHistory;
use RuntimeException;

final class RentalReservationService
{
    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        RentalReservationStatus::Draft->value => [RentalReservationStatus::Pending->value, RentalReservationStatus::Confirmed->value, RentalReservationStatus::Cancelled->value],
        RentalReservationStatus::Pending->value => [RentalReservationStatus::Confirmed->value, RentalReservationStatus::Cancelled->value, RentalReservationStatus::Expired->value],
        RentalReservationStatus::Confirmed->value => [RentalReservationStatus::Cancelled->value, RentalReservationStatus::Expired->value],
        RentalReservationStatus::Converted->value => [],
        RentalReservationStatus::Cancelled->value => [],
        RentalReservationStatus::Expired->value => [],
    ];

    private const RESERVATION_DOCUMENT_TYPE = 'vehicle_rental_reservation';

    private const RESERVATION_PREFIX = 'RR-{PERIOD}-';

    private const PERIOD_TYPE = 'yearly';

    private const PADDING = 5;

    private const MAX_GENERATION_ATTEMPTS = 5;

    public function __construct(
        private readonly VehicleUseAvailabilityBlocker $availability,
        private readonly VehicleAvailabilityService $fleetAvailability,
        private readonly AgreementService $agreements,
        private readonly GenerateSequenceNumberService $sequences,
        private readonly TimezoneResolverInterface $timezones,
    ) {}

    public function create(array $data, int $tenantId, ?int $organizationUnitId, ?int $userId): RentalReservation
    {
        return DB::transaction(function () use ($data, $tenantId, $organizationUnitId, $userId): RentalReservation {
            $customer = Customer::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['customer_id']);
            $organizationUnitId ??= $customer->organization_unit_id;
            $currency = CurrencyModel::query()->where('is_active', true)->findOrFail((int) $data['currency_id']);
            $this->validateVehicleSelection($data, $tenantId, $organizationUnitId);
            $timezone = $this->timezones->resolve($tenantId, $organizationUnitId);
            $start = $this->bookingTime($data['requested_start_at'], 'requested_start_at', $timezone);
            $end = $this->bookingTime($data['requested_end_at'], 'requested_end_at', $timezone);
            $this->assertPeriod($start, $end);

            if (! empty($data['requested_vehicle_id'])) {
                $this->assertVehicleAvailable(
                    $tenantId,
                    (int) $data['requested_vehicle_id'],
                    OperationalTime::database($start),
                    OperationalTime::database($end),
                );
            }

            $reservationNumber = ! empty($data['reservation_number'])
                ? (string) $data['reservation_number']
                : $this->nextReservationNumber($tenantId, $start->setTimezone($timezone)->toDateString());

            $reservation = RentalReservation::query()->create([
                'tenant_id' => $tenantId,
                'organization_unit_id' => $organizationUnitId ?? $customer->organization_unit_id,
                'row_version' => 1,
                'reservation_number' => $reservationNumber,
                'customer_id' => $customer->id,
                'customer_name_snapshot' => $customer->name,
                'requested_vehicle_id' => ! empty($data['requested_vehicle_id']) ? (int) $data['requested_vehicle_id'] : null,
                'requested_vehicle_category_id' => ! empty($data['requested_vehicle_category_id']) ? (int) $data['requested_vehicle_category_id'] : null,
                'rental_mode' => $data['rental_mode'] instanceof DriverMode ? $data['rental_mode'] : DriverMode::from((string) $data['rental_mode']),
                'billing_cycle' => $data['billing_cycle'] instanceof RentalBasis ? $data['billing_cycle'] : RentalBasis::from((string) $data['billing_cycle']),
                'requested_start_at' => OperationalTime::database($start),
                'requested_end_at' => OperationalTime::database($end),
                'currency_id' => $currency->id,
                'currency_code_snapshot' => $currency->code,
                'estimated_amount' => (isset($data['estimated_amount']) && $data['estimated_amount'] !== '' && $data['estimated_amount'] !== null) ? (string) $data['estimated_amount'] : '0.000000',
                'estimated_deposit_amount' => (isset($data['estimated_deposit_amount']) && $data['estimated_deposit_amount'] !== '' && $data['estimated_deposit_amount'] !== null) ? (string) $data['estimated_deposit_amount'] : '0.000000',
                'status' => RentalReservationStatus::Draft,
                'source' => (isset($data['source']) && trim((string) $data['source']) !== '') ? trim((string) $data['source']) : null,
                'remarks' => (isset($data['remarks']) && trim((string) $data['remarks']) !== '') ? trim((string) $data['remarks']) : null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $this->recordHistory($reservation, null, RentalReservationStatus::Draft->value, $userId);

            return $reservation->load($this->relations());
        });
    }

    public function update(RentalReservation $reservation, array $data, int $expectedVersion, ?int $userId): RentalReservation
    {
        return DB::transaction(function () use ($reservation, $data, $expectedVersion, $userId): RentalReservation {
            $reservation = RentalReservation::query()->lockForUpdate()->findOrFail($reservation->getKey());
            $this->assertVersion($reservation, $expectedVersion);

            if (! in_array($reservation->status, [RentalReservationStatus::Draft, RentalReservationStatus::Pending], true)) {
                throw new InvalidArgumentException('Only draft or pending reservations can be edited.');
            }

            $merged = array_merge($reservation->toArray(), $data);
            $this->validateVehicleSelection($merged, (int) $reservation->tenant_id, $reservation->organization_unit_id);
            $timezone = $this->timezones->resolve($reservation->tenant_id, $reservation->organization_unit_id);
            $start = isset($data['requested_start_at'])
                ? $this->bookingTime($data['requested_start_at'], 'requested_start_at', $timezone)
                : CarbonImmutable::instance($reservation->requested_start_at);
            $end = isset($data['requested_end_at'])
                ? $this->bookingTime($data['requested_end_at'], 'requested_end_at', $timezone)
                : CarbonImmutable::instance($reservation->requested_end_at);
            $this->assertPeriod($start, $end);

            if (! empty($merged['requested_vehicle_id'])) {
                $this->assertVehicleAvailable(
                    (int) $reservation->tenant_id,
                    (int) $merged['requested_vehicle_id'],
                    OperationalTime::database($start),
                    OperationalTime::database($end),
                    excludeReservationId: (int) $reservation->getKey(),
                );
            }

            $customerId = $data['customer_id'] ?? $reservation->customer_id;
            $customerNameSnapshot = $reservation->customer_name_snapshot;
            if (isset($data['customer_id']) && (int) $data['customer_id'] !== (int) $reservation->customer_id) {
                $customer = Customer::query()->forTenant($reservation->tenant_id, $reservation->organization_unit_id)->findOrFail((int) $data['customer_id']);
                $customerNameSnapshot = $customer->name;
            }

            $currencyId = $data['currency_id'] ?? $reservation->currency_id;
            $currencyCodeSnapshot = $reservation->currency_code_snapshot;
            if (isset($data['currency_id']) && (int) $data['currency_id'] !== (int) $reservation->currency_id) {
                $currency = CurrencyModel::query()->where('is_active', true)->findOrFail((int) $data['currency_id']);
                $currencyCodeSnapshot = $currency->code;
            }

            $reservation->fill([
                'customer_id' => $customerId,
                'customer_name_snapshot' => $customerNameSnapshot,
                'requested_vehicle_id' => array_key_exists('requested_vehicle_id', $data)
                    ? (! empty($data['requested_vehicle_id']) ? (int) $data['requested_vehicle_id'] : null)
                    : $reservation->requested_vehicle_id,
                'requested_vehicle_category_id' => array_key_exists('requested_vehicle_category_id', $data)
                    ? (! empty($data['requested_vehicle_category_id']) ? (int) $data['requested_vehicle_category_id'] : null)
                    : $reservation->requested_vehicle_category_id,
                'rental_mode' => isset($data['rental_mode']) ? ($data['rental_mode'] instanceof DriverMode ? $data['rental_mode'] : DriverMode::from((string) $data['rental_mode'])) : $reservation->rental_mode,
                'billing_cycle' => isset($data['billing_cycle']) ? ($data['billing_cycle'] instanceof RentalBasis ? $data['billing_cycle'] : RentalBasis::from((string) $data['billing_cycle'])) : $reservation->billing_cycle,
                'requested_start_at' => OperationalTime::database($start),
                'requested_end_at' => OperationalTime::database($end),
                'currency_id' => $currencyId,
                'currency_code_snapshot' => $currencyCodeSnapshot,
                'estimated_amount' => array_key_exists('estimated_amount', $data)
                    ? ((isset($data['estimated_amount']) && $data['estimated_amount'] !== '' && $data['estimated_amount'] !== null) ? (string) $data['estimated_amount'] : '0.000000')
                    : $reservation->estimated_amount,
                'estimated_deposit_amount' => array_key_exists('estimated_deposit_amount', $data)
                    ? ((isset($data['estimated_deposit_amount']) && $data['estimated_deposit_amount'] !== '' && $data['estimated_deposit_amount'] !== null) ? (string) $data['estimated_deposit_amount'] : '0.000000')
                    : $reservation->estimated_deposit_amount,
                'source' => array_key_exists('source', $data)
                    ? ((isset($data['source']) && trim((string) $data['source']) !== '') ? trim((string) $data['source']) : null)
                    : $reservation->source,
                'remarks' => array_key_exists('remarks', $data)
                    ? ((isset($data['remarks']) && trim((string) $data['remarks']) !== '') ? trim((string) $data['remarks']) : null)
                    : $reservation->remarks,
                'row_version' => $expectedVersion + 1,
                'updated_by' => $userId,
            ]);
            $reservation->save();

            return $reservation->refresh()->load($this->relations());
        });
    }

    public function transition(
        RentalReservation $reservation,
        RentalReservationStatus $to,
        int $expectedVersion,
        ?int $userId = null,
        ?string $reason = null,
    ): RentalReservation {
        return DB::transaction(function () use ($reservation, $to, $expectedVersion, $userId, $reason): RentalReservation {
            if ($to === RentalReservationStatus::Confirmed && $reservation->status !== $to && $reservation->requested_vehicle_id !== null) {
                $this->fleetAvailability->assertAvailable(
                    $reservation->tenant_id,
                    $reservation->organization_unit_id,
                    $reservation->requested_vehicle_id,
                    OperationalTime::database(CarbonImmutable::instance($reservation->requested_start_at)),
                    OperationalTime::database(CarbonImmutable::instance($reservation->requested_end_at)),
                    $this->availability,
                );
            }
            $reservation = RentalReservation::query()->lockForUpdate()->findOrFail($reservation->getKey());
            $this->assertVersion($reservation, $expectedVersion);
            $from = $reservation->status;
            if ($from === $to) {
                return $reservation->load($this->relations());
            }

            if (! in_array($to->value, self::TRANSITIONS[$from->value] ?? [], true)) {
                throw new InvalidArgumentException("Invalid reservation transition from {$from->value} to {$to->value}.");
            }

            if ($to === RentalReservationStatus::Confirmed && $reservation->requested_vehicle_id !== null) {
                $this->assertVehicleAvailable(
                    (int) $reservation->tenant_id,
                    (int) $reservation->requested_vehicle_id,
                    OperationalTime::database(CarbonImmutable::instance($reservation->requested_start_at)),
                    OperationalTime::database(CarbonImmutable::instance($reservation->requested_end_at)),
                    excludeReservationId: (int) $reservation->getKey(),
                );
            }

            $reservation->status = $to;
            if ($to === RentalReservationStatus::Confirmed) {
                $reservation->confirmed_by = $userId;
                $reservation->confirmed_at = now();
            } elseif ($to === RentalReservationStatus::Cancelled) {
                $reservation->cancelled_by = $userId;
                $reservation->cancelled_at = now();
            }
            $reservation->row_version = $expectedVersion + 1;
            $reservation->updated_by = $userId;
            $reservation->save();

            $this->recordHistory($reservation, $from->value, $to->value, $userId, $reason);

            return $reservation->refresh()->load($this->relations());
        });
    }

    public function convertToAgreement(
        RentalReservation $reservation,
        array $agreementPayload,
        int $expectedVersion,
        AgreementContext $context,
    ): CustomerAgreement {
        return DB::transaction(function () use ($reservation, $agreementPayload, $expectedVersion, $context): CustomerAgreement {
            $reservation = RentalReservation::query()
                ->forContext($context->tenantId, $context->organizationUnitId)
                ->lockForUpdate()->findOrFail($reservation->getKey());
            $this->assertVersion($reservation, $expectedVersion);

            if ($reservation->status !== RentalReservationStatus::Confirmed) {
                throw new InvalidArgumentException('Only confirmed reservations can be converted to an agreement.');
            }

            $filteredPayload = array_filter($agreementPayload, fn ($v) => $v !== null && $v !== '');
            $defaultTerms = [
                'base_rate' => (string) $reservation->estimated_amount,
                'deposit_requirement' => (string) $reservation->estimated_deposit_amount,
                'included_km' => '0',
                'excess_km_rate' => '0',
                'normal_ot_rate' => '0',
                'night_out_rate' => '0',
            ];
            $mergedTerms = isset($agreementPayload['terms']) && is_array($agreementPayload['terms'])
                ? array_merge($defaultTerms, $agreementPayload['terms'])
                : $defaultTerms;

            $timezone = $this->timezones->resolve($context->tenantId, $context->organizationUnitId);
            $payload = array_merge([
                'party_id' => $reservation->customer_id,
                'currency_id' => $reservation->currency_id,
                'agreed_on' => $this->timezones->todayDateString($context->tenantId, $context->organizationUnitId),
                'starts_on' => $reservation->requested_start_at->copy()->setTimezone($timezone)->toDateString(),
                'ends_on' => $reservation->requested_end_at->copy()->setTimezone($timezone)->toDateString(),
                'basis' => $reservation->billing_cycle->value,
                'driver_mode' => $reservation->rental_mode->value,
                'terms' => $mergedTerms,
                'notes' => 'Converted from reservation '.$reservation->reservation_number,
            ], $filteredPayload);
            $payload['terms'] = $mergedTerms;

            $agreement = $this->agreements->create(AgreementKind::Customer, $context, $payload);

            $from = $reservation->status->value;
            $reservation->status = RentalReservationStatus::Converted;
            $reservation->converted_agreement_id = $agreement->getKey();
            $reservation->row_version = $expectedVersion + 1;
            $reservation->updated_by = $context->actorId;
            $reservation->save();

            $this->recordHistory($reservation, $from, RentalReservationStatus::Converted->value, $context->actorId, 'Converted to agreement '.$agreement->reference);

            return $agreement;
        });
    }

    public function paginate(int $tenantId, ?int $organizationUnitId, array $filters, int $perPage): LengthAwarePaginator
    {
        $query = RentalReservation::query()->forContext($tenantId, $organizationUnitId)->with($this->relations());

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(fn (Builder $scope) => $scope
                ->where('reservation_number', 'like', "%{$search}%")
                ->orWhere('customer_name_snapshot', 'like', "%{$search}%")
                ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', "%{$search}%"))
                ->orWhereHas('requestedVehicle', fn (Builder $v) => $v->matchingSearch($search)));
        }

        foreach (['status', 'customer_id', 'requested_vehicle_id', 'requested_vehicle_category_id'] as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $query->where($key, $filters[$key]);
            }
        }

        $timezone = $this->timezones->resolve($tenantId, $organizationUnitId);
        if (! empty($filters['date_from'])) {
            $start = CarbonImmutable::createFromFormat('!'.AgreementFields::DATE_FORMAT, $filters['date_from'], $timezone);
            $query->where('requested_start_at', '>=', OperationalTime::database($start));
        }
        if (! empty($filters['date_to'])) {
            $end = CarbonImmutable::createFromFormat('!'.AgreementFields::DATE_FORMAT, $filters['date_to'], $timezone)->addDay();
            $query->where('requested_start_at', '<', OperationalTime::database($end));
        }

        return $query->latest('requested_start_at')->latest('id')->paginate($perPage);
    }

    public function relations(): array
    {
        return ['customer', 'requestedVehicle.make', 'requestedVehicle.model', 'requestedVehicleCategory', 'currency', 'convertedAgreement'];
    }

    private function assertVehicleAvailable(int $tenantId, int $vehicleId, string $start, string $end, ?int $excludeReservationId = null): void
    {
        if ($this->availability->conflicts($tenantId, $vehicleId, $start, $end, null, $excludeReservationId)) {
            $hasReservationConflict = RentalReservation::query()
                ->forTenant($tenantId)
                ->where('requested_vehicle_id', $vehicleId)
                ->where('status', RentalReservationStatus::Confirmed->value)
                ->when($excludeReservationId !== null, fn (Builder $q) => $q->whereKeyNot($excludeReservationId))
                ->where(function (Builder $q) use ($start, $end): void {
                    $q->where('requested_end_at', '>', $start)
                        ->where('requested_start_at', '<', $end);
                })
                ->exists();

            if ($hasReservationConflict) {
                throw new InvalidArgumentException('The vehicle has a conflicting confirmed reservation.');
            }

            throw new InvalidArgumentException(VehicleUseAvailabilityBlocker::REASON);
        }
    }

    private function validateVehicleSelection(array $data, int $tenantId, ?int $organizationUnitId): void
    {
        if (! empty($data['requested_vehicle_id'])) {
            Vehicle::query()->forTenant($tenantId, $organizationUnitId)->findOrFail((int) $data['requested_vehicle_id']);
        }
        if (! empty($data['requested_vehicle_category_id'])) {
            VehicleCategory::query()->forTenant($tenantId)->findOrFail((int) $data['requested_vehicle_category_id']);
        }
    }

    private function bookingTime(string $value, string $field, string $timezone): CarbonImmutable
    {
        // Older clients send workspace wall time. Current clients send an explicit offset.
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?$/D', $value)) {
            $wallTime = str_replace(' ', 'T', $value);
            $format = strlen($wallTime) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
            $instant = CarbonImmutable::createFromFormat('!'.$format, $wallTime, $timezone);
            if ($instant !== null && $instant->format($format) === $wallTime) {
                foreach ([$instant->subDay()->offset, $instant->addDay()->offset] as $otherOffset) {
                    if ($otherOffset === $instant->offset) {
                        continue;
                    }
                    $otherInstant = $instant->addRealSeconds($instant->offset - $otherOffset);
                    if ($otherInstant->format($format) === $wallTime) {
                        throw ValidationException::withMessages([$field => ['This local time occurs twice. Include the timezone offset to choose the intended time.']]);
                    }
                }

                return $instant;
            }

            throw ValidationException::withMessages([$field => ['Enter a valid date and time in the workspace timezone.']]);
        }

        return OperationalTime::parse($value, $field);
    }

    private function assertPeriod(CarbonImmutable $start, CarbonImmutable $end): void
    {
        if ($end <= $start) {
            throw ValidationException::withMessages(['requested_end_at' => ['Reservation end must be after its start.']]);
        }
    }

    private function assertVersion(RentalReservation $reservation, int $expectedVersion): void
    {
        if ((int) $reservation->row_version !== $expectedVersion) {
            throw ValidationException::withMessages([
                'expected_version' => ['The rental reservation changed after it was loaded. Reload and review the latest version.'],
            ]);
        }
    }

    private function recordHistory(RentalReservation $reservation, ?string $from, string $to, ?int $userId, ?string $reason = null): void
    {
        RentalReservationHistory::query()->create([
            'tenant_id' => $reservation->tenant_id,
            'organization_unit_id' => $reservation->organization_unit_id,
            'reservation_id' => $reservation->getKey(),
            'from_status' => $from,
            'to_status' => $to,
            'reason' => $reason,
            'changed_by' => $userId,
            'changed_at' => now(),
        ]);
    }

    private function nextReservationNumber(int $tenantId, string $date): string
    {
        for ($attempt = 0; $attempt < self::MAX_GENERATION_ATTEMPTS; $attempt++) {
            $result = $this->sequences->execute([
                'tenant_id' => $tenantId,
                'organization_unit_id' => null,
                'document_type' => self::RESERVATION_DOCUMENT_TYPE,
                'period_type' => self::PERIOD_TYPE,
                'at_date' => $date,
                'prefix' => self::RESERVATION_PREFIX,
                'padding' => self::PADDING,
            ]);

            if ($result->isFailure()) {
                throw new RuntimeException($result->errorOrFail()->message);
            }

            $candidate = (string) $result->valueOrFail()['generated_number'];
            $exists = RentalReservation::query()
                ->where('tenant_id', $tenantId)
                ->where('reservation_number', $candidate)
                ->exists();

            if (! $exists) {
                return $candidate;
            }
        }

        throw new RuntimeException('Failed to allocate unique reservation number after 5 attempts.');
    }
}
