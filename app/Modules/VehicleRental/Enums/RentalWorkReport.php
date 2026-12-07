<?php

/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

declare(strict_types=1);

namespace Modules\VehicleRental\Enums;

enum RentalWorkReport: string
{
    case Reservations = 'reservation-pipeline';
    case Dispatch = 'dispatch-schedule';
    case Returns = 'return-schedule';
    case CustomerRenewals = 'customer-renewals';
    case OwnerRenewals = 'owner-renewals';
    case CustomerBilling = 'customer-billing-cycles';
    case OwnerBilling = 'owner-billing-cycles';
    case Deposits = 'security-deposits';
    case ExpenseRecoveries = 'expense-recoveries';

    public function title(): string
    {
        return match ($this) {
            self::Reservations => 'Reservation Pipeline',
            self::Dispatch => 'Vehicle Dispatch Schedule',
            self::Returns => 'Open Vehicle Returns',
            self::CustomerRenewals => 'Customer Agreement Renewals',
            self::OwnerRenewals => 'Owner Agreement Renewals',
            self::CustomerBilling => 'Customer Billing Cycle Register',
            self::OwnerBilling => 'Owner Billing Cycle Register',
            self::Deposits => 'Security Deposits Held',
            self::ExpenseRecoveries => 'Expense Recoveries and Owner Deductions',
        };
    }
}
