/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiError } from '@/shared/api/apiError';
import AuditLogDetailPage from './AuditLogDetailPage';

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('./auditApi', () => ({ auditApi: { get: mocks.get } }));
vi.mock('@/modules/auth/AuthProvider', () => ({
    useAuth: () => ({ user: { id: 1 }, tenant: { id: 2 }, organizationUnit: { id: 3 }, permissions: [] }),
}));

function renderAuditDetail(id: string) {
    const router = createMemoryRouter(
        [{ path: '/administration/audit-logs/:id', element: <AuditLogDetailPage /> }],
        { initialEntries: [`/administration/audit-logs/${id}?event_name=audit.test.created`] },
    );
    render(<RouterProvider router={router} />);
}

describe('AuditLogDetailPage', () => {
    beforeEach(() => vi.resetAllMocks());

    it('shows a retryable read error and keeps the list filters in the return link', async () => {
        const user = userEvent.setup();
        mocks.get.mockRejectedValue(new ApiError('Resource not found.', 404, 'NOT_FOUND', 'not_found'));
        renderAuditDetail('42');

        expect(await screen.findByRole('alert')).toHaveTextContent('Resource not found.');
        expect(screen.queryByText('Loading audit event...')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Back to audit logs' })).toHaveAttribute('href', '/administration/audit-logs?event_name=audit.test.created');

        await user.click(screen.getByRole('button', { name: 'Retry' }));
        expect(mocks.get).toHaveBeenCalledTimes(2);
    });

    it('rejects identifiers that cannot match the server route', () => {
        renderAuditDetail('1e2');
        expect(screen.getByText('Invalid audit log')).toBeVisible();
        expect(mocks.get).not.toHaveBeenCalled();
    });
});
