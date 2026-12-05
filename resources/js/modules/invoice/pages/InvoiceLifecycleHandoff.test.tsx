/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

function sourceFile(path: string): string {
    return readFileSync(resolve(process.cwd(), path), 'utf8');
}

describe('invoice lifecycle handoff', () => {
    it('exposes row-version-aware invoice lifecycle commands from the detail workspace', () => {
        const api = sourceFile('resources/js/modules/invoice/invoiceApi.ts');
        const detail = sourceFile('resources/js/modules/invoice/pages/InvoiceDetailPage.tsx');

        expect(api).toContain('expected_version: expectedVersion');
        expect(api).toContain('approveInvoice');
        expect(api).toContain('postInvoice');
        expect(api).toContain('cancelInvoice');
        expect(detail).toContain('hasInvoicePermission(auth, invoicePermissions.approve)');
        expect(detail).toContain('hasInvoicePermission(auth, invoicePermissions.post)');
        expect(detail).toContain('hasInvoicePermission(auth, invoicePermissions.cancel)');
        expect(detail).toContain('await approveInvoice(id, value.row_version)');
        expect(detail).toContain('await postInvoice(id, value.row_version)');
        expect(detail).toContain("await cancelInvoice(id, value.row_version, reason ?? '')");
    });

    it('hands posted vehicle service invoices back to the vehicle-service payment workflow', () => {
        const detail = sourceFile('resources/js/modules/invoice/pages/InvoiceDetailPage.tsx');
        const invoiceCreate = sourceFile('resources/js/modules/vehicle-service/pages/VehicleServiceInvoiceCreatePage.tsx');
        const controller = sourceFile('app/Modules/Invoice/Http/Controllers/InvoiceController.php');
        const types = sourceFile('resources/js/modules/invoice/invoiceTypes.ts');

        expect(invoiceCreate).toContain('`/invoices/${invoiceId}?from=vehicle-service&job_id=${jobId}`');
        expect(controller).toContain("->with(['lines', 'sources', 'postingPlan'])");
        expect(types).toContain('source_id: number;');
        expect(types).toContain('sources?: InvoiceSource[];');
        expect(detail).toContain("const vehicleServiceSource = (value.sources ?? []).find((source) => source.source_type === 'vehicle_service_job');");
        expect(detail).toContain("hasPermission(auth, vehicleServicePermissions.paymentsCreate)");
        expect(detail).toContain("const isServiceInvoice = value.invoice_type === 'service' && value.direction === 'outbound';");
        expect(detail).toContain('const canSettleServiceInvoice = hasVehicleServiceJobContext');
        expect(detail).toContain('Pay this invoice');
        expect(detail).toContain('to={`/vehicle-service/jobs/${vehicleServiceJobId}/payment?invoice_id=${id}`}');
    });

    it('hands fresh rental invoices to the generic Payment-owned settlement workflow', () => {
        const detail = sourceFile('resources/js/modules/invoice/pages/InvoiceDetailPage.tsx');
        const payment = sourceFile('resources/js/modules/payment/pages/PaymentEntryPage.tsx');

        expect(detail).toContain("'vehicle_rental_customer_base_charge'");
        expect(detail).toContain("'vehicle_rental_owner_base_charge'");
        expect(detail).toContain("'vehicle_rental_customer_usage_charge'");
        expect(detail).toContain("'vehicle_rental_owner_usage_charge'");
        expect(detail).toContain('hasPaymentPermission(auth, paymentPermissions.create)');
        expect(detail).toContain('to={`/payments/create?invoice_id=${id}`}');
        expect(detail).toContain("value.direction === 'outbound' ? 'Draft customer receipt' : 'Draft owner payment'");
        expect(payment).toContain("searchParams.get('invoice_id')");
        expect(payment).toContain('PAYMENT_TYPE_CUSTOMER_RECEIPT');
        expect(payment).toContain('PAYMENT_TYPE_SUPPLIER_PAYMENT');
    });

    it('derives supplier invoice context from the Purchase-owned route', () => {
        const detail = sourceFile('resources/js/modules/invoice/pages/InvoiceDetailPage.tsx');

        expect(detail).toContain("location.pathname.startsWith('/purchase/invoices/')");
        expect(detail).toContain('to="/purchase/invoices"');
        expect(detail).not.toContain("searchParams.get('from') === 'purchase'");
    });

    it('keeps invoices from retired source modules read-only', () => {
        const detail = sourceFile('resources/js/modules/invoice/pages/InvoiceDetailPage.tsx');

        expect(detail).toContain("const retiredSourceInvoiceTypes = new Set(['rental', 'vehicle_finance'])");
        expect(detail).toContain('!isRetiredSourceInvoice && value.status');
        expect(detail).toContain('This historical invoice is read-only because its source module has been retired.');
    });
});
