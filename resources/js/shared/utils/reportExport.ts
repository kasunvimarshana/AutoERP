/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { isAxiosError } from 'axios';
import { apiClient } from '@/shared/api/apiClient';
import { toApiError } from '@/shared/api/apiError';
import { notifyError } from '@/shared/notifications/appToast';

export interface ReportExportOptions {
    url: string;
    params?: Record<string, unknown> | URLSearchParams;
    format: 'print' | 'html' | 'pdf' | string;
    previewWindow?: Window | null;
    filename?: string;
}

export function exportDocument(url: string, format: string, filename?: string): void {
    void exportReportBlob({ url, format, filename })
        .catch((error: unknown) => notifyError(toApiError(error)));
}

export async function exportReportBlob({
    url,
    params,
    format,
    previewWindow = format === 'print' || format === 'html' ? window.open('', '_blank') : null,
    filename,
}: ReportExportOptions): Promise<void> {
    try {
        const response = await apiClient.get<Blob>(url, {
            params,
            responseType: 'blob',
        });

        const rawContentType = response.headers ? response.headers['content-type'] : undefined;
        const contentType = typeof rawContentType === 'string' && rawContentType !== ''
            ? rawContentType
            : response.data.type || 'application/octet-stream';
        const blob = new Blob([response.data], { type: contentType });
        const blobUrl = URL.createObjectURL(blob);

        if (format === 'print' || format === 'html') {
            if (previewWindow && !previewWindow.closed) {
                previewWindow.opener = null;
                previewWindow.location.replace(blobUrl);
            } else {
                const opened = window.open(blobUrl, '_blank');
                if (!opened) {
                    URL.revokeObjectURL(blobUrl);
                    throw new Error('The report preview was blocked. Allow popups for AutoERP and try again.');
                }
                opened.opener = null;
            }
            window.setTimeout(() => URL.revokeObjectURL(blobUrl), 120_000);
            return;
        }

        const link = document.createElement('a');
        link.href = blobUrl;
        const disposition = response.headers?.['content-disposition'];
        const attachment = typeof disposition === 'string'
            ? /(?:^|;)\s*filename\s*=\s*(?:"([^"]+)"|([^;]+))/i.exec(disposition)
            : null;
        const attachmentName = attachment?.[1] ?? attachment?.[2]?.trim();
        link.download = filename || attachmentName || `report.${format}`;
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(blobUrl), 120_000);
    } catch (error) {
        if (previewWindow && !previewWindow.closed) {
            previewWindow.close();
        }
        if (isAxiosError(error) && error.response?.data instanceof Blob && error.response.data.type.includes('json')) {
            const payload: unknown = await error.response.data.text().then(JSON.parse).catch(() => null);
            if (payload && typeof payload === 'object') {
                error.response.data = payload;
            }
        }
        throw error;
    }
}
