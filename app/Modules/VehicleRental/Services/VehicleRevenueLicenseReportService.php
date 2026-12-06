<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvimarshana@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use Modules\Tenant\Models\TenantModel;
use Modules\Vehicle\Enums\VehicleDocumentStatus;
use Modules\Vehicle\Enums\VehicleDocumentType;
use Modules\Vehicle\Models\Vehicle;
use Modules\Vehicle\Models\VehicleDocument;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\RentalFleetOwnership;
use Modules\VehicleRental\Enums\RevenueLicenceEvidence;
use Modules\VehicleRental\Enums\RevenueLicenceExpiryStatus;
use Modules\VehicleRental\Models\OwnerAgreement;

final class VehicleRevenueLicenseReportService
{
    private const DEFAULT_WARNING_DAYS = 30;

    private const PAGE_SIZE = 50;

    public function __construct(
        private readonly RentalCalendar $calendar,
        private readonly RentalAuthorization $authorization,
        private readonly RentalFleetCoverage $coverage,
    ) {}

    /** @param array<string, mixed> $params Validated report filters. */
    public function generate(AgreementContext $context, array $params, bool $export = false, VehicleDocumentType $documentType = VehicleDocumentType::RevenueLicense): array
    {
        $this->authorization->assertReport($context);

        $now = $this->calendar->now($context);
        $recordedAt = OperationalTime::database($now);
        $today = $now->startOfDay();
        $date = $today->toDateString();
        $start = $params['start_date'] ?? null;
        $end = $params['end_date'] ?? null;
        $warningDays = (int) ($params['warning_days'] ?? self::DEFAULT_WARNING_DAYS);
        $status = RevenueLicenceExpiryStatus::tryFrom($params['status'] ?? 'all');
        $evidence = isset($params['evidence']) ? RevenueLicenceEvidence::from($params['evidence']) : null;
        $ownership = isset($params['ownership_type']) ? RentalFleetOwnership::from($params['ownership_type']) : null;
        $vehicleStatus = $params['vehicle_status'] ?? null;
        $vehicleId = isset($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;
        $search = trim($params['search'] ?? '');
        $insurance = $documentType === VehicleDocumentType::Insurance;
        $documentLabel = $insurance ? 'insurance policy' : 'licence';

        $vehicles = Vehicle::query()->forTenant($context->tenantId, $context->organizationUnitId)
            ->select(['id', 'vehicle_number', 'registration_number', 'status', 'metadata'])
            ->when($vehicleStatus !== null, fn (Builder $query) => $query->where('status', $vehicleStatus))
            ->when($vehicleId !== null, fn (Builder $query) => $query->whereKey($vehicleId))
            ->with(['ownerships' => fn (HasMany $owners) => $owners
                ->select(['id', 'vehicle_id', 'owner_name_snapshot'])
                ->where(fn (Builder $scope) => $scope->whereNull('organization_unit_id')
                    ->orWhere('organization_unit_id', $context->organizationUnitId))
                ->where('started_at', '<=', $recordedAt)
                ->where(fn (Builder $scope) => $scope->whereNull('ended_at')->orWhere('ended_at', '>', $recordedAt))
                ->orderBy('owner_name_snapshot')->orderBy('id'),
                'documents' => fn (HasMany $documents) => $documents
                    ->select(['id', 'vehicle_id', 'document_number', 'issued_date', 'expiry_date', 'status'])
                    ->where('document_type', $documentType)
                    ->where(fn (Builder $scope) => $scope->whereNull('organization_unit_id')
                        ->orWhere('organization_unit_id', $context->organizationUnitId))
                    ->orderByDesc('expiry_date')->orderByDesc('issued_date')->orderByDesc('id')]);

        $selectedVehicleLabel = null;
        $rows = [];
        foreach ($vehicles->lazyById(200)->chunk(200) as $chunk) {
            $ids = $chunk->pluck('id');
            $company = $this->coverage->company($context->tenantId, $now, $now->addSecond())
                ->whereIn('vehicle_id', $ids)->pluck('vehicle_id')->flip();
            $agreements = $this->coverage->leases($context->tenantId, $context->organizationUnitId, $date, $date)
                ->whereIn('vehicle_id', $ids)
                ->select(['id', 'vehicle_id', 'reference', 'party_name_snapshot'])
                ->latest('starts_on')->latest('id')->get()->unique('vehicle_id')->keyBy('vehicle_id');

            foreach ($chunk as $vehicle) {
                /** @var Vehicle $vehicle */
                $owner = $agreements->get($vehicle->id);
                $supply = match (true) {
                    $owner !== null => RentalFleetOwnership::OwnerLeased,
                    $company->has($vehicle->id) => RentalFleetOwnership::Company,
                    default => RentalFleetOwnership::Unverified,
                };
                if ($vehicleId !== null) {
                    $selectedVehicleLabel = $vehicle->registration_number ?: $vehicle->vehicle_number;
                }
                if ($ownership !== null && $supply !== $ownership) {
                    continue;
                }

                $licence = $this->selectDocument($vehicle, $date, includeLegacyLicence: ! $insurance);
                $expiry = $licence['expiry'];
                if (($evidence !== null && $licence['evidence'] !== $evidence)
                    || ($start !== null && ($expiry === null || $expiry < $start))
                    || ($end !== null && ($expiry === null || $expiry > $end))) {
                    continue;
                }
                $row = $this->row($vehicle, $owner, $supply, $licence, $today, $warningDays, $documentLabel);
                if (($status !== null && $row['status'] !== $status->value)
                    || ($search !== '' && ! $this->matchesSearch($row, $search))) {
                    continue;
                }
                $rows[] = $row;
            }
        }

        $priority = array_flip(array_column(RevenueLicenceExpiryStatus::cases(), 'value'));
        usort($rows, static fn (array $a, array $b): int => [$priority[$a['status']], $a['raw_expire_date'], $a['vehicle_no'], $a['vehicle_id']]
            <=> [$priority[$b['status']], $b['raw_expire_date'], $b['vehicle_no'], $b['vehicle_id']]);

        $count = count($rows);
        $counts = array_count_values(array_column($rows, 'status'));
        $page = min((int) ($params['page'] ?? 1), max(1, (int) ceil($count / self::PAGE_SIZE)));
        $period = match (true) {
            $start !== null && $end !== null => "Expiry from {$start} through {$end}",
            $start !== null => "Expiry from {$start}",
            $end !== null => "Expiry through {$end}",
            default => 'Any expiry date',
        };
        $filterSummary = array_values(array_filter([
            $period,
            $status === null ? null : 'Status '.$status->label(),
            $evidence === null ? null : 'Evidence '.$evidence->label($documentLabel),
            $ownership === null ? null : 'Ownership '.$ownership->label(),
            $vehicleStatus === null ? null : 'Vehicle status '.Str::headline($vehicleStatus),
            $search === '' ? null : 'Search '.$search,
            $vehicleId === null ? null : 'Vehicle '.($selectedVehicleLabel ?? 'outside results'),
        ]));

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP'),
                'system_title' => 'INTEGRATED RENT A CAR SYSTEM',
                'report_title' => $insurance ? 'Vehicle Insurance Expiry Report' : 'Vehicle Revenue Licence Expiry Report',
                'document_number_label' => $insurance ? 'Policy number' : 'Licence number',
                'expired_label' => $insurance ? 'Expired policies' : 'Expired licences',
                'period_description' => $period,
                'filter_summary' => $filterSummary,
                'start_date' => $start,
                'end_date' => $end,
                'as_of_date' => $date,
                'warning_days' => $warningDays,
                'generated_at' => $now->toIso8601String(),
            ],
            'summary' => [
                'total_vehicles' => $count,
                'expired_count' => $counts[RevenueLicenceExpiryStatus::Expired->value] ?? 0,
                'expiring_soon_count' => $counts[RevenueLicenceExpiryStatus::ExpiringSoon->value] ?? 0,
                'missing_count' => $counts[RevenueLicenceExpiryStatus::Missing->value] ?? 0,
                'active_count' => $counts[RevenueLicenceExpiryStatus::Active->value] ?? 0,
            ],
            'pagination' => $export ? null : ['page' => $page, 'per_page' => self::PAGE_SIZE, 'total' => $count],
            'data' => $export ? $rows : array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
        ];
    }

    /**
     * @return array{document: ?VehicleDocument, issue: ?string, expiry: ?string, recorded_expiry: ?string, evidence: RevenueLicenceEvidence}
     */
    private function selectDocument(Vehicle $vehicle, string $today, bool $includeLegacyLicence): array
    {
        $expired = $incomplete = $inactive = null;
        foreach ($vehicle->documents as $document) {
            $record = $this->documentFacts($document, $today);
            if ($record['evidence'] === RevenueLicenceEvidence::Document) {
                if ($document->status === VehicleDocumentStatus::Active && $record['expiry'] >= $today) {
                    return $record;
                }
                $expired ??= $record;
            } elseif (in_array($record['evidence'], [RevenueLicenceEvidence::MissingExpiry, RevenueLicenceEvidence::InvalidDates], true)) {
                if ($incomplete === null || $record['issue'] > $incomplete['issue']) {
                    $incomplete = $record;
                }
            } else {
                $inactive ??= $record;
            }
        }

        if ($incomplete !== null && ($expired === null
            || ($incomplete['document']->status === VehicleDocumentStatus::Active
                && $expired['issue'] !== null && $incomplete['issue'] > $expired['issue']))) {
            return $incomplete;
        }
        if ($expired !== null || $inactive !== null) {
            return $expired ?? $inactive;
        }

        $legacy = $includeLegacyLicence ? ($vehicle->metadata['revenue_license_expiry'] ?? null) : null;
        $expiry = $this->civilDate($legacy);
        $evidence = match (true) {
            $expiry !== null => RevenueLicenceEvidence::Legacy,
            $legacy === null || $legacy === '' => RevenueLicenceEvidence::NoRecord,
            default => RevenueLicenceEvidence::InvalidDates,
        };

        return ['document' => null, 'issue' => null, 'expiry' => $expiry, 'recorded_expiry' => $expiry, 'evidence' => $evidence];
    }

    /**
     * @return array{document: VehicleDocument, issue: ?string, expiry: ?string, recorded_expiry: ?string, evidence: RevenueLicenceEvidence}
     */
    private function documentFacts(VehicleDocument $document, string $today): array
    {
        $rawIssue = $document->getRawOriginal('issued_date');
        $rawExpiry = $document->getRawOriginal('expiry_date');
        $issue = $this->civilDate($rawIssue, stored: true);
        $expiry = $this->civilDate($rawExpiry, stored: true);
        $evidence = match (true) {
            in_array($document->status, [VehicleDocumentStatus::Pending, VehicleDocumentStatus::Revoked], true) => RevenueLicenceEvidence::Inactive,
            ($rawIssue !== null && $issue === null) || ($rawExpiry !== null && $expiry === null)
                || ($issue !== null && $expiry !== null && $expiry < $issue) => RevenueLicenceEvidence::InvalidDates,
            $issue !== null && $issue > $today => RevenueLicenceEvidence::FutureIssue,
            $expiry === null => RevenueLicenceEvidence::MissingExpiry,
            default => RevenueLicenceEvidence::Document,
        };

        return [
            'document' => $document,
            'issue' => $issue,
            'expiry' => $evidence === RevenueLicenceEvidence::Document ? $expiry : null,
            'recorded_expiry' => $expiry,
            'evidence' => $evidence,
        ];
    }

    private function civilDate(mixed $value, bool $stored = false): ?string
    {
        // SQLite may store a date-cast field with a midnight suffix.
        if ($stored && is_string($value) && str_ends_with($value, ' 00:00:00')) {
            $value = substr($value, 0, -9);
        }

        return is_string($value) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : null;
    }

    private function row(Vehicle $vehicle, ?OwnerAgreement $owner, RentalFleetOwnership $ownership, array $licence, CarbonImmutable $today, int $warningDays, string $documentLabel): array
    {
        $document = $licence['document'];
        $expiry = $licence['expiry'];
        $expiresOn = $expiry === null ? null : CarbonImmutable::parse($expiry, $today->timezone);
        $days = $expiresOn === null ? null : (int) $today->diffInDays($expiresOn, false);
        $status = match (true) {
            $days === null => RevenueLicenceExpiryStatus::Missing,
            $days < 0 || $document?->status === VehicleDocumentStatus::Expired => RevenueLicenceExpiryStatus::Expired,
            $days <= $warningDays => RevenueLicenceExpiryStatus::ExpiringSoon,
            default => RevenueLicenceExpiryStatus::Active,
        };
        if ($status === RevenueLicenceExpiryStatus::Expired && $days >= 0) {
            $days = null;
        }
        $daysLabel = match ($days) {
            null => '—',
            0 => 'Today',
            -1 => '1 day ago',
            1 => '1 day',
            default => $days < 0 ? abs($days).' days ago' : $days.' days',
        };

        return [
            'vehicle_id' => $vehicle->id,
            'vehicle_no' => $vehicle->registration_number ?: $vehicle->vehicle_number,
            'fleet_number' => $vehicle->vehicle_number,
            'vehicle_status' => Str::headline($vehicle->status->value),
            'owner_name' => $owner?->party_name_snapshot ?? '',
            'owner_agreement' => $owner?->reference,
            'ownership_records' => $vehicle->ownerships->pluck('owner_name_snapshot')->filter()->unique()->values()->all(),
            'ownership_type' => $ownership->label(),
            'document_number' => $document?->document_number ?: '-',
            'issued_date' => $licence['issue'],
            'expire_date' => $expiresOn?->format('d/m/Y') ?? 'N/A',
            'raw_expire_date' => $expiry,
            'recorded_expire_date' => $licence['recorded_expiry'],
            'days_remaining' => $days,
            'days_remaining_label' => $daysLabel,
            'status' => $status->value,
            'status_label' => $status->label(),
            'document_status' => $document === null ? null : ucfirst($document->status->value),
            'evidence' => $licence['evidence']->value,
            'evidence_label' => $licence['evidence']->label($documentLabel),
        ];
    }

    private function matchesSearch(array $row, string $search): bool
    {
        foreach ([$row['vehicle_no'], $row['fleet_number'], $row['document_number'], $row['owner_name'], $row['owner_agreement'], ...$row['ownership_records']] as $value) {
            if ($value !== null && mb_stripos($value, $search) !== false) {
                return true;
            }
        }

        $registration = Vehicle::normalizeRegistrationSearch($search);

        return $registration !== '' && str_contains(Vehicle::normalizeRegistrationSearch($row['vehicle_no']), $registration);
    }
}
