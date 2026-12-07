/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { MemoryRouter } from 'react-router-dom';
import RentalReportsPage from './RentalReportsPage';

const auth = vi.hoisted(() => ({
    roles: ['super admin'], permissions: [] as string[], permissionsLoaded: true,
    enabledModules: ['vehicle-rental', 'reporting', 'payment'], enabledModulesLoaded: true,
}));
vi.mock('@/modules/auth/AuthProvider', () => ({ useAuth: () => auth }));

describe('RentalReportsPage', () => {
    it('renders report categories and all specialized report links', () => {
        render(
            <MemoryRouter>
                <RentalReportsPage />
            </MemoryRouter>
        );

        expect(screen.getByText('Vehicle Rental Reports & Business Intelligence')).toBeInTheDocument();
        expect(screen.getByText('Running Chart Landscape A4 Matrix Sheet')).toBeInTheDocument();
        expect(screen.getByText('Open Running Chart Sheet')).toBeInTheDocument();

        // 1. Fleet Operations & Compliance Reports
        expect(screen.getByText('Fleet Operations & Compliance Reports')).toBeInTheDocument();
        expect(screen.getByText('Fleet Utilization & Status Report')).toBeInTheDocument();
        expect(screen.getByText('Vehicle Revenue Licence Expiry Report')).toBeInTheDocument();
        expect(screen.getByText('Vehicle Availability Query')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Vehicle Dispatch Schedule/ })).toHaveAttribute('href', '/vehicle-rental/reports/work/dispatch-schedule');
        expect(screen.getByRole('link', { name: /Open Vehicle Returns/ })).toBeInTheDocument();

        // 2. Commercial Revenue & Receivables
        expect(screen.getByText('Commercial Revenue & Receivables')).toBeInTheDocument();
        expect(screen.getByText('Rental Revenue & Commercial Billing Summary')).toBeInTheDocument();
        expect(screen.getByText("Lessee's Outstanding Age Analysis")).toBeInTheDocument();
        expect(screen.getByText('Customer Agreements & Base Rent Billing')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Security Deposits Held/ })).toBeInTheDocument();

        // 3. Supplier Payables & Financial Performance
        expect(screen.getByText('Supplier Payables & Financial Performance')).toBeInTheDocument();
        expect(screen.getByText('Vehicle Owner Disbursement & Payables Ledger')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Rental Owner Payment Vouchers/ })).toHaveAttribute('href', '/reports/vehicle-rental.owner-vouchers');
        expect(screen.getByText('Rental Document Reconciliation')).toBeInTheDocument();
        expect(screen.getByText('Fleet Vehicle Profitability & Unit Economics')).toBeInTheDocument();
        expect(screen.getByText('Rental Incident & Damage Risk Report')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Vehicle Lease Installments/ })).toHaveAttribute('href', '/reports/vehicle-rental.lease-installments');
    });

    it('keeps reports usable for a reports-only role and hides links it cannot open', () => {
        auth.roles = [];
        auth.permissions = ['vehicle-rental.reports.view'];

        render(<MemoryRouter><RentalReportsPage /></MemoryRouter>);

        expect(screen.getByRole('link', { name: /Rental Revenue/ })).toHaveAttribute('href', '/vehicle-rental/reports/rental-revenue');
        expect(screen.queryByRole('link', { name: /Open Running Chart Sheet/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Rental Incident & Damage Risk Report/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Vehicle Availability Query/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Customer Agreements & Base Rent Billing/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Rental Owner Payment Vouchers/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Vehicle Dispatch Schedule/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Security Deposits Held/ })).not.toBeInTheDocument();
    });
});
