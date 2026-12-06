/**
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { parseEnabledTenantModules, TENANT_MODULE_CODE } from '@/app/access/tenantModules';
import { hasPermission, type AccessSubject } from '@/modules/auth/accessControl';
import { paymentPermissions } from '@/modules/payment/paymentPermissions';
import { agreementPermissions } from '../agreements';
import { BILLING_PERMISSION } from '../baseRentBillingApi';
import { EXPENSE_PERMISSION } from '../rentalExpenseApi';
import { RESERVATION_PERMISSION } from '../reservationApi';
import { USE_PERMISSION } from '../vehicleUse';

interface WorkReport {
    title: string;
    description: string;
    dateLabel: string;
    permissions: string[];
    billing?: boolean;
    payment?: boolean;
}

export const rentalWorkReports = {
    'reservation-pipeline': {
        title: 'Reservation Pipeline',
        description: 'Review pending and confirmed reservations by requested pickup date.',
        dateLabel: 'Requested pickup', permissions: [RESERVATION_PERMISSION.view],
    },
    'dispatch-schedule': {
        title: 'Vehicle Dispatch Schedule',
        description: 'See upcoming and overdue handovers.',
        dateLabel: 'Planned handover', permissions: [USE_PERMISSION.view],
    },
    'return-schedule': {
        title: 'Open Vehicle Returns',
        description: 'See scheduled, overdue, and undated returns for vehicles still in custody.',
        dateLabel: 'Planned return', permissions: [USE_PERMISSION.view],
    },
    'customer-renewals': {
        title: 'Customer Agreement Renewals',
        description: 'Find expiring customer agreements and check whether a successor is recorded.',
        dateLabel: 'Agreement end date', permissions: [agreementPermissions.customer.view],
    },
    'owner-renewals': {
        title: 'Owner Agreement Renewals',
        description: 'Find expiring vehicle supply agreements and check whether a successor is recorded.',
        dateLabel: 'Agreement end date', permissions: [agreementPermissions.owner.view],
    },
    'customer-billing-cycles': {
        title: 'Customer Billing Cycle Register',
        description: 'Track unfinished cycles, attached charts, and linked customer invoices.',
        dateLabel: 'Service period', permissions: [agreementPermissions.customer.view, BILLING_PERMISSION.customer], billing: true,
    },
    'owner-billing-cycles': {
        title: 'Owner Billing Cycle Register',
        description: 'Track unfinished owner cycles, attached charts, and linked bills.',
        dateLabel: 'Service period', permissions: [agreementPermissions.owner.view, BILLING_PERMISSION.owner], billing: true,
    },
    'security-deposits': {
        title: 'Security Deposits Held',
        description: 'Review posted deposits with funds still unapplied, including on closed agreements.',
        dateLabel: 'Receipt date', permissions: [agreementPermissions.customer.view], payment: true,
    },
    'expense-recoveries': {
        title: 'Expense Recoveries and Owner Deductions',
        description: 'Track confirmed recoveries and deductions through their linked billing documents.',
        dateLabel: 'Expense date', permissions: [EXPENSE_PERMISSION.view],
    },
} satisfies Record<string, WorkReport>;

export function workReportCard(key: keyof typeof rentalWorkReports) {
    return { ...rentalWorkReports[key], to: `/vehicle-rental/reports/work/${key}`, workReport: rentalWorkReports[key] };
}

export function canViewWorkReport(
    auth: AccessSubject & { enabledModules: string[] | null; enabledModulesLoaded: boolean },
    report: WorkReport,
): boolean {
    return report.permissions.some(permission => hasPermission(auth, permission))
        && (!report.payment || (hasPermission(auth, paymentPermissions.view)
            && auth.enabledModulesLoaded
            && parseEnabledTenantModules(auth.enabledModules)?.has(TENANT_MODULE_CODE.PAYMENT) === true));
}
