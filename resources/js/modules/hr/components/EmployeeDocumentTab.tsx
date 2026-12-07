/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { Button } from '@/shared/components/Button';
import { exportDocument } from '@/shared/utils/reportExport';
import { documentApi } from '../hrApi';
import type { EmployeeDocument, EmployeeDocumentPayload } from '../hrTypes';
import { SimpleEmployeeRelationTab } from './SimpleEmployeeRelationTab';

const documentDefaults: EmployeeDocumentPayload = {
    document_type: 'id_document',
    document_number: '',
    issued_date: '',
    expiry_date: '',
    status: 'pending',
    notes: '',
    file: null,
};

export function EmployeeDocumentTab({ employeeId }: { employeeId: number }) {
    return (
        <SimpleEmployeeRelationTab<EmployeeDocument, EmployeeDocumentPayload>
            employeeId={employeeId}
            title="Document"
            api={documentApi}
            defaults={documentDefaults}
            tableFields={['document_type', 'document_number', 'expiry_date', 'status']}
            fields={[
                { key: 'document_type', label: 'Type', type: 'select', options: ['id_document', 'contract', 'certification', 'license', 'medical', 'employment_letter', 'other'] },
                { key: 'document_number', label: 'Number' },
                { key: 'issued_date', label: 'Issued date', type: 'date' },
                { key: 'expiry_date', label: 'Expiry date', type: 'date' },
                { key: 'file', label: 'Document file', type: 'file', accept: '.pdf,.jpg,.jpeg,.png', hint: 'PDF, JPEG, or PNG, up to 10 MB. Leave blank to keep an existing file.' },
                { key: 'status', label: 'Status', type: 'select', options: ['active', 'expired', 'revoked', 'pending'] },
                { key: 'notes', label: 'Notes' },
            ]}
            rowAction={(row) => row.can_download_file && (
                <Button size="sm" variant="ghost" onClick={() => exportDocument(documentApi.downloadUrl(employeeId, row.id), 'bin')}>Download</Button>
            )}
        />
    );
}
