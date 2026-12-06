<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Enums;

enum PaymentSourceType: string
{
    case RentalDepositRequirement = 'rental_deposit_requirement';
    case RentalAgreementDeposit = 'vehicle_rental_customer_agreement_deposit';
    case RentalCustomerPayment = 'vehicle_rental_customer_payment';
    case RentalOwnerPayment = 'vehicle_rental_owner_payment';
    case RentalAgreementAdvance = 'vehicle_rental_agreement_advance';
    case PaymentRefund = 'payment_refund';
    case PaymentRefundFx = 'payment_refund_fx';
    case PaymentAllocation = 'payment_allocation';
    case SaleReturn = 'sale_return';
    case PaymentAllocationFx = 'payment_allocation_fx';

    public function isRentalDeposit(): bool
    {
        return in_array($this, self::rentalDeposits(), true);
    }

    /** @return list<self> */
    public static function rentalDeposits(): array
    {
        return [self::RentalDepositRequirement, self::RentalAgreementDeposit];
    }
}
