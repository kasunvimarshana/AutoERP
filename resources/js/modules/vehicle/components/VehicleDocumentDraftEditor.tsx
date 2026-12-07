/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 * Phone: +94713525253
 */

import { fieldError, type ApiError } from '@/shared/api/apiError';
import { Input } from '@/shared/components/Input';
import { Select } from '@/shared/components/Select';
import type { VehicleDocumentPayload, VehicleDocumentStatus } from '../vehicleTypes';

const documentKinds = [
    { type: 'insurance', label: 'Insurance', reference: 'Policy number' },
    { type: 'revenue_license', label: 'Revenue licence', reference: 'Licence number' },
] as const;

const statuses = [
    { value: 'pending', label: 'Pending' },
    { value: 'active', label: 'Active' },
    { value: 'expired', label: 'Expired' },
    { value: 'revoked', label: 'Revoked' },
];

export function VehicleDocumentDraftEditor({ documents, onChange, error }: {
    documents: VehicleDocumentPayload[];
    onChange: (documents: VehicleDocumentPayload[]) => void;
    error: ApiError | null;
}) {
    return <div className="mt-4 space-y-4">
        {documentKinds.map(({ type, label, reference }) => {
            const index = documents.findIndex(document => document.document_type === type);
            const record: VehicleDocumentPayload = documents[index] ?? { document_type: type, status: 'pending' };
            const update = (patch: Partial<VehicleDocumentPayload>) => {
                const next = { ...record, ...patch };
                const hasEvidence = next.document_number?.trim() || next.issued_date || next.expiry_date || next.file || next.status !== 'pending';
                if (!hasEvidence) {
                    onChange(documents.filter(document => document.document_type !== type));
                } else if (index === -1) {
                    onChange([...documents, next]);
                } else {
                    onChange(documents.map((document, position) => position === index ? next : document));
                }
            };
            const issue = (field: string) => index === -1 ? undefined : fieldError(error, `documents.${index}.${field}`);

            return <fieldset key={type} className="grid gap-3 rounded-lg border border-slate-200 p-3 md:grid-cols-3">
                <legend className="px-1 font-medium text-slate-800">{label}</legend>
                <Input label={reference} value={record.document_number ?? ''} error={issue('document_number')}
                    onChange={event => update({ document_number: event.target.value })} />
                <Input label={`${label} issue date`} type="date" max={record.expiry_date || undefined} value={record.issued_date ?? ''}
                    error={issue('issued_date')} onChange={event => update({ issued_date: event.target.value })} />
                <Input label={`${label} expiry date`} type="date" min={record.issued_date || undefined} value={record.expiry_date ?? ''}
                    error={issue('expiry_date')} onChange={event => update({ expiry_date: event.target.value })} />
                <Select label={`${label} status`} options={statuses} value={record.status} error={issue('status')}
                    onChange={event => update({ status: event.target.value as VehicleDocumentStatus })} />
                <Input label={`${label} file`} type="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" error={issue('file')}
                    onChange={event => update({ file: event.target.files?.[0] ?? null })} />
            </fieldset>;
        })}
    </div>;
}
