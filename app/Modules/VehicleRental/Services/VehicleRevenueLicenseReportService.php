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
use Illuminate\Database\Eloquent\Builder;
use Modules\Tenant\Models\TenantModel;
use Modules\Vehicle\Enums\VehicleDocumentStatus;
use Modules\Vehicle\Enums\VehicleDocumentType;
use Modules\Vehicle\Models\Vehicle;
use Modules\Vehicle\Models\VehicleDocument;
use Modules\VehicleRental\Data\AgreementContext;

final class VehicleRevenueLicenseReportService
{
    public function __construct(
        private readonly RentalCalendar $calendar,
        private readonly RentalAuthorization $authorization,
        private readonly RentalFleetCoverage $coverage,
    ) {}

    /**
     * @param  array{start_date?: ?string, end_date?: ?string, status?: ?string, vehicle_id?: ?int}  $params
     * @return array<string, mixed>
     */
    public function generate(AgreementContext $context, array $params): array
    {
        $this->authorization->assertReport($context);

        $startDate = ! empty($params['start_date']) ? (string) $params['start_date'] : null;
        $endDate = ! empty($params['end_date']) ? (string) $params['end_date'] : null;
        $statusFilter = (string) ($params['status'] ?? 'all');
        $selectedVehicleId = ! empty($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;

        $today = $this->calendar->today($context);

        $from = $startDate === null ? null : CarbonImmutable::parse($startDate, $today->timezone);
        $through = $endDate === null ? null : CarbonImmutable::parse($endDate, $today->timezone);

        // Query fleet vehicles with documents
        $vehicles = Vehicle::query()
            ->forTenant($context->tenantId, $context->organizationUnitId)
            ->when($selectedVehicleId !== null, fn (Builder $q) => $q->where('id', $selectedVehicleId))
            ->with(['documents' => function ($docQuery) use ($today) {
                $docQuery->where('document_type', VehicleDocumentType::RevenueLicense->value)
                    ->whereIn('status', [VehicleDocumentStatus::Active, VehicleDocumentStatus::Expired])
                    ->whereNotNull('expiry_date')
                    ->where(fn (Builder $q) => $q->whereNull('issued_date')->orWhere('issued_date', '<=', $today->toDateString()))
                    ->orderByDesc('expiry_date')->orderByDesc('issued_date')->orderByDesc('id');
            }])
            ->withExists(['documents as has_revenue_license_documents' => fn (Builder $q) => $q->where('document_type', VehicleDocumentType::RevenueLicense)])
            ->orderBy('vehicle_number')
            ->get();

        $now = $this->calendar->now($context);
        $company = $this->coverage->company($context->tenantId, $now, $now->addSecond())
            ->whereIn('vehicle_id', $vehicles->modelKeys())->pluck('vehicle_id')->flip();
        $ownerAgreements = $this->coverage->leases($context->tenantId, $context->organizationUnitId, $today->toDateString(), $today->toDateString())
            ->whereIn('vehicle_id', $vehicles->modelKeys())->latest('starts_on')->latest('id')->get()
            ->unique('vehicle_id')->keyBy('vehicle_id');

        $rows = [];

        foreach ($vehicles as $vehicle) {
            $regNumber = $vehicle->registration_number ?? $vehicle->vehicle_number;
            $ownerAgreement = $ownerAgreements->get($vehicle->id);
            $ownerName = $ownerAgreement?->party_name_snapshot ?? '';
            $ownershipType = $ownerAgreement !== null ? 'Owner Leased' : ($company->has($vehicle->id) ? 'Company Owned' : 'Supply unverified');

            $doc = $vehicle->documents->first(fn (VehicleDocument $document): bool => $document->status === VehicleDocumentStatus::Active
                && $document->expiry_date->toDateString() >= $today->toDateString()) ?? $vehicle->documents->first();
            $expiryDate = $doc?->expiry_date?->toDateString();
            if ($expiryDate === null && $doc === null && ! $vehicle->has_revenue_license_documents) {
                $legacy = $vehicle->metadata['revenue_license_expiry'] ?? null;
                if (is_string($legacy) && preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $legacy, $parts)
                    && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                    $expiryDate = $legacy;
                }
            }
            $expiryDate = $expiryDate === null ? null : CarbonImmutable::parse($expiryDate, $today->timezone);

            if (($from !== null && ($expiryDate === null || $expiryDate < $from))
                || ($through !== null && ($expiryDate === null || $expiryDate > $through))) {
                continue;
            }

            if ($expiryDate === null) {
                $status = 'missing';
                $statusLabel = $vehicle->has_revenue_license_documents ? 'No eligible licence on file' : 'Missing licence';
                $daysRemaining = null;
            } elseif ($expiryDate->lt($today) || $doc?->status === VehicleDocumentStatus::Expired) {
                $status = 'expired';
                $statusLabel = 'Expired';
                $daysRemaining = $expiryDate < $today ? (int) $today->diffInDays($expiryDate, false) : null;
            } elseif ($today->diffInDays($expiryDate) <= 30) {
                $status = 'expiring_soon';
                $statusLabel = 'Expiring Soon';
                $daysRemaining = (int) $today->diffInDays($expiryDate);
            } else {
                $status = 'active';
                $statusLabel = 'Valid';
                $daysRemaining = (int) $today->diffInDays($expiryDate);
            }

            if ($statusFilter !== 'all' && $statusFilter !== $status) {
                continue;
            }

            $rows[] = [
                'vehicle_id' => $vehicle->id,
                'vehicle_no' => $regNumber,
                'owner_name' => $ownerName,
                'ownership_type' => $ownershipType,
                'expire_date' => $expiryDate?->format('d/m/Y') ?? 'N/A',
                'raw_expire_date' => $expiryDate?->toDateString(),
                'days_remaining' => $daysRemaining,
                'document_number' => $doc?->document_number ?? '-',
                'status' => $status,
                'status_label' => $statusLabel,
            ];
        }

        $counts = array_count_values(array_column($rows, 'status'));
        $periodDescription = match (true) {
            $startDate !== null && $endDate !== null => "Expiry from {$startDate} through {$endDate}",
            $startDate !== null => "Expiry from {$startDate}",
            $endDate !== null => "Expiry through {$endDate}",
            default => 'As of '.$today->format('d/m/Y'),
        };

        $tenantName = TenantModel::query()->find($context->tenantId)?->name ?? (config('app.name') ?: 'AutoERP');

        return [
            'header' => [
                'company_name' => $tenantName,
                'system_title' => 'INTEGRATED RENT A CAR SYSTEM',
                'report_title' => 'Vehicle Revenue Licence Expire Report',
                'period_description' => $periodDescription,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'generated_at' => now()->toIso8601String(),
            ],
            'summary' => [
                'total_vehicles' => count($rows),
                'expired_count' => $counts['expired'] ?? 0,
                'expiring_soon_count' => $counts['expiring_soon'] ?? 0,
                'missing_count' => $counts['missing'] ?? 0,
                'active_count' => $counts['active'] ?? 0,
            ],
            'data' => $rows,
        ];
    }
}
