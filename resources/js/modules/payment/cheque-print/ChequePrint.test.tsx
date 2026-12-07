/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ChequePreviewCanvas } from './ChequePreviewCanvas';
import ChequePrintPreviewPage from './ChequePrintPreviewPage';
import ChequeTemplateFormPage from './ChequeTemplateFormPage';
import ChequeTemplateListPage from './ChequeTemplateListPage';
import { ApiError } from '@/shared/api/apiError';
import type { ChequeLayout, ChequePrintPayment, ChequeTemplate } from './chequePrintTypes';

const api = vi.hoisted(() => ({
    listChequeTemplates: vi.fn(),
    listChequePrintTemplates: vi.fn(),
    previewCheque: vi.fn(),
    previewChequeTemplate: vi.fn(),
    updateChequeTemplate: vi.fn(),
    markChequePrinted: vi.fn(),
    listChequePrintLogs: vi.fn(),
    deleteChequeTemplate: vi.fn(),
    getChequeTemplate: vi.fn(),
    createChequeTemplate: vi.fn(),
    exportReportBlob: vi.fn(),
}));

vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({
        user: { id: 1, name: 'Admin', role: 'super admin' },
        roles: ['super admin'],
        permissions: ['cheques.print', 'cheques.preview', 'cheque-templates.update', 'cheque-templates.delete'],
        permissionsLoaded: true,
    }),
}));

vi.mock('./chequePrintApi', async (importOriginal) => {
    const actual = await importOriginal<typeof import('./chequePrintApi')>();
    return {
        ...actual,
        listChequeTemplates: api.listChequeTemplates,
        listChequePrintTemplates: api.listChequePrintTemplates,
        previewCheque: api.previewCheque,
        previewChequeTemplate: api.previewChequeTemplate,
        updateChequeTemplate: api.updateChequeTemplate,
        markChequePrinted: api.markChequePrinted,
        listChequePrintLogs: api.listChequePrintLogs,
        deleteChequeTemplate: api.deleteChequeTemplate,
        getChequeTemplate: api.getChequeTemplate,
        createChequeTemplate: api.createChequeTemplate,
        getChequeExportUrl: vi.fn((paymentId, lineId, format) => `/api/v1/payments/${paymentId}/lines/${lineId}/cheque-print/export/${format}`),
    };
});

vi.mock('@/shared/utils/reportExport', () => ({ exportReportBlob: api.exportReportBlob }));

function mockTemplate(): ChequeTemplate {
    return {
        id: 10,
        row_version: 3,
        tenant_id: 1,
        template_name: 'Commercial Bank Voucher',
        bank_name: 'Commercial Bank',
        page_width_mm: '210',
        page_height_mm: '99',
        date_x_mm: '155',
        date_y_mm: '12',
        payee_x_mm: '25',
        payee_y_mm: '34',
        amount_x_mm: '160',
        amount_y_mm: '45',
        amount_words_x_mm: '25',
        amount_words_y_mm: '55',
        cheque_number_x_mm: '15',
        cheque_number_y_mm: '12',
        font_size: '12',
        font_family: 'Arial',
        is_default: true,
        is_active: true,
        can_delete: false,
        metadata: {
            date_format: 'd/m/Y',
            date_letter_spacing: 2,
            crossing_type: 'ac_payee',
            crossing_x_mm: 15,
            crossing_y_mm: 10,
            bearer_strike_through: true,
            bearer_x_mm: 155,
            bearer_y_mm: 36,
            amount_prefix: '**',
            amount_suffix: '**',
            currency_code: 'LKR',
            memo_x_mm: 25,
            memo_y_mm: 75,
        },
    };
}

function mockPayment(): ChequePrintPayment {
    return {
        id: 50,
        payment_number: 'PAY-5050',
        payment_method: 'cheque',
        payee_name: 'Ceylon Auto Supplies',
        amount: '45000.00',
        formatted_amount: '**45,000.00**',
        amount_in_words: 'Forty Five Thousand Rupees Only',
        amount_words_line_1: 'Forty Five Thousand',
        amount_words_line_2: 'Rupees Only',
        cheque_number: '009821',
        cheque_date: '2026-11-27',
        formatted_cheque_date: '27/11/2026',
        date_digits: ['2', '7', '1', '1', '2', '0', '2', '6'],
        currency_code: 'LKR',
        crossing_type: 'ac_payee',
        crossing_text: 'A/C PAYEE ONLY',
        show_bearer_strike: true,
        memo_text: 'Payment for invoice INV-1002',
        status: 'approved',
    };
}

function mockLayout(payee = 'Ceylon Auto Supplies'): ChequeLayout {
    return {
        font: 'DejaVu Sans', width: 210, height: 99, clearing_band: 16, errors: [],
        fields: [
            { key: 'payee', label: 'Payee', text: payee, x: 27, y: 33, width: 50, height: 5, size: 12, bold: true, kind: 'text' },
            { key: 'amount', label: 'Amount in figures', text: '**45,000.00**', x: 160, y: 45, width: 30, height: 5, size: 12, bold: true, kind: 'text' },
            { key: 'crossing', label: 'Crossing', text: 'A/C PAYEE ONLY', x: 0, y: 1, width: 34, height: 17, size: 8, bold: true, kind: 'crossing' },
        ],
    };
}

describe('ChequePrint Component Suite', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        api.listChequePrintLogs.mockResolvedValue({ data: [] });
        api.exportReportBlob.mockResolvedValue(undefined);
    });

    it('renders server positions and supports keyboard field selection and zoom', async () => {
        const user = userEvent.setup();
        const onSelect = vi.fn();
        render(<ChequePreviewCanvas layout={mockLayout()} label="Cheque sample" activeField="payee" onSelectField={onSelect} />);
        const field = screen.getByRole('button', { name: 'Edit Payee' });
        expect(field).toHaveTextContent('Ceylon Auto Supplies');
        expect(field.style.left).toBe('27mm');
        expect(field.style.top).toBe('33mm');
        expect(screen.getByText('**45,000.00**')).toBeInTheDocument();
        expect(screen.getByText('A/C PAYEE ONLY')).toBeInTheDocument();
        field.focus();
        await user.keyboard('{Enter}');
        expect(onSelect).toHaveBeenCalledWith('payee');
        await user.click(screen.getByRole('checkbox', { name: '10 mm grid' }));
        expect(screen.getByRole('checkbox', { name: '10 mm grid' })).toBeChecked();
        await user.click(screen.getByRole('button', { name: '100% zoom' }));
        expect(screen.getByRole('region', { name: 'Cheque sample' })).toHaveAttribute('tabindex', '0');
    });

    describe('ChequeTemplateFormPage', () => {
        it('updates the draft, focuses fields and calibrates only the downloaded version', async () => {
            const user = userEvent.setup();
            const template = mockTemplate();
            api.getChequeTemplate.mockResolvedValue(template);
            api.previewChequeTemplate.mockResolvedValue(mockLayout());
            api.updateChequeTemplate.mockResolvedValue({ ...template, row_version: 4, is_calibrated: true });
            render(<MemoryRouter initialEntries={['/payments/cheque-templates/10/edit']}>
                <Routes><Route path="/payments/cheque-templates/:id/edit" element={<ChequeTemplateFormPage />} /></Routes>
            </MemoryRouter>);

            await user.click(await screen.findByRole('button', { name: 'Edit Payee' }));
            const payee = screen.getByRole('textbox', { name: 'Payee X (mm)' });
            expect(payee).toHaveFocus();
            fireEvent.change(payee, { target: { value: '0' } });
            expect(screen.getByRole('button', { name: 'Download calibration PDF' })).toBeDisabled();
            await waitFor(() => expect(api.previewChequeTemplate).toHaveBeenLastCalledWith(expect.objectContaining({ payee_x_mm: '0' }), expect.any(AbortSignal)));

            await user.click(screen.getByRole('button', { name: 'Save changes' }));
            await waitFor(() => expect(api.updateChequeTemplate).toHaveBeenCalledWith(10, expect.objectContaining({ payee_x_mm: '0', expected_version: 3 })));
            const download = screen.getByRole('button', { name: 'Download calibration PDF' });
            await waitFor(() => expect(download).toBeEnabled());
            await user.click(download);
            expect(api.exportReportBlob).toHaveBeenCalledWith(expect.objectContaining({ format: 'pdf', params: { expected_version: 4 } }));
            await user.click(screen.getByRole('checkbox', { name: /I verified this saved layout/ }));
            await user.click(screen.getByRole('button', { name: 'Confirm calibration' }));
            await waitFor(() => expect(api.updateChequeTemplate).toHaveBeenLastCalledWith(10, { expected_version: 4, confirm_calibration: true }));
        });

        it('shows a recoverable source-load error without offering to create a blank copy', async () => {
            api.getChequeTemplate.mockRejectedValueOnce(new ApiError('Template unavailable.', 404));
            render(<MemoryRouter initialEntries={['/payments/cheque-templates/create?copy=10']}><ChequeTemplateFormPage /></MemoryRouter>);
            expect(await screen.findByText('Template unavailable.')).toBeInTheDocument();
            expect(screen.queryByRole('button', { name: 'Create template' })).not.toBeInTheDocument();
            expect(screen.getByRole('button', { name: 'Retry' })).toBeEnabled();
        });
    });

    describe('ChequeTemplateListPage', () => {
        it('displays templates and shows locked status for default templates', async () => {
            api.listChequeTemplates.mockResolvedValue({
                data: [
                    mockTemplate(),
                    {
                        ...mockTemplate(),
                        id: 11,
                        template_name: 'Hatton National Bank Cheque',
                        bank_name: 'Hatton National Bank',
                        is_default: false,
                        can_delete: true,
                    },
                ],
            });

            render(
                <MemoryRouter>
                    <ChequeTemplateListPage />
                </MemoryRouter>,
            );

            await waitFor(() => {
                expect(screen.getAllByText('Commercial Bank Voucher').length).toBeGreaterThan(0);
                expect(screen.getAllByText('Hatton National Bank Cheque').length).toBeGreaterThan(0);
            });

            expect(screen.getAllByText('Default').length).toBeGreaterThan(0);
            expect(screen.getAllByText('Locked').length).toBeGreaterThan(0);
            expect(screen.getAllByText('Delete').length).toBeGreaterThan(0);
        });
    });

    describe('ChequePrintPreviewPage', () => {
        it('requires a stock check and prepares the print layout before confirmation', async () => {
            const user = userEvent.setup();
            const template = mockTemplate();
            const payment = mockPayment();

            api.listChequePrintTemplates.mockImplementation(async (search: string) => ({ data: search ? [] : [template] }));
            api.previewCheque.mockResolvedValue({
                payment,
                template,
                layout: mockLayout(),
                print_token: 'current-token',
                print_blockers: [],
            });
            api.markChequePrinted.mockResolvedValue({
                id: 1,
                payment_id: 50,
                cheque_template_id: 10,
                printed_at: '2026-11-27T08:00:00Z',
                print_status: 'printed',
            });

            render(
                <MemoryRouter initialEntries={['/payments/50/lines/1/cheque-print']}>
                    <Routes>
                        <Route
                            path="/payments/:paymentId/lines/:lineId/cheque-print"
                            element={<ChequePrintPreviewPage />}
                        />
                    </Routes>
                </MemoryRouter>,
            );

            await waitFor(() => {
                expect(screen.getByText('Ceylon Auto Supplies')).toBeInTheDocument();
            });

            const download = screen.getByRole('button', { name: 'Download print PDF' });
            const open = screen.getByRole('button', { name: 'Open print layout' });
            const markBtn = screen.getByRole('button', { name: 'Confirm physical print' });
            expect(download).toBeDisabled();
            expect(markBtn).toBeDisabled();
            await user.type(screen.getByRole('textbox', { name: 'Find templates' }), 'No match');
            expect(await screen.findByText('No active templates match this search.')).toBeInTheDocument();
            expect(screen.getByRole('region', { name: 'Cheque preview for PAY-5050' })).toBeInTheDocument();
            expect(api.previewCheque).toHaveBeenCalledTimes(1);
            await user.click(screen.getByRole('checkbox', { name: /I checked that the stock matches/i }));
            await user.click(open);
            await waitFor(() => expect(markBtn).toBeEnabled());
            expect(api.exportReportBlob).toHaveBeenCalledWith(expect.objectContaining({ format: 'print' }));

            await user.click(markBtn);

            await waitFor(() => {
                expect(api.markChequePrinted).toHaveBeenCalledWith(50, 1, 10, 'current-token', '');
                expect(screen.getByText(/Cheque recorded as printed/i)).toBeInTheDocument();
            });
        });

        it('explains template blockers and withholds print controls', async () => {
            const template = mockTemplate();
            const payment = mockPayment();

            api.listChequePrintTemplates.mockResolvedValue({ data: [template] });
            api.previewCheque.mockResolvedValue({
                payment,
                template,
                layout: mockLayout(),
                print_token: 'current-token',
                print_blockers: ['Calibrate this template before printing.'],
            });

            render(
                <MemoryRouter initialEntries={['/payments/50/lines/1/cheque-print']}>
                    <Routes>
                        <Route
                            path="/payments/:paymentId/lines/:lineId/cheque-print"
                            element={<ChequePrintPreviewPage />}
                        />
                    </Routes>
                </MemoryRouter>,
            );

            await waitFor(() => {
                expect(screen.getByText('Ceylon Auto Supplies')).toBeInTheDocument();
            });

            expect(screen.getByText('Calibrate this template before printing.')).toBeInTheDocument();
            expect(screen.queryByRole('button', { name: 'Download print PDF' })).not.toBeInTheDocument();
        });

        it('displays re-print warning banner when previous print logs exist', async () => {
            const template = mockTemplate();
            const payment = {
                ...mockPayment(),
                is_reprint: true,
                print_count: 1,
                last_printed_by_name: 'John Doe',
                last_printed_at: '2026-11-27T08:00:00Z',
            };

            api.listChequePrintTemplates.mockResolvedValue({ data: [template] });
            api.previewCheque.mockResolvedValue({ payment, template, layout: mockLayout(), print_token: 'reprint-token', print_blockers: [] });

            render(
                <MemoryRouter initialEntries={['/payments/50/lines/1/cheque-print']}>
                    <Routes>
                        <Route
                            path="/payments/:paymentId/lines/:lineId/cheque-print"
                            element={<ChequePrintPreviewPage />}
                        />
                    </Routes>
                </MemoryRouter>,
            );

            await waitFor(() => {
                expect(screen.getByText(/Reprint review/i)).toBeInTheDocument();
                expect(screen.getByText(/1 time\(s\)/i)).toBeInTheDocument();
            });

            await userEvent.click(screen.getByRole('checkbox', { name: /I checked that the stock matches/i }));
            expect(screen.getByRole('button', { name: 'Download print PDF' })).toBeDisabled();
            await userEvent.type(screen.getByLabelText('Reprint reason (required)'), 'Spoiled leaf');
            expect(screen.getByRole('button', { name: 'Download print PDF' })).toBeEnabled();
        });
    });
});
