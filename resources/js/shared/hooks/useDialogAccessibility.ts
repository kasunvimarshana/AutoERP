/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { useEffect, useEffectEvent, type RefObject } from 'react';

const focusableSelector = [
    'a[href]',
    'button:not([disabled])',
    'input:not([disabled])',
    'select:not([disabled])',
    'textarea:not([disabled])',
    '[tabindex]:not([tabindex="-1"])',
].join(',');
const activeDialogs: HTMLElement[] = [];
let savedBodyOverflow = '';

export function useDialogAccessibility(
    open: boolean,
    containerRef: RefObject<HTMLElement | null>,
    onRequestClose: () => void,
) {
    const requestClose = useEffectEvent(onRequestClose);

    useEffect(() => {
        const container = containerRef.current;
        if (!open || !container) return;

        const previouslyFocused = document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;
        if (activeDialogs.length === 0) {
            savedBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }
        activeDialogs.push(container);
        const isTopDialog = () => activeDialogs.at(-1) === container;

        const focusable = () => Array.from(
            containerRef.current?.querySelectorAll<HTMLElement>(focusableSelector) ?? [],
        ).filter((element) => !element.matches(':disabled') && !element.hidden && element.getAttribute('aria-hidden') !== 'true');

        const initialFocusFrame = window.requestAnimationFrame(() => {
            if (!isTopDialog() || container.contains(document.activeElement)) return;
            (focusable()[0] ?? container).focus();
        });

        const onKeyDown = (event: KeyboardEvent) => {
            if (!isTopDialog() || event.defaultPrevented) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                requestClose();
                return;
            }
            if (event.key !== 'Tab') return;

            const elements = focusable();
            if (elements.length === 0) {
                event.preventDefault();
                container.focus();
                return;
            }

            const first = elements[0];
            const last = elements[elements.length - 1];
            if (!elements.includes(document.activeElement as HTMLElement)) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            } else if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        };

        window.addEventListener('keydown', onKeyDown);
        return () => {
            window.cancelAnimationFrame(initialFocusFrame);
            window.removeEventListener('keydown', onKeyDown);
            const wasTopDialog = isTopDialog();
            activeDialogs.splice(activeDialogs.indexOf(container), 1);
            const parent = activeDialogs.at(-1);
            if (!parent) document.body.style.overflow = savedBodyOverflow;
            if (wasTopDialog) {
                if (previouslyFocused?.isConnected && (!parent || parent.contains(previouslyFocused))) {
                    previouslyFocused.focus();
                } else {
                    parent?.focus();
                }
            }
        };
    }, [containerRef, open]);
}
