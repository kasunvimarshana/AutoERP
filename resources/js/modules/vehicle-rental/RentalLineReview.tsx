import { Input } from '@/shared/components/Input';
import { MoneyDisplay } from '@/shared/components/MoneyDisplay';
import { compareDecimalStrings } from '@/shared/utils/decimal';
import type { RentalLineChoice, RentalReviewLine } from './rentalBillingApi';

interface Props {
    lines: RentalReviewLine[];
    choices: Record<string, RentalLineChoice>;
    onChange: (choices: Record<string, RentalLineChoice>) => void;
    currency?: string;
    disabled: boolean;
}

export function rentalLineChanges(lines: RentalReviewLine[], choices: Record<string, RentalLineChoice>) {
    return lines.flatMap(line => {
        const choice = choices[line.key];
        return choice && differs(line, choice.amount) ? [choice] : [];
    });
}

function differs(line: RentalReviewLine, amount: string | null): boolean {
    return amount === null || amount === '' || compareDecimalStrings(amount, line.generated_amount) !== 0;
}

export function RentalLineReview({ lines, choices, onChange, currency, disabled }: Props) {
    function update(line: RentalReviewLine, amount: string | null, reason = choices[line.key]?.reason ?? '') {
        onChange({ ...choices, [line.key]: { key: line.key, amount, reason } });
    }

    if (!lines.length) return <p className="text-sm text-slate-600">No applicable financial items for this period.</p>;

    return (
        <ul className="divide-y divide-slate-200 text-sm" aria-label="Review invoice items">
            {lines.map(line => {
                const choice = choices[line.key];
                const amount = choice ? choice.amount : line.amount;
                const edited = differs(line, amount);
                const included = amount !== null;
                return (
                    <li key={line.key} className="space-y-2 py-2">
                        <div className="flex items-start justify-between gap-3">
                            <label className="flex items-start gap-2 font-medium">
                                <input
                                    className="mt-1"
                                    type="checkbox"
                                    aria-label={'Include ' + line.label}
                                    checked={included}
                                    disabled={disabled || !line.can_exclude}
                                    onChange={event => update(line, event.target.checked ? line.generated_amount : null)}
                                />
                                {line.label}
                            </label>
                            <MoneyDisplay value={line.deduction ? '-' + line.generated_amount : line.generated_amount} currency={currency} />
                        </div>
                        {line.formula && <p className="text-xs text-slate-600">{line.formula}</p>}
                        {(included && line.can_override || edited) && (
                            <div className="grid gap-2 sm:grid-cols-2">
                                {included && line.can_override && (
                                    <Input
                                        label={'Amount for ' + line.label}
                                        type="number"
                                        min="0.000001"
                                        step="0.000001"
                                        value={amount ?? ''}
                                        onChange={event => update(line, event.target.value)}
                                        disabled={disabled}
                                        required
                                    />
                                )}
                                {edited && (
                                    <Input
                                        label={(included ? 'Reason for changing ' : 'Reason for excluding ') + line.label}
                                        value={choice?.reason ?? line.reason ?? ''}
                                        onChange={event => update(line, amount, event.target.value)}
                                        maxLength={180}
                                        disabled={disabled}
                                        required
                                    />
                                )}
                            </div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
