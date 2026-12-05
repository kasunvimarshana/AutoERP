/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { Link, MemoryRouter } from 'react-router-dom';
import RentalRunningChartReportPage from './RentalRunningChartReportPage';
import * as runningChartApi from './runningChartApi';
import * as agreementApi from './agreementApi';
import { AgreementKind } from './agreements';

vi.mock('./runningChartApi', async (importOriginal) => {
    const actual = await importOriginal<typeof runningChartApi>();
    return {
        ...actual,
        fetchRunningChartReport: vi.fn(),
    };
});

vi.mock('./agreementApi', async (importOriginal) => {
    const actual = await importOriginal<typeof agreementApi>();
    return {
        ...actual,
        searchCustomerAgreements: vi.fn(),
        searchOwnerAgreements: vi.fn(),
    };
});

const mockReportData: runningChartApi.RunningChartReportData = {
    header: {
        company_name: 'AT Tours & Transport (Pvt) Ltd',
        report_title: 'RUNNING CHART FOR LESSEE - Monthly Basis Vehicles',
        rental_mode: 'WITH DRIVER MONTHLY BASIS',
        client_name: 'Lanka Industrial Corp',
        duration: '01/11/2026 To 30/11/2026',
        start_date: '2026-11-01',
        end_date: '2026-11-30',
        page: 1,
        report_date: '03/11/2026',
        agreement_number: 'CA-TEST-001',
        agreement_id: 1,
        agreement_kind: AgreementKind.Customer,
        agreement_selection_label: 'CA-TEST-001 — Lanka Industrial Corp',
        agreement_vehicle_number: 'WP-CAB-1234',
    },
    rows: [
        {
            date: '01/11/2026',
            raw_date: '2026-11-01',
            start_odometer: '1000',
            finish_odometer: '1120',
            comparative_mileage: 120,
            cumulative_mileage: 120,
            on_time: '08:00 AM',
            off_time: '06:00 PM',
            ot_hours: '2.00',
            ot_type: 'N',
            night_out: '',
            pass: '',
            garage_km: '10.0',
            remarks: 'Site inspection trip',
            driver_name: 'K. Perera',
            is_active_day: true,
        },
    ],
    summary: {
        total_comparative_mileage: 120,
        final_cumulative_mileage: 120,
        total_normal_ot_hours: '2.00',
        total_double_ot_hours: '0.00',
        total_triple_ot_hours: '0.00',
        total_ot_hours: '2.00',
        total_night_out: 0,
        total_garage_km: 10,
        total_pass: '0.00',
        included_km: 100,
        excess_km: 20,
    },
    footer: {
        software_provider: 'Software Provided by : AutoERP Computer Systems',
    },
};

describe('RentalRunningChartReportPage', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        vi.mocked(runningChartApi.fetchRunningChartReport).mockResolvedValue(mockReportData);
        vi.mocked(agreementApi.searchCustomerAgreements).mockResolvedValue({
            data: [{ id: 1, name: 'CA-TEST-001 — Lanka Industrial Corp' }],
            links: { first: '', last: '', prev: null, next: null },
            meta: { current_page: 1, from: 1, to: 1, last_page: 1, per_page: 15, total: 1, path: '' },
        });
    });

    it('renders report parameters form and loads matrix sheet when agreement_id is provided', async () => {
        render(
            <MemoryRouter initialEntries={['/vehicle-rental/running-chart/report?agreement_id=1']}>
                <RentalRunningChartReportPage />
            </MemoryRouter>
        );

        expect(screen.getByText('Running Chart report (31-day matrix sheet)')).toBeInTheDocument();

        await waitFor(() => {
            expect(runningChartApi.fetchRunningChartReport).toHaveBeenCalledWith({
                agreement_id: 1,
                start_date: expect.any(String),
                end_date: expect.any(String),
                sheet_mode: 'lessee',
            }, expect.any(AbortSignal));
            expect(screen.getByText('RUNNING CHART FOR LESSEE - Monthly Basis Vehicles')).toBeInTheDocument();
            expect(screen.getByText('Lanka Industrial Corp')).toBeInTheDocument();
            expect(screen.getByText('WP-CAB-1234')).toBeInTheDocument();
            expect(screen.getByRole('combobox', { name: 'Customer Agreement' })).toHaveValue('CA-TEST-001 — Lanka Industrial Corp');
            expect(screen.getByText('Print Sheet')).toBeInTheDocument();
            expect(screen.getByText('Download PDF')).toBeInTheDocument();
            expect(screen.getByText('Excess Distance')).toBeInTheDocument();
            expect(screen.getByText((content, element) => {
                return element?.textContent === '20 km';
            })).toBeInTheDocument();
            expect(screen.getByRole('button', { name: 'Generate Sheet' })).toBeInTheDocument();
        });
    });

    it('generates report on manual form submission with LookupSelect', async () => {
        render(
            <MemoryRouter initialEntries={['/vehicle-rental/running-chart/report']}>
                <RentalRunningChartReportPage />
            </MemoryRouter>
        );

        const agreementCombobox = screen.getByRole('combobox', { name: 'Customer Agreement' });
        fireEvent.change(agreementCombobox, { target: { value: 'CA-TEST' } });
        fireEvent.click(await screen.findByRole('option', { name: 'CA-TEST-001 — Lanka Industrial Corp' }));

        fireEvent.click(screen.getByRole('button', { name: 'Generate Sheet' }));

        await waitFor(() => {
            expect(runningChartApi.fetchRunningChartReport).toHaveBeenCalledWith({
                agreement_id: 1,
                agreement_kind: 'customer',
                start_date: expect.any(String),
                end_date: expect.any(String),
                sheet_mode: 'lessee',
            }, expect.any(AbortSignal));
            expect(screen.getByText('Lanka Industrial Corp')).toBeInTheDocument();
        });
    });

    it('loads a different assignment when navigating within the report route', async () => {
        const route = '/vehicle-rental/running-chart/report';
        const dates = 'start_date=2026-11-01&end_date=2026-11-30';
        vi.mocked(runningChartApi.fetchRunningChartReport).mockResolvedValueOnce(mockReportData).mockResolvedValueOnce({
            ...mockReportData,
            header: {
                ...mockReportData.header,
                agreement_id: 0,
                agreement_kind: null,
                vehicle_use_id: 42,
                agreement_vehicle_number: 'WP-NEW-0042',
            },
        });

        render(<MemoryRouter initialEntries={[`${route}?agreement_id=1&${dates}`]}>
            <Link to={`${route}?vehicle_use_id=42&${dates}`}>Open another assignment</Link>
            <RentalRunningChartReportPage />
        </MemoryRouter>);

        await screen.findByText('Lanka Industrial Corp');
        fireEvent.click(screen.getByRole('link', { name: 'Open another assignment' }));
        await waitFor(() => expect(runningChartApi.fetchRunningChartReport).toHaveBeenLastCalledWith({
            vehicle_use_id: 42, start_date: '2026-11-01', end_date: '2026-11-30', sheet_mode: 'lessee',
        }, expect.any(AbortSignal)));
        expect(await screen.findAllByText('WP-NEW-0042')).toHaveLength(2);
        expect(screen.queryByRole('combobox', { name: 'Customer Agreement' })).not.toBeInTheDocument();
    });

    it('supports owner sheet mode with lessee details', async () => {
        const mockOwnerReport: runningChartApi.RunningChartReportData = {
            ...mockReportData,
            header: {
                ...mockReportData.header,
                is_owner_sheet: true,
                agreement_kind: AgreementKind.Owner,
                agreement_selection_label: 'OA-TEST-001 — Manohara Kudahetty',
                report_title: "RUNNING CHART FOR VEHICLE OWNER - Monthly Basis Vehicles - With Lessee's Detail",
                owner_name: 'Manohara Kudahetty',
                lessor_id: 'SUP-001 - Manohara Kudahetty',
            },
            rows: [
                {
                    ...mockReportData.rows[0],
                    lessee: 'Unilever Sri Lanka Ltd',
                    pass: '1900.00',
                },
            ],
            summary: {
                ...mockReportData.summary,
                total_pass: '1900.00',
            },
        };

        vi.mocked(runningChartApi.fetchRunningChartReport).mockResolvedValueOnce(mockOwnerReport);

        render(
            <MemoryRouter initialEntries={['/vehicle-rental/running-chart/report?agreement_id=1&agreement_kind=owner']}>
                <RentalRunningChartReportPage />
            </MemoryRouter>
        );

        await waitFor(() => {
            expect(runningChartApi.fetchRunningChartReport).toHaveBeenCalledWith({
                agreement_id: 1,
                agreement_kind: 'owner',
                start_date: expect.any(String),
                end_date: expect.any(String),
                sheet_mode: 'owner',
            }, expect.any(AbortSignal));
            expect(screen.getByText("RUNNING CHART FOR VEHICLE OWNER - Monthly Basis Vehicles - With Lessee's Detail")).toBeInTheDocument();
            expect(screen.getByRole('combobox', { name: 'Sheet Type' })).toHaveValue('owner');
            expect(screen.getByRole('combobox', { name: 'Owner Agreement' })).toHaveValue('OA-TEST-001 — Manohara Kudahetty');
            expect(screen.getByText('Manohara Kudahetty')).toBeInTheDocument();
            expect(screen.getByText('Unilever Sri Lanka Ltd')).toBeInTheDocument();
            expect(screen.getAllByText('1900.00').length).toBeGreaterThanOrEqual(1);
            expect(screen.getByText('Owner / Authorized Signature')).toBeInTheDocument();
        });
    });
});
