/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import type { CSSProperties } from 'react';
import type { ChequeLayout, ChequePrintPayment, ChequeTemplate } from './chequePrintTypes';

function fieldStyle(
    template: ChequeTemplate,
    x: string | number | null | undefined,
    y: string | number | null | undefined,
    isActive = false,
): CSSProperties {
    return {
        left: `${x ?? 0}mm`,
        top: `${y ?? 0}mm`,
        fontSize: `${template.font_size}pt`,
        fontFamily: template.font_family || 'Arial, sans-serif',
        outline: isActive ? '2px dashed #2563eb' : undefined,
        outlineOffset: isActive ? '2px' : undefined,
        backgroundColor: isActive ? 'rgba(37, 99, 235, 0.08)' : undefined,
    };
}

export interface ChequePreviewCanvasProps {
    payment: ChequePrintPayment;
    template: ChequeTemplate;
    layout?: ChequeLayout;
    showGrid?: boolean;
    activeField?: string | null;
    onSelectField?: (fieldKey: string) => void;
}

export function ChequePreviewCanvas({
    payment,
    template,
    layout,
    showGrid = false,
    activeField = null,
    onSelectField,
}: ChequePreviewCanvasProps) {
    const meta = template.metadata ?? {};
    const dateLetterSpacing = Number(meta.date_letter_spacing ?? 0);
    const dateDigits = payment.date_digits ?? [];

    const crossingType = (meta.crossing_type ?? payment.crossing_type ?? 'ac_payee') as string;
    const showCrossing = crossingType !== 'none';
    const crossingText = payment.crossing_text || (crossingType === 'not_negotiable' ? 'NOT NEGOTIABLE' : 'A/C PAYEE ONLY');
    const crossingX = meta.crossing_x_mm ?? 15;
    const crossingY = meta.crossing_y_mm ?? 10;

    const showBearerStrike = meta.bearer_strike_through ?? payment.show_bearer_strike ?? true;
    const bearerX = meta.bearer_x_mm ?? (Number(template.payee_x_mm || 25) + 130);
    const bearerY = meta.bearer_y_mm ?? (Number(template.payee_y_mm || 34) + 2);

    const wordsLine1 = payment.amount_words_line_1 ?? payment.amount_in_words;
    const wordsLine2 = payment.amount_words_line_2 ?? '';
    const line2X = meta.amount_words_line_2_x_mm ?? template.amount_words_x_mm;
    const line2Y = meta.amount_words_line_2_y_mm ?? (Number(template.amount_words_y_mm || 55) + 7);

    const memoX = meta.memo_x_mm;
    const memoY = meta.memo_y_mm;

    const signatoryText = (meta.signatory_text as string | undefined) || payment.signatory_text;
    const signatoryX = meta.signatory_x_mm ?? payment.signatory_x_mm;
    const signatoryY = meta.signatory_y_mm ?? payment.signatory_y_mm;

    const offsetX = Number(meta.printer_offset_x_mm ?? payment.printer_offset_x_mm ?? 0);
    const offsetY = Number(meta.printer_offset_y_mm ?? payment.printer_offset_y_mm ?? 0);
    const hasOffset = !isNaN(offsetX) && !isNaN(offsetY) && (offsetX !== 0 || offsetY !== 0);

    if (layout) {
        return (
            <div
                className="relative shrink-0 overflow-hidden bg-white text-black"
                aria-label={`Cheque preview for ${payment.payment_number}`}
                style={{ width: `${template.page_width_mm}mm`, height: `${template.page_height_mm}mm`, fontFamily: layout.font }}
            >
                <span className="absolute left-3 top-2 z-10 text-sm font-bold text-slate-500">PREVIEW ONLY</span>
                {layout.fields.map((field) => (
                    <div
                        key={field.key}
                        className="absolute whitespace-nowrap"
                        style={{
                            left: `${field.x}mm`,
                            top: `${field.y}mm`,
                            fontSize: `${field.size}pt`,
                            fontWeight: field.bold ? 'bold' : 'normal',
                            lineHeight: 1.2,
                            ...(field.kind === 'strike' ? {
                                width: `${field.width}mm`, height: `${field.height}mm`, background: '#000',
                            } : {}),
                        }}
                    >
                        {field.kind === 'crossing' ? (
                            <span
                                className="absolute text-center"
                                style={{
                                    left: '1mm', top: '3.5mm', width: '32mm', height: '10mm',
                                    borderBlock: '0.4mm solid #000', lineHeight: '9mm', transform: 'rotate(-12deg)',
                                }}
                            >
                                {field.text}
                            </span>
                        ) : field.text}
                    </div>
                ))}
            </div>
        );
    }

    return (
        <>
            <style>{`
                @media print {
                    @page { size: ${template.page_width_mm}mm ${template.page_height_mm}mm; margin: 0; }
                    body { margin: 0 !important; padding: 0 !important; background: #ffffff !important; }
                    .no-print { display: none !important; }
                    .cheque-print-stage { padding: 0 !important; margin: 0 !important; border: none !important; background: transparent !important; }
                    .cheque-page { border: none !important; box-shadow: none !important; background-image: none !important; }
                }
            `}</style>
            <div
                className={`cheque-page ${showGrid ? 'cheque-grid-active' : ''}`}
                style={{
                    width: `${template.page_width_mm}mm`,
                    height: `${template.page_height_mm}mm`,
                    position: 'relative',
                    transform: hasOffset ? `translate(${offsetX}mm, ${offsetY}mm)` : undefined,
                    backgroundImage: showGrid
                        ? 'linear-gradient(to right, rgba(148, 163, 184, 0.25) 1px, transparent 1px), linear-gradient(to bottom, rgba(148, 163, 184, 0.25) 1px, transparent 1px)'
                        : undefined,
                    backgroundSize: showGrid ? '10mm 10mm' : undefined,
                }}
                aria-label={`Cheque preview for ${payment.payment_number}`}
            >
                {/* Payee Crossing */}
                {showCrossing && (
                    <div
                        className="cheque-field cursor-pointer transition-colors"
                        style={{
                            left: `${crossingX}mm`,
                            top: `${crossingY}mm`,
                            width: '32mm',
                            height: '18mm',
                            borderTop: '1.5px solid #000',
                            borderBottom: '1.5px solid #000',
                            display: 'flex',
                            alignItems: 'center',
                            justifyContent: 'center',
                            textAlign: 'center',
                            fontSize: '8pt',
                            fontWeight: 700,
                            letterSpacing: '0.5px',
                            transform: 'rotate(-12deg)',
                            outline: activeField === 'crossing' ? '2px dashed #2563eb' : undefined,
                        }}
                        onClick={() => onSelectField?.('crossing')}
                    >
                        {crossingText}
                    </div>
                )}

                {/* Date */}
                <div
                    className="cheque-field whitespace-nowrap cursor-pointer"
                    style={fieldStyle(template, template.date_x_mm, template.date_y_mm, activeField === 'date')}
                    onClick={() => onSelectField?.('date')}
                >
                    {dateLetterSpacing > 0 && dateDigits.length > 0 ? (
                        <div className="flex">
                            {dateDigits.map((digit, idx) => (
                                <span key={idx} className="inline-block" style={{ width: `${dateLetterSpacing}mm` }}>
                                    {digit}
                                </span>
                            ))}
                        </div>
                    ) : (
                        <span>{payment.formatted_cheque_date ?? payment.cheque_date ?? ''}</span>
                    )}
                </div>

                {/* Payee Name */}
                <div
                    className="cheque-field whitespace-nowrap cursor-pointer font-medium"
                    style={fieldStyle(template, template.payee_x_mm, template.payee_y_mm, activeField === 'payee')}
                    onClick={() => onSelectField?.('payee')}
                >
                    {payment.payee_name}
                </div>

                {/* Bearer Strike */}
                {showBearerStrike && (
                    <div
                        className="cheque-field cursor-pointer"
                        style={{
                            left: `${bearerX}mm`,
                            top: `${bearerY}mm`,
                            width: '25mm',
                            height: '1.5px',
                            backgroundColor: '#000',
                            outline: activeField === 'bearer' ? '2px dashed #2563eb' : undefined,
                        }}
                        onClick={() => onSelectField?.('bearer')}
                    />
                )}

                {/* Numeric Amount */}
                <div
                    className="cheque-field whitespace-nowrap tabular-nums cursor-pointer font-bold"
                    style={fieldStyle(template, template.amount_x_mm, template.amount_y_mm, activeField === 'amount')}
                    onClick={() => onSelectField?.('amount')}
                >
                    {payment.formatted_amount ?? payment.amount}
                </div>

                {/* Amount in words (Line 1) */}
                <div
                    className="cheque-field leading-snug cursor-pointer"
                    style={{
                        ...fieldStyle(template, template.amount_words_x_mm, template.amount_words_y_mm, activeField === 'amount_words'),
                        maxWidth: `calc(${template.page_width_mm}mm - ${template.amount_words_x_mm}mm - 6mm)`,
                    }}
                    onClick={() => onSelectField?.('amount_words')}
                >
                    {wordsLine1}
                </div>

                {/* Amount in words (Line 2 if present) */}
                {wordsLine2 && (
                    <div
                        className="cheque-field leading-snug cursor-pointer"
                        style={{
                            ...fieldStyle(template, line2X, line2Y, activeField === 'amount_words_line_2'),
                            maxWidth: `calc(${template.page_width_mm}mm - ${line2X}mm - 6mm)`,
                        }}
                        onClick={() => onSelectField?.('amount_words_line_2')}
                    >
                        {wordsLine2}
                    </div>
                )}

                {/* Cheque Number */}
                {payment.cheque_number && template.cheque_number_x_mm != null && template.cheque_number_y_mm != null && (
                    <div
                        className="cheque-field whitespace-nowrap cursor-pointer"
                        style={fieldStyle(template, template.cheque_number_x_mm, template.cheque_number_y_mm, activeField === 'cheque_number')}
                        onClick={() => onSelectField?.('cheque_number')}
                    >
                        {payment.cheque_number}
                    </div>
                )}

                {/* Memo */}
                {memoX != null && memoY != null && (
                    <div
                        className="cheque-field whitespace-nowrap cursor-pointer text-xs"
                        style={fieldStyle(template, memoX, memoY, activeField === 'memo')}
                        onClick={() => onSelectField?.('memo')}
                    >
                        {payment.memo_text ?? payment.payment_number}
                    </div>
                )}

                {/* Signatory / Company Title */}
                {signatoryText && signatoryX != null && signatoryY != null && (
                    <div
                        className="cheque-field whitespace-nowrap cursor-pointer text-xs font-semibold"
                        style={fieldStyle(template, signatoryX, signatoryY, activeField === 'signatory')}
                        onClick={() => onSelectField?.('signatory')}
                    >
                        {signatoryText}
                    </div>
                )}
            </div>
        </>
    );
}
