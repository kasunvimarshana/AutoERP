/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { formatBusinessDate } from '@/shared/utils/businessDate';
import { formatMoney } from '@/shared/utils/formatMoney';
import type { Payslip } from '../payrollTypes';

export function PayslipStatement({ payslip }: { payslip: Payslip }) {
    const start = formatBusinessDate(payslip.period_start.slice(0, 10));
    const end = formatBusinessDate(payslip.period_end.slice(0, 10));
    const attendance = [
        ['Standard days', payslip.standard_days],
        ['Worked days', payslip.worked_days],
        ['Unpaid leave days', payslip.unpaid_leave_days],
        ['Absent days', payslip.absent_days],
        ['Normal overtime', `${payslip.overtime_hours} h`],
        ['Holiday or rest day overtime', `${payslip.double_time_hours} h`],
    ];
    const totals = [
        ['Gross earnings', payslip.gross_pay],
        ['Deductions', payslip.total_deductions],
        ['Employee statutory deductions', payslip.employee_statutory_deductions],
        ['Withholding tax', payslip.tax_deduction],
        ['Employer statutory contributions', payslip.employer_statutory_contributions],
    ];

    return (
        <div className="space-y-5 rounded-lg border border-slate-200 bg-white p-4 text-sm text-slate-900 shadow-sm sm:p-6 print:border-0 print:p-0 print:shadow-none">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="min-w-0">
                    <h2 id="payslip-heading" className="text-xl font-semibold">Payslip</h2>
                    <p className="break-words font-mono text-sm text-slate-700">{payslip.payslip_number}</p>
                </div>
                <span className="rounded-md border border-slate-300 px-2 py-1 text-sm font-semibold capitalize">{payslip.status}</span>
            </div>

            <dl className="grid gap-3 border-y border-slate-200 py-4 sm:grid-cols-2">
                <div>
                    <dt className="text-slate-600">Employee</dt>
                    <dd className="break-words font-medium">{payslip.employee ? `${payslip.employee.display_name} (${payslip.employee.employee_number})` : 'Employee record unavailable'}</dd>
                </div>
                <div><dt className="text-slate-600">Pay period</dt><dd className="font-medium">{start} to {end}</dd></div>
                <div><dt className="text-slate-600">Pay run</dt><dd className="break-words font-medium">{payslip.pay_run?.pay_run_number ?? '—'}</dd></div>
                <div><dt className="text-slate-600">Payment method</dt><dd className="font-medium capitalize">{payslip.payment_method.replaceAll('_', ' ')}</dd></div>
            </dl>

            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                {attendance.map(([label, value]) => (
                    <div key={label}>
                        <dt className="text-slate-600">{label}</dt>
                        <dd className="tabular-nums">{value}</dd>
                    </div>
                ))}
            </dl>

            <table className="w-full table-fixed text-left">
                <caption className="pb-2 text-left font-semibold">Itemized breakdown</caption>
                <thead className="border-b border-slate-200 text-xs text-slate-600">
                    <tr><th scope="col" className="py-2">Item</th><th scope="col" className="w-1/3 py-2 text-right">Amount</th></tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                    {payslip.items?.map((item) => (
                        <tr key={item.id} className="break-inside-avoid align-top">
                            <th scope="row" className="break-words py-2 pr-2 font-medium">
                                {item.item_name}
                                <span className="block text-xs font-normal capitalize text-slate-600">{item.item_type.replaceAll('_', ' ')}</span>
                                {item.calculation_basis && <span className="block text-xs font-normal text-slate-600">{item.calculation_basis}</span>}
                            </th>
                            <td className="break-words py-2 text-right tabular-nums">{formatMoney(item.amount, '')}</td>
                        </tr>
                    ))}
                </tbody>
            </table>

            <dl className="space-y-2 border-t border-slate-200 pt-4">
                {totals.map(([label, amount]) => (
                    <div key={label} className="flex justify-between gap-2">
                        <dt>{label}</dt><dd className="text-right tabular-nums">{formatMoney(amount, '')}</dd>
                    </div>
                ))}
                <div className="flex justify-between gap-2 border-t border-slate-200 pt-2 font-semibold">
                    <dt>Net pay</dt><dd className="text-right tabular-nums">{formatMoney(payslip.net_pay, '')}</dd>
                </div>
            </dl>
        </div>
    );
}
