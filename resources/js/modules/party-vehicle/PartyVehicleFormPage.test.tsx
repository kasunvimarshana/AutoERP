/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { Route, Routes } from 'react-router-dom';
import { expect, it, vi } from 'vitest';
import type { PartyVehicleRelationship } from '@/shared/types/partyVehicle';
import { TestRouter } from '@/test/TestRouter';
import { PartyVehicleFormPage } from './PartyVehicleFormPage';

it.each(['customer', 'supplier'] as const)('creates an ended %s vehicle relationship as non-current', async (partyKey) => {
    const user = userEvent.setup();
    const listPath = `/${partyKey}-vehicles`;
    const relationship: PartyVehicleRelationship = {
        id: 1,
        row_version: 1,
        owner_type: partyKey,
        owner: { id: 2, code: 'OWNER', name: 'Test owner' },
        vehicle: { id: 3, number: 'VEH-3' },
        started_at: '2026-06-01',
        ended_at: '2026-06-10',
        is_current: false,
    };
    const create = vi.fn().mockResolvedValue(relationship);

    render(
        <TestRouter initialEntries={[`${listPath}/create`]}>
            <Routes>
                <Route path={`${listPath}/create`} element={
                    <PartyVehicleFormPage
                        partyKey={partyKey}
                        title="Vehicle ownership"
                        listPath={listPath}
                        PartyLookup={({ onChange }) => <button onClick={() => onChange({ id: 2 })}>Choose owner</button>}
                        VehicleLookup={({ onChange }) => <button onClick={() => onChange({ id: 3 })}>Choose vehicle</button>}
                        get={vi.fn()}
                        create={create}
                        update={vi.fn()}
                    />
                } />
                <Route path={listPath} element={<h1>Vehicle relationships</h1>} />
            </Routes>
        </TestRouter>,
    );

    await user.click(screen.getByRole('button', { name: 'Choose owner' }));
    await user.click(screen.getByRole('button', { name: 'Choose vehicle' }));
    fireEvent.change(screen.getByLabelText('Start date'), { target: { value: relationship.started_at } });

    const current = screen.getByRole('checkbox', { name: 'Set as current relationship' });
    const endDate = screen.getByLabelText('End date');
    expect(current).toBeChecked();

    fireEvent.change(endDate, { target: { value: relationship.ended_at } });
    expect(current).not.toBeChecked();
    expect(current).toBeDisabled();

    fireEvent.change(endDate, { target: { value: '' } });
    expect(current).toBeEnabled();
    expect(current).toBeChecked();

    fireEvent.change(endDate, { target: { value: relationship.ended_at } });
    await user.click(screen.getByRole('button', { name: 'Save relationship' }));

    expect(await screen.findByRole('heading', { name: 'Vehicle relationships' })).toBeInTheDocument();
    expect(create).toHaveBeenCalledOnce();
    expect(create).toHaveBeenCalledWith(expect.objectContaining({
        [`${partyKey}_id`]: 2,
        vehicle_id: 3,
        ended_at: relationship.ended_at,
        is_current: false,
    }));
});
