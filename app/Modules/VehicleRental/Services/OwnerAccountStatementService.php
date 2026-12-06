<?php

declare(strict_types=1);

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Services\DecimalMath;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Enums\InvoiceStatus;
use Modules\Invoice\Enums\InvoiceType;
use Modules\Tenant\Models\TenantModel;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\OwnerReportType;

final class OwnerAccountStatementService
{
    public function __construct(
        private readonly RentalReportDocuments $documents,
        private readonly RentalCalendar $calendar,
        private readonly DecimalMath $math,
    ) {}

    public function generate(AgreementContext $context, array $params, OwnerReportType $type): array
    {
        $start = $params['start_date'];
        $end = $params['end_date'];
        $supplierId = isset($params['supplier_id']) ? (int) $params['supplier_id'] : null;
        $agreementId = isset($params['owner_agreement_id']) ? (int) $params['owner_agreement_id'] : null;
        $vehicleId = isset($params['vehicle_id']) ? (int) $params['vehicle_id'] : null;
        $byVehicle = $type === OwnerReportType::VehicleStatement;
        $query = $this->documents->posted($context, includeReversed: true)
            ->where('direction', InvoiceDirection::Inbound)
            ->where('invoice_date', '<', CarbonImmutable::parse($end)->addDay()->toDateString())
            ->when($supplierId !== null, fn (Builder $bills) => $bills->where('party_id', $supplierId));

        $groups = $documents = $payments = $allocations = $lines = $adjustments = $issues = [];
        foreach ($this->documents->rows($context, $query, settlementPeriod: [null, $end], withStatementEvidence: true) as $bill) {
            $vehicle = $bill['vehicle'];
            $agreement = $bill['agreement'];
            if (($agreementId !== null && ($agreement['id'] ?? null) !== $agreementId)
                || ($vehicleId !== null && ($vehicle['id'] ?? null) !== $vehicleId)) {
                continue;
            }

            $date = $bill['posting_date'] ?? $bill['invoice_date'];
            $key = implode('|', [$bill['party_id'], $bill['currency_code'], $byVehicle ? ($vehicle['id'] ?? 'unresolved') : 'all']);
            $ownerCode = $bill['party_code'];
            $ownerName = $bill['party_name'];
            $identity = [
                'owner_name' => $ownerName,
                'owner_code' => $ownerCode,
                'owner_label' => $ownerCode && $ownerCode !== $ownerName ? $ownerCode.' - '.$ownerName : $ownerName,
                'currency_code' => $bill['currency_code'],
                'precision' => $bill['precision'],
            ];
            $billIdentity = $identity + [
                'vehicle_number' => $vehicle['registration_number'] ?? null,
                'agreement_reference' => $agreement['reference'] ?? null,
                'invoice_number' => $bill['invoice_number'],
            ];
            $groups[$key] ??= $identity + [
                'vehicle_number' => ($byVehicle || $vehicleId !== null) ? ($vehicle['registration_number'] ?? 'Vehicle unresolved') : null,
                'opening' => '0',
                'bills' => '0',
                'credits' => '0',
                'reversals' => '0',
                'settlements' => '0',
                'opening_complete' => true,
                'closing_complete' => true,
                'has_activity' => false,
            ];
            $group = &$groups[$key];
            $amount = $bill['document_total'];
            $field = $bill['invoice_type'] === InvoiceType::Credit->value ? 'credits' : 'bills';
            if ($date <= $end) {
                $this->addMovement($group, $field, $amount, $date, $start);
            }
            if ($date >= $start && $date <= $end) {
                $documents[] = $billIdentity + [
                    'date' => $date, 'invoice_date' => $bill['invoice_date'],
                    'activity' => $bill['document_title'], 'amount' => $amount,
                    'supply_period' => implode(' to ', array_filter([$bill['period_start'], $bill['period_end']])),
                ];
                foreach ($bill['statement_lines'] as $line) {
                    $lines[] = $billIdentity + $line;
                }
                foreach ($bill['statement_adjustments'] as $adjustment) {
                    $adjustments[] = $billIdentity + $adjustment;
                }
            }

            if ($date <= $end && $bill['status'] === InvoiceStatus::Reversed->value && ! $this->math->isZero($amount)) {
                $reversalDate = $bill['reversal_date'];
                if ($reversalDate === null || $reversalDate < $date) {
                    $this->flag($group, $issues, $billIdentity, $date, $start, 'Invoice reversal date is missing or precedes the posting date');
                } elseif ($reversalDate <= $end) {
                    $reversalAmount = $this->math->sub('0', $amount);
                    $this->addMovement($group, 'reversals', $reversalAmount, $reversalDate, $start);
                    if ($reversalDate >= $start) {
                        $documents[] = $billIdentity + [
                            'date' => $reversalDate, 'invoice_date' => $bill['invoice_date'],
                            'activity' => 'Document reversal', 'amount' => $reversalAmount,
                        ];
                    }
                }
            }

            foreach ($bill['settlements'] as $settlement) {
                $settlementDate = $settlement['date'];
                if ($settlementDate === null || $settlementDate < $bill['invoice_date']) {
                    $this->flag($group, $issues, $billIdentity, $settlement['allocation_date'], $start, 'Settlement '.$settlement['reference'].' has an unverified business date');

                    continue;
                }
                $movement = $this->math->sub('0', $settlement['amount']);
                $this->addMovement($group, 'settlements', $movement, $settlementDate, $start);
                if ($settlementDate < $start) {
                    continue;
                }

                $paymentKey = implode('|', [$key, $settlement['payment_id'], $settlementDate, $settlement['activity']]);
                $payments[$paymentKey] ??= $identity + [
                    'date' => $settlementDate,
                    'payment_date' => $settlement['payment_date'],
                    'reference' => $settlement['reference'],
                    'activity' => $settlement['activity'],
                    'tender' => $settlement['tender'],
                    'vehicle_number' => $group['vehicle_number'],
                    'amount' => '0',
                ];
                $payments[$paymentKey]['amount'] = $this->math->add($payments[$paymentKey]['amount'], $movement);
                $allocations[] = $billIdentity + array_replace($settlement, ['amount' => $movement]);
            }
            unset($group);
        }

        $balances = [];
        foreach ($groups as $group) {
            $closing = $this->math->sum([$group['opening'], $group['bills'], $group['credits'], $group['reversals'], $group['settlements']]);
            if ($group['closing_complete'] && ! $group['has_activity'] && $this->math->isZero($closing)) {
                continue;
            }
            $group['opening'] = $group['opening_complete'] ? $group['opening'] : null;
            $balances[] = $group + [
                'closing' => $group['closing_complete'] ? $closing : null,
                'status' => match (true) {
                    ! $group['closing_complete'] => 'Needs reconciliation',
                    $this->math->isPositive($closing) => 'Payable',
                    $this->math->isNegative($closing) => 'Net credit',
                    default => 'Settled',
                },
            ];
        }

        return [
            'header' => [
                'company_name' => TenantModel::query()->find($context->tenantId)?->name ?? config('app.name', 'AutoERP'),
                'report_title' => $byVehicle ? 'Owner Statement of Accounts by Vehicle' : 'Owner Statement of Accounts',
                'report_type' => $type->value,
                'duration' => $start.' to '.$end,
                'start_date' => $start,
                'end_date' => $end,
                'report_date' => $this->calendar->today($context)->toDateString(),
            ],
            'balances' => collect($balances)->sortBy(['owner_name', 'vehicle_number', 'currency_code'])->values()->all(),
            'statement_documents' => collect($documents)->sortBy(['owner_name', 'date', 'invoice_number', 'activity'])->values()->all(),
            'statement_payments' => collect($payments)->sortBy(['owner_name', 'date', 'reference', 'activity', 'vehicle_number'])->values()->all(),
            'statement_allocations' => collect($allocations)->sortBy(['owner_name', 'date', 'reference', 'activity', 'invoice_number'])->values()->all(),
            'statement_lines' => collect($lines)->sortBy(['owner_name', 'invoice_number'])->values()->all(),
            'statement_adjustments' => collect($adjustments)->sortBy(['owner_name', 'invoice_number'])->values()->all(),
            'statement_issues' => collect($issues)->sortBy(['owner_name', 'invoice_number', 'issue'])->values()->all(),
        ];
    }

    private function addMovement(array &$group, string $field, string $amount, string $date, string $start): void
    {
        $column = $date < $start ? 'opening' : $field;
        $group[$column] = $this->math->add($group[$column], $amount);
        $group['has_activity'] = $group['has_activity'] || $date >= $start;
    }

    private function flag(array &$group, array &$issues, array $identity, string $date, string $start, string $message): void
    {
        $group['closing_complete'] = false;
        $group['opening_complete'] = $group['opening_complete'] && $date >= $start;
        $issues[] = $identity + ['issue' => $message];
    }
}
