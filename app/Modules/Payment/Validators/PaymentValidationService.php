<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Validators;

use Illuminate\Container\Attributes\Tag;
use InvalidArgumentException;
use Modules\Core\Services\DecimalMath;
use Modules\Customer\Models\Customer;
use Modules\Invoice\DTOs\BalanceResultData;
use Modules\Payment\Constants\PaymentPostingMetadata;
use Modules\Payment\Contracts\PaymentAllocationPolicyInterface;
use Modules\Payment\DTOs\CreatePaymentData;
use Modules\Payment\DTOs\PaymentAllocationData;
use Modules\Payment\DTOs\PaymentLineData;
use Modules\Payment\Enums\PaymentCardBrand;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentMethodType;
use Modules\Payment\Enums\PaymentPostingRole;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Enums\PaymentType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentMethod;
use Modules\Payment\Services\PaymentMethodService;
use Modules\Payment\Services\PaymentRefundPolicyService;
use Modules\ReferenceData\Models\CurrencyModel;
use Modules\Supplier\Models\Supplier;
use Modules\Tenant\Models\TenantModel;

final class PaymentValidationService
{
    public function __construct(
        private readonly DecimalMath $math,
        private readonly PaymentMethodService $paymentMethods,
        private readonly PaymentRefundPolicyService $refundPolicy,
        #[Tag(PaymentAllocationPolicyInterface::TAG)]
        private readonly iterable $allocationPolicies = [],
    ) {}

    public function validateForCreation(CreatePaymentData $data): void
    {
        if ($data->tenantId < 1) {
            throw new InvalidArgumentException('Payment tenant is required.');
        }
        if ($data->organizationUnitId !== null && $data->organizationUnitId < 1) {
            throw new InvalidArgumentException('Payment organization unit must be a positive id.');
        }
        if (trim($data->paymentDate) === '') {
            throw new InvalidArgumentException('Payment date is required.');
        }

        $this->validateTypeDirectionParty($data);
        $this->validateSemanticPostingContract($data);
        $this->validateCurrency($data->tenantId, $data->currencyId, $data->exchangeRate);

        if ($data->lines === []) {
            throw new InvalidArgumentException('Payment requires at least one payment line.');
        }

        foreach ($data->lines as $line) {
            if (! $line instanceof PaymentLineData) {
                throw new InvalidArgumentException('Payment lines must be PaymentLineData instances.');
            }

            $this->assertPositive($line->amount, 'Payment line amount');
            $this->assertNonNegative($line->clearedAmount, 'Payment line cleared amount');
            $method = $this->resolvePaymentMethod($line->paymentMethodId);
            $this->validatePaymentMethod(
                $method,
                $data->tenantId,
                $data->organizationUnitId,
                $data->direction,
                $line->referenceNumber ?? $data->referenceNumber,
                $this->hasInstrumentDetails($line),
            );
            $this->validateTenderDetails($line, $method, $data->direction);
        }

        foreach ($data->allocations as $allocation) {
            if (! $allocation instanceof PaymentAllocationData) {
                throw new InvalidArgumentException('Payment allocations must be PaymentAllocationData instances.');
            }
            $this->assertPositive($allocation->allocatedAmount, 'Payment allocation amount');
        }
    }

    public function validateInvoiceAllocation(Payment $payment, BalanceResultData $invoiceBalance, PaymentAllocationData $allocation): void
    {
        if ((int) $payment->tenant_id !== $invoiceBalance->tenantId) {
            throw new InvalidArgumentException('Payment invoice tenant must match payment tenant.');
        }
        if ($payment->organization_unit_id !== $invoiceBalance->organizationUnitId) {
            throw new InvalidArgumentException('Payment invoice organization unit must match payment organization unit.');
        }
        if ($payment->party_type !== $invoiceBalance->partyType || (int) $payment->party_id !== (int) $invoiceBalance->partyId) {
            throw new InvalidArgumentException('Payment invoice party must match payment party.');
        }
        $paymentCurrencyId = $payment->currency_id === null ? null : (int) $payment->currency_id;
        if ($paymentCurrencyId !== $invoiceBalance->currencyId) {
            throw new InvalidArgumentException('Payment invoice currency must match payment currency exactly.');
        }

        $this->assertPositive($allocation->allocatedAmount, 'Payment allocation amount');
        foreach ($this->allocationPolicies as $policy) {
            $policy->assertCanAllocate($payment, $invoiceBalance->sourceId);
        }
    }

    public function validatePaymentMethod(
        ?PaymentMethod $method,
        int $tenantId,
        ?int $organizationUnitId,
        PaymentDirection|string $direction,
        ?string $referenceNumber,
        bool $hasInstrumentDetails,
    ): void {
        $this->paymentMethods->assertUsable(
            $method,
            $direction,
            $referenceNumber,
            $tenantId,
            $organizationUnitId,
            $hasInstrumentDetails,
        );
    }

    public function assertPositive(string $amount, string $label): void
    {
        if ($this->math->isNegative($amount) || $this->math->isZero($amount)) {
            throw new InvalidArgumentException($label.' must be greater than zero.');
        }
    }

    public function assertNonNegative(string $amount, string $label): void
    {
        if ($this->math->isNegative($amount)) {
            throw new InvalidArgumentException($label.' cannot be negative.');
        }
    }

    private function validateTypeDirectionParty(CreatePaymentData $data): void
    {
        $expectedDirection = match ($data->paymentType) {
            PaymentType::CustomerReceipt, PaymentType::ServiceReceipt, PaymentType::RentalReceipt => PaymentDirection::Inbound,
            PaymentType::SupplierPayment => PaymentDirection::Outbound,
            PaymentType::Refund, PaymentType::Advance, PaymentType::Manual => $data->direction,
        };
        if ($data->direction !== $expectedDirection) {
            throw new InvalidArgumentException('Payment type is not valid for the selected direction.');
        }

        $expectedParty = match ($data->paymentType) {
            PaymentType::CustomerReceipt, PaymentType::ServiceReceipt, PaymentType::RentalReceipt => 'customer',
            PaymentType::SupplierPayment => 'supplier',
            default => $data->partyType,
        };
        if ($expectedParty !== null && $data->partyType !== $expectedParty) {
            throw new InvalidArgumentException('Payment party type is not valid for the selected payment type.');
        }
        if ($data->partyType !== null || $data->partyId !== null) {
            if ($data->partyType === null || $data->partyId === null) {
                throw new InvalidArgumentException('Payment party type and party id must be provided together.');
            }
            $this->validateParty($data->partyType, $data->partyId, $data->tenantId, $data->organizationUnitId);
        }
    }

    private function validateSemanticPostingContract(CreatePaymentData $data): void
    {
        if (PaymentSourceType::tryFrom((string) $data->sourceType)?->isRentalDeposit() === true
            && ($data->paymentType !== PaymentType::Advance || $data->direction !== PaymentDirection::Inbound
                || $data->partyType !== 'customer' || $data->sourceId === null || $data->sourceId < 1 || $data->allocations !== [])) {
            throw new InvalidArgumentException('Rental deposits require an inbound customer advance, a source identity and no initial allocations.');
        }
        if ($data->paymentType === PaymentType::Advance) {
            $isCustomerAdvance = $data->direction === PaymentDirection::Inbound && $data->partyType === 'customer';
            $isSupplierAdvance = $data->direction === PaymentDirection::Outbound && $data->partyType === 'supplier';
            if (! $isCustomerAdvance && ! $isSupplierAdvance) {
                throw new InvalidArgumentException('Advance payment requires an inbound customer or outbound supplier party.');
            }
        }

        if ($data->paymentType === PaymentType::Refund) {
            if ($data->allocations !== []) {
                throw new InvalidArgumentException('Refund payment cannot allocate an invoice directly.');
            }
            if ($data->sourceType === PaymentSourceType::SaleReturn->value) {
                if ($data->originalPaymentId !== null || $data->sourceId === null
                    || $data->direction !== PaymentDirection::Outbound || $data->partyType !== 'customer') {
                    throw new InvalidArgumentException('Sale return refund requires an outbound customer payment linked to a return.');
                }
            } elseif ($data->sourceType === PaymentSourceType::PaymentRefund->value && $data->originalPaymentId !== null) {
                $this->refundPolicy->originalForCreation($data);
            } else {
                throw new InvalidArgumentException('Refund payment requires a supported refund source.');
            }
        } elseif ($data->originalPaymentId !== null) {
            throw new InvalidArgumentException('Only refund payments can reference an original payment.');
        }

        if ($data->paymentType === PaymentType::Manual) {
            $metadata = is_array($data->metadata) ? $data->metadata : [];
            $profileCode = trim((string) ($metadata[PaymentPostingMetadata::PROFILE_CODE] ?? ''));
            $counterpartyRole = PaymentPostingRole::tryFrom(
                trim((string) ($metadata[PaymentPostingMetadata::COUNTERPARTY_ROLE] ?? '')),
            );
            if ($profileCode === '' || ! $counterpartyRole instanceof PaymentPostingRole) {
                throw new InvalidArgumentException(
                    'Manual payment requires posting_profile_code and a supported counterparty_profile_key in metadata.',
                );
            }
        }
    }

    private function validateParty(string $partyType, int $partyId, int $tenantId, ?int $organizationUnitId): void
    {
        $model = match ($partyType) {
            'customer' => Customer::query()->find($partyId),
            'supplier' => Supplier::query()->find($partyId),
            default => throw new InvalidArgumentException('Unsupported payment party type.'),
        };

        if ($model === null || (int) $model->tenant_id !== $tenantId) {
            throw new InvalidArgumentException('Payment party was not found in the active tenant.');
        }
        if ($model->organization_unit_id !== null && (int) $model->organization_unit_id !== (int) $organizationUnitId) {
            throw new InvalidArgumentException('Payment party organization unit must match payment organization unit.');
        }
    }

    private function validateCurrency(int $tenantId, ?int $currencyId, string $exchangeRate): void
    {
        if ($this->math->isNegative($exchangeRate) || $this->math->isZero($exchangeRate)) {
            throw new InvalidArgumentException('Payment exchange rate must be greater than zero.');
        }

        $tenant = TenantModel::query()->findOrFail($tenantId);
        $baseCurrencyId = $tenant->base_currency_id === null ? null : (int) $tenant->base_currency_id;
        if ($currencyId === null) {
            if ($this->math->compare($exchangeRate, '1.000000') !== 0) {
                throw new InvalidArgumentException('A payment without an explicit currency must use an exchange rate of 1.000000.');
            }

            return;
        }

        $currency = CurrencyModel::query()->find($currencyId);
        if (! $currency instanceof CurrencyModel || ! (bool) $currency->is_active) {
            throw new InvalidArgumentException('Payment currency must be active.');
        }
        if ($baseCurrencyId !== null && $currencyId === $baseCurrencyId && $this->math->compare($exchangeRate, '1.000000') !== 0) {
            throw new InvalidArgumentException('Tenant base currency payments must use an exchange rate of 1.000000.');
        }
    }

    private function resolvePaymentMethod(?int $paymentMethodId): ?PaymentMethod
    {
        if ($paymentMethodId === null) {
            return null;
        }

        $method = PaymentMethod::query()->find($paymentMethodId);
        if (! $method instanceof PaymentMethod) {
            throw new InvalidArgumentException('Payment method was not found.');
        }

        return $method;
    }

    private function validateTenderDetails(PaymentLineData $line, ?PaymentMethod $method, PaymentDirection $direction): void
    {
        $metadata = $line->metadata ?? [];
        $methodType = $method?->method_type;
        $methodType = $methodType instanceof PaymentMethodType
            ? $methodType
            : PaymentMethodType::tryFrom((string) $methodType);

        if ($methodType === PaymentMethodType::Cheque && $line->instrumentDirection !== null) {
            $expected = $direction === PaymentDirection::Outbound ? 'issued' : 'received';
            if ($line->instrumentDirection !== $expected) {
                throw new InvalidArgumentException('Cheque instrument direction must match the payment direction.');
            }
        }

        if (array_key_exists('cash_received_amount', $metadata)) {
            if ($methodType !== PaymentMethodType::Cash || $direction !== PaymentDirection::Inbound) {
                throw new InvalidArgumentException('Cash received is only valid for an inbound cash payment method.');
            }
            if (! is_string($metadata['cash_received_amount'])
                || $this->math->compare($metadata['cash_received_amount'], $line->amount) < 0) {
                throw new InvalidArgumentException('Cash received must cover the applied cash amount.');
            }
        }

        if (array_key_exists('card_brand', $metadata)) {
            if ($methodType !== PaymentMethodType::Card
                || ! is_string($metadata['card_brand'])
                || PaymentCardBrand::tryFrom($metadata['card_brand']) === null) {
                throw new InvalidArgumentException('A valid card brand requires a card payment method.');
            }
        }
    }

    private function hasInstrumentDetails(PaymentLineData $line): bool
    {
        return trim((string) $line->instrumentNumber) !== ''
            || trim((string) $line->externalBankName) !== ''
            || trim((string) $line->externalBankBranch) !== ''
            || trim((string) $line->instrumentDate) !== '';
    }
}
