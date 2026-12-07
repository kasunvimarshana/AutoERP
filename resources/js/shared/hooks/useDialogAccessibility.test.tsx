/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { act, fireEvent, render, screen } from '@testing-library/react';
import { useRef } from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { useDialogAccessibility } from './useDialogAccessibility';

function Dialog({ open = true, name = 'Name', onClose = () => {} }: { open?: boolean; name?: string; onClose?: () => void }) {
    const ref = useRef<HTMLDivElement>(null);
    useDialogAccessibility(open, ref, onClose);
    return open ? <div ref={ref}><button>Close {name}</button><input aria-label={name} /></div> : null;
}
afterEach(() => vi.restoreAllMocks());
it('does not steal focus when input begins before the scheduled initial focus', () => {
    let callback!: FrameRequestCallback;
    vi.spyOn(window, 'requestAnimationFrame').mockImplementation(fn => { callback = fn; return 1; });
    render(<Dialog />);
    const input = screen.getByRole('textbox', { name: 'Name' });
    act(() => input.focus()); fireEvent.change(input, { target: { value: 'First character' } });
    act(() => callback(0));
    expect(input).toHaveFocus();
    expect(input).toHaveValue('First character');
});
it('cancels pending initial focus when a dialog closes', () => {
    vi.spyOn(window, 'requestAnimationFrame').mockReturnValue(17);
    const cancel = vi.spyOn(window, 'cancelAnimationFrame');
    const view = render(<Dialog />);
    view.rerender(<Dialog open={false} />);
    expect(cancel).toHaveBeenCalledWith(17);
});

it('keeps Escape and tab focus in the payment dialog while billing details are open underneath', () => {
    const closeBilling = vi.fn();
    const closePayment = vi.fn();
    const view = render(<><Dialog name="Billing" onClose={closeBilling} /><Dialog open={false} name="Payment" onClose={closePayment} /></>);
    const billingInput = screen.getByRole('textbox', { name: 'Billing' });
    act(() => billingInput.focus());
    view.rerender(<><Dialog name="Billing" onClose={closeBilling} /><Dialog name="Payment" onClose={closePayment} /></>);
    const paymentInput = screen.getByRole('textbox', { name: 'Payment' });
    act(() => paymentInput.focus());
    fireEvent.keyDown(window, { key: 'Tab' });
    expect(screen.getByRole('button', { name: 'Close Payment' })).toHaveFocus();
    fireEvent.keyDown(window, { key: 'Escape' });
    expect(closePayment).toHaveBeenCalledOnce();
    expect(closeBilling).not.toHaveBeenCalled();
    view.rerender(<><Dialog name="Billing" onClose={closeBilling} /><Dialog open={false} name="Payment" onClose={closePayment} /></>);
    expect(billingInput).toHaveFocus();
    expect(document.body.style.overflow).toBe('hidden');
});
