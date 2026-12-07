/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { Button } from '@/shared/components/Button';
import type { ChequeLayout } from './chequePrintTypes';

const cssPixelsPerMillimeter = 96 / 25.4;
const browserFonts: Record<string, string> = {
    Courier: 'Courier, "Courier New", monospace',
    Times: 'Times, "Times New Roman", serif',
    'DejaVu Sans': '"DejaVu Sans", Arial, sans-serif',
    'DejaVu Serif': '"DejaVu Serif", Georgia, serif',
    'DejaVu Sans Mono': '"DejaVu Sans Mono", monospace',
};

function fieldGroup(key: string) {
    return key.startsWith('date-') ? 'date' : key;
}

export function ChequePreviewCanvas({
    layout,
    label,
    activeField,
    onSelectField,
}: {
    layout: ChequeLayout;
    label: string;
    activeField?: string | null;
    onSelectField?: (key: string) => void;
}) {
    const viewport = useRef<HTMLDivElement>(null);
    const [availableWidth, setAvailableWidth] = useState(0);
    const [actualSize, setActualSize] = useState(false);
    const [showGrid, setShowGrid] = useState(false);

    useEffect(() => {
        const element = viewport.current;
        if (!element) return;
        const measure = () => setAvailableWidth(element.clientWidth);
        measure();
        if (typeof ResizeObserver === 'undefined') return;
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        return () => observer.disconnect();
    }, []);

    const scale = actualSize ? 1 : Math.min(
        1,
        availableWidth > 0 ? availableWidth / (layout.width * cssPixelsPerMillimeter) : 1,
        360 / (layout.height * cssPixelsPerMillimeter),
    );

    return (
        <div className="min-w-0 space-y-2 print:hidden">
            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-600">
                <p>{layout.width} × {layout.height} mm · {Math.round(scale * 100)}% zoom</p>
                <div className="flex flex-wrap items-center gap-2">
                    <label className="flex min-h-8 items-center gap-2 font-medium">
                        <input type="checkbox" checked={showGrid} onChange={(event) => setShowGrid(event.target.checked)} />
                        10 mm grid
                    </label>
                    <Button size="sm" variant="secondary" onClick={() => setActualSize(!actualSize)}>
                        {actualSize ? 'Fit preview' : '100% zoom'}
                    </Button>
                </div>
            </div>
            <div className="rounded-lg border border-slate-200 bg-slate-100 p-2 sm:p-3">
                <div
                    ref={viewport}
                    className="max-h-[55vh] overflow-auto rounded-sm outline-offset-2 focus-visible:outline-2 focus-visible:outline-blue-600"
                    tabIndex={actualSize ? 0 : undefined}
                    role="region"
                    aria-label={label}
                >
                    <div
                        className="relative mx-auto overflow-hidden bg-white text-black"
                        style={{
                            width: layout.width * cssPixelsPerMillimeter,
                            height: layout.height * cssPixelsPerMillimeter,
                            zoom: scale,
                            fontFamily: browserFonts[layout.font] ?? browserFonts['DejaVu Sans'],
                            backgroundImage: showGrid
                                ? 'linear-gradient(to right, #cbd5e1 1px, transparent 1px), linear-gradient(to bottom, #cbd5e1 1px, transparent 1px)'
                                : undefined,
                            backgroundSize: showGrid ? '10mm 10mm' : undefined,
                        }}
                    >
                        <div
                            aria-hidden="true"
                            className="pointer-events-none absolute inset-x-0 bottom-0 border-t border-dashed border-amber-400 bg-amber-100/70"
                            style={{ height: `${layout.clearing_band}mm` }}
                        />
                        {layout.fields.map((field) => {
                            const group = fieldGroup(field.key);
                            const style: CSSProperties = {
                                left: `${field.x}mm`,
                                top: `${field.y}mm`,
                                width: `${field.width}mm`,
                                height: `${field.height}mm`,
                                fontSize: `${field.size}pt`,
                                fontWeight: field.bold ? 700 : 400,
                                lineHeight: 1.2,
                            };
                            const active = activeField === group;
                            const className = `absolute appearance-none whitespace-nowrap border-0 p-0 text-left ${field.kind === 'strike' ? 'bg-black' : 'bg-transparent'} ${active ? 'z-10 outline-2 outline-offset-1 outline-blue-600' : ''}`;
                            const content = field.kind === 'crossing' ? (
                                <span
                                    className="absolute text-center"
                                    style={{
                                        left: '1mm', top: '3.5mm', width: '32mm', height: '10mm',
                                        borderBlock: '0.4mm solid #000', lineHeight: '9mm', transform: 'rotate(-12deg)',
                                    }}
                                >
                                    {field.text}
                                </span>
                            ) : field.text;
                            if (!onSelectField) {
                                return <div key={field.key} className={className} style={style}>{content}</div>;
                            }
                            return (
                                <button
                                    type="button"
                                    key={field.key}
                                    className={`${className} cursor-pointer focus-visible:z-20 focus-visible:outline-2 focus-visible:outline-blue-600`}
                                    style={style}
                                    aria-label={`Edit ${field.label}${field.key === 'words-0' ? ' line 1' : field.key === 'words-1' ? ' line 2' : ''}`}
                                    tabIndex={group === 'date' && field.key !== 'date' && field.key !== 'date-0' ? -1 : undefined}
                                    onClick={() => onSelectField(group)}
                                >
                                    {content}
                                </button>
                            );
                        })}
                    </div>
                </div>
            </div>
            <p className="text-xs text-slate-600">Shaded area marks the reserved clearing band.</p>
        </div>
    );
}
