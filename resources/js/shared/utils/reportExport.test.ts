/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { describe, it, expect, vi, beforeEach } from 'vitest';
import { exportReportBlob } from './reportExport';
import { apiClient } from '@/shared/api/apiClient';
import { toApiError } from '@/shared/api/apiError';

vi.mock('@/shared/api/apiClient', () => ({
    apiClient: {
        get: vi.fn(),
    },
}));

describe('exportReportBlob', () => {
    beforeEach(() => {
        vi.clearAllMocks();
        globalThis.URL.createObjectURL = vi.fn().mockReturnValue('blob:http://localhost/test-blob');
        globalThis.URL.revokeObjectURL = vi.fn();
    });

    it('replaces location of preview window when format is print', async () => {
        const fakeBlob = new Blob(['<html><body>Report</body></html>'], { type: 'text/html' });
        vi.mocked(apiClient.get).mockResolvedValue({
            data: fakeBlob,
            headers: { 'content-type': 'text/html' },
        } as never);

        const mockWindow = {
            closed: false,
            opener: null,
            location: { replace: vi.fn() },
            close: vi.fn(),
        } as unknown as Window;

        await exportReportBlob({
            url: '/api/v1/test/export/print',
            format: 'print',
            previewWindow: mockWindow,
        });

        expect(apiClient.get).toHaveBeenCalledWith('/api/v1/test/export/print', {
            params: undefined,
            responseType: 'blob',
        });
        expect(mockWindow.location.replace).toHaveBeenCalledWith('blob:http://localhost/test-blob');
    });

    it('triggers a download for pdf format', async () => {
        const fakeBlob = new Blob(['%PDF-1.4...'], { type: 'application/pdf' });
        vi.mocked(apiClient.get).mockResolvedValue({
            data: fakeBlob,
            headers: { 'content-type': 'application/pdf' },
        } as never);

        const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {});

        await exportReportBlob({
            url: '/api/v1/test/export/pdf',
            format: 'pdf',
            filename: 'custom-report.pdf',
        });

        expect(clickSpy).toHaveBeenCalled();
        clickSpy.mockRestore();
    });

    it('uses the server attachment name for authenticated document downloads', async () => {
        vi.mocked(apiClient.get).mockResolvedValue({
            data: new Blob(['%PDF-1.4'], { type: 'application/pdf' }),
            headers: { 'content-disposition': 'attachment; filename="payment-receipt-RCT-21.pdf"' },
        } as never);
        const clickSpy = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
            expect(this.download).toBe('payment-receipt-RCT-21.pdf');
        });

        await exportReportBlob({ url: '/api/v1/payments/21/receipt/export/pdf', format: 'pdf' });

        expect(clickSpy).toHaveBeenCalledOnce();
        clickSpy.mockRestore();
    });

    it('closes preview window and rethrows on api error', async () => {
        const error = new Error('Network error');
        vi.mocked(apiClient.get).mockRejectedValue(error);

        const mockWindow = {
            closed: false,
            opener: null,
            location: { replace: vi.fn() },
            close: vi.fn(),
        } as unknown as Window;

        await expect(exportReportBlob({
            url: '/api/v1/test/export/print',
            format: 'print',
            previewWindow: mockWindow,
        })).rejects.toThrow('Network error');

        expect(mockWindow.close).toHaveBeenCalled();
    });

    it('preserves validation messages returned by a binary export request', async () => {
        const message = 'The allocation reversal has an unverified business date.';
        const payload = { message, errors: { start_date: [message] } };
        const blob = Object.assign(new Blob([JSON.stringify(payload)], { type: 'application/json' }), {
            text: async () => JSON.stringify(payload),
        });
        vi.mocked(apiClient.get).mockRejectedValue({ isAxiosError: true, response: { status: 422, data: blob } });

        const result = await exportReportBlob({ url: '/api/v1/test/export/pdf', format: 'pdf' }).catch(toApiError);

        expect(result).toMatchObject({ message, status: 422, fields: payload.errors });
    });
});
