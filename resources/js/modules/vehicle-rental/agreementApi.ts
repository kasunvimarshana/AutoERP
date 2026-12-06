/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { apiClient } from '@/shared/api/apiClient';
import { requestLookup, mapLookupResult } from '@/shared/api/lookupRequest';
import type { ApiCollection, ApiResource } from '@/shared/types/api';
import type { NamedResource } from '@/shared/types/common';
import type { LookupLoadParams, LookupResult } from '@/shared/types/lookup';
import { AGREEMENT_API, PAGE_SIZE, AgreementKind, AgreementAction, AgreementStatus, type Agreement, type AgreementHistory, type AgreementPayload, type AgreementSuccessorPayload } from './agreements';
import type { RentalDocumentBalanceStatus } from './rentalDocumentStatuses';
export { AgreementKind, AgreementAction, AgreementStatus, type Agreement, type AgreementHistory, type AgreementPayload, type AgreementSuccessorPayload };

const url = (kind: AgreementKind) => `${AGREEMENT_API}/${kind}/agreements`;
export const listAgreements = (kind: AgreementKind, page: number, signal?: AbortSignal, search?: string, status?: AgreementStatus | '') =>
    apiClient.get<ApiCollection<Agreement>>(url(kind), {
        params: {
            page,
            per_page: PAGE_SIZE,
            search: search || undefined,
            status: status || undefined,
        },
        signal,
    }).then(r => r.data);
export const getAgreement = (kind: AgreementKind, id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<Agreement>>(`${url(kind)}/${id}`, { signal }).then(r => r.data.data);
export const searchCustomerAgreements = async (params: LookupLoadParams): Promise<LookupResult<NamedResource>> => {
    const result = await requestLookup<Agreement>(url(AgreementKind.Customer), params);
    return mapLookupResult(result, ag => ({
        id: ag.id,
        name: `${ag.reference} — ${ag.party.name}`,
    }));
};
export const searchOwnerAgreements = async (params: LookupLoadParams): Promise<LookupResult<NamedResource>> => {
    const result = await requestLookup<Agreement>(url(AgreementKind.Owner), params);
    return mapLookupResult(result, ag => ({
        id: ag.id,
        name: `${ag.reference} — ${ag.party.name}`,
    }));
};
export const saveAgreement = (kind: AgreementKind, payload: AgreementPayload, id?: number) =>
    (id ? apiClient.put<ApiResource<Agreement>>(`${url(kind)}/${id}`, payload) : apiClient.post<ApiResource<Agreement>>(url(kind), payload)).then(r => r.data.data);
export const createAgreementSuccessor = (kind: AgreementKind, record: Agreement, payload: AgreementSuccessorPayload) =>
    apiClient.post<ApiResource<Agreement>>(`${url(kind)}/${record.id}/successor`, { ...payload, expected_version: record.row_version }).then(r => r.data.data);
export const transitionAgreement = (kind: AgreementKind, record: Agreement, action: AgreementAction, reason?: string) =>
    apiClient.post<ApiResource<Agreement>>(`${url(kind)}/${record.id}/${action}`, { expected_version: record.row_version, reason }).then(r => r.data.data);
export const agreementHistory = (kind: AgreementKind, id: number, page: number, signal?: AbortSignal) =>
    apiClient.get<ApiCollection<AgreementHistory>>(`${url(kind)}/${id}/history`, { params: { page, per_page: PAGE_SIZE }, signal }).then(r => r.data);

export interface AgreementFinancialSummary {
    can_apply_credit: boolean;
    payment_capabilities?: {
        record: boolean;
        allocate: boolean;
        post_deposit: boolean;
        refund: boolean;
        reverse: boolean;
        view: boolean;
    };
    agreement: {
        id: number;
        reference: string;
        kind: string;
        status: string;
        currency: { id: number; code: string };
        party: { id: number; name: string; code: string };
    };
    summary: {
        total_base_charges: string;
        total_usage_charges: string;
        total_allocations: string;
        total_invoiced: string;
        total_credit_notes: string;
        total_debit_notes: string;
        total_paid: string;
        total_credit_allocated: string;
        total_remaining_balance: string;
        total_overpayments: string;
        total_unallocated_credit: string;
        total_unposted_charges: string;
        total_unposted_credits: string;
        total_unapplied_advance?: string | null;
        party_unapplied_advance?: string | null;
        net_account_balance?: string | null;
        net_document_balance?: string;
    };
    base_charges: Array<{
        id: number;
        from: string;
        until: string;
        amount: string;
        voided_at?: string | null;
        invoices: Array<{ id: number; number: string; status: string }>;
    }>;
    usage_charges: Array<{
        id: number;
        component: string;
        from: string;
        until: string;
        amount: string;
        voided_at?: string | null;
        invoices: Array<{ id: number; number: string; status: string }>;
    }>;
    allocations: Array<{
        id: number;
        row_version: number;
        sequence: number;
        allocation_type: string;
        allocation_type_label: string;
        net_amount: string;
        total_amount: string;
        status: string;
        expense: {
            id: number;
            expense_number: string;
            expense_type: string;
            expense_date: string;
            currency_code: string | null;
        };
        invoice?: {
            id: number;
            invoice_number: string;
            status: string;
            balance_status: RentalDocumentBalanceStatus;
        } | null;
    }>;
    documents: Array<{
        id: number;
        invoice_number: string;
        invoice_date: string;
        due_date?: string | null;
        invoice_type: string;
        document_kind: string;
        document_title: string;
        status: string;
        balance_status: RentalDocumentBalanceStatus;
        balance_status_label?: string;
        can_settle: boolean;
        grand_total: string;
        paid_total: string;
        credit_total: string;
        balance_due: string;
        notes?: string | null;
        currency_id: number | null;
        currency_code?: string | null;
        exchange_rate?: string;
    }>;
    deposit?: {
        requirement: string | null;
        net_receipts: string;
        pending_receipts: string;
        unapplied_receipts?: string;
        remaining: string | null;
        receipts_count: number;
        payments?: Array<{
            id: number;
            row_version: number;
            posting_status: string;
            document_status: string;
            payment_number: string;
            unapplied_amount: string;
            total_amount: string;
        }>;
    } | null;
    payments?: AgreementPayment[];
}

export interface AgreementPaymentMethod {
    id: number;
    method_name: string;
    method_type: string;
    amount: string;
    reference?: string | null;
}

export interface AgreementPaymentAllocation {
    id: number;
    invoice_id: number;
    invoice_number: string;
    allocated_amount: string;
    status: string;
}

export interface AgreementPayment {
    id: number;
    payment_number: string;
    payment_date: string;
    payment_type: string;
    direction: string;
    document_status: string;
    posting_status: string;
    total_amount: string;
    currency_id?: number | null;
    currency_code?: string | null;
    source_type?: string | null;
    exchange_rate?: string;
    allocated_amount: string;
    unapplied_amount: string;
    reference_number?: string | null;
    notes?: string | null;
    row_version: number;
    original_payment_id?: number | null;
    can_manage_from_agreement?: boolean;
    methods: AgreementPaymentMethod[];
    allocations: AgreementPaymentAllocation[];
}

export interface RecordRentalPaymentPayload {
    expected_version: number;
    idempotency_key?: string;
    payment_date: string;
    exchange_rate?: string;
    currency_id?: number | null;
    agreement_id?: number | null;
    agreement_reference?: string | null;
    reference_number?: string | null;
    notes?: string | null;
    lines: Array<{
        payment_method_id: number;
        amount: string;
        reference_number?: string | null;
        cash_received_amount?: string | null;
        card_brand?: string | null;
        instrument_direction?: 'received' | 'issued' | null;
        external_bank_name?: string | null;
        external_bank_branch?: string | null;
        instrument_number?: string | null;
        instrument_date?: string | null;
        notes?: string | null;
    }>;
    allocations?: Array<{
        invoice_id: number;
        amount: string;
    }>;
}

export interface AllocateRentalPaymentPayload {
    expected_version: number;
    allocations: Array<{
        invoice_id: number;
        amount: string;
    }>;
    allocation_date?: string;
}

export interface ReverseRentalPaymentPayload {
    expected_version: number;
    reason: string;
    reversal_date?: string;
}

export interface RefundRentalPaymentPayload {
    amount: string;
    payment_method_id: number;
    refund_date?: string;
    exchange_rate?: string;
    reference_number?: string | null;
    external_bank_name?: string | null;
    external_bank_branch?: string | null;
    instrument_number?: string | null;
    instrument_date?: string | null;
    reason?: string | null;
    expected_version: number;
}

export interface PartyOpenDocument {
    id: number;
    invoice_number: string;
    invoice_type: string;
    direction: string;
    status: string;
    invoice_date?: string | null;
    due_date?: string | null;
    currency_id?: number | null;
    currency_code: string | null;
    exchange_rate: string;
    total_amount: string;
    remaining_amount: string;
    balance_due: string;
    agreement_reference?: string | null;
    agreement_id?: number | null;
    vehicle_registration?: string | null;
    vehicle_name?: string | null;
    driver_name?: string | null;
}

export interface PartyOpenDocumentsResponse {
    party: {
        id: number;
        name: string;
        code: string;
        kind: string;
    };
    agreements: Array<{
        id: number;
        reference: string;
        status: string;
        starts_on?: string | null;
        ends_on?: string | null;
    }>;
    summary: {
        total_open_balance: string | null;
        total_documents_count: number;
        active_agreements_count: number;
        party_unapplied_advance: string | null;
        by_currency?: Array<{
            currency_id: number | null;
            total_open_balance: string;
            party_unapplied_advance: string;
        }>;
    };
    documents: PartyOpenDocument[];
}

export const getPartyOpenRentalDocuments = (kind: AgreementKind, partyId: number, signal?: AbortSignal) =>
    apiClient.get<{ data: PartyOpenDocumentsResponse }>(`${AGREEMENT_API}/${kind}/parties/${partyId}/open-documents`, {
        signal,
        params: { settlement_only: true },
    }).then(r => r.data.data);

export const recordPartyRentalPayment = (kind: AgreementKind, partyId: number, payload: RecordRentalPaymentPayload) =>
    apiClient.post<ApiResource<AgreementPayment>>(`${AGREEMENT_API}/${kind}/parties/${partyId}/payments`, payload).then(r => r.data.data);

export const allocatePartyRentalPayment = (kind: AgreementKind, partyId: number, paymentId: number, payload: AllocateRentalPaymentPayload) =>
    apiClient.post<ApiResource<AgreementPayment>>(`${AGREEMENT_API}/${kind}/parties/${partyId}/payments/${paymentId}/allocate`, payload).then(r => r.data.data);

export const listAgreementPayments = (kind: AgreementKind, agreementId: number) =>
    apiClient.get<{ data: AgreementPayment[] }>(`${url(kind)}/${agreementId}/payments`).then(r => r.data.data);

export const recordAgreementPayment = (kind: AgreementKind, agreementId: number, payload: RecordRentalPaymentPayload) =>
    apiClient.post<ApiResource<AgreementPayment>>(`${url(kind)}/${agreementId}/payments`, payload).then(r => r.data.data);

export const allocateAgreementPayment = (kind: AgreementKind, agreementId: number, paymentId: number, payload: AllocateRentalPaymentPayload) =>
    apiClient.post<ApiResource<AgreementPayment>>(`${url(kind)}/${agreementId}/payments/${paymentId}/allocate`, payload).then(r => r.data.data);

export const reverseAgreementPayment = (kind: AgreementKind, agreementId: number, paymentId: number, payload: ReverseRentalPaymentPayload) =>
    apiClient.post<ApiResource<AgreementPayment>>(`${url(kind)}/${agreementId}/payments/${paymentId}/reverse`, payload).then(r => r.data.data);

export const refundAgreementPayment = (kind: AgreementKind, agreementId: number, paymentId: number, payload: RefundRentalPaymentPayload) =>
    apiClient.post<ApiResource<AgreementPayment>>(`${url(kind)}/${agreementId}/payments/${paymentId}/refund`, payload).then(r => r.data.data);

export const getPaymentReceiptPrintUrl = (paymentId: number) => `/api/v1/payments/${paymentId}/receipt/export/print`;

export interface FinancialAdjustmentPayload {
    expected_version: number;
    idempotency_key?: string;
    adjustment_type: 'credit_note' | 'debit_note';
    amount: string;
    reason: string;
    invoice_date: string;
    due_date?: string | null;
    exchange_rate: string;
    target_invoice_id?: number | null;
}

export const getAgreementFinancialSummary = (kind: AgreementKind, id: number, signal?: AbortSignal) =>
    apiClient.get<ApiResource<AgreementFinancialSummary>>(`${url(kind)}/${id}/financial-summary`, { signal }).then(r => r.data.data);

export const createAgreementFinancialAdjustment = (kind: AgreementKind, id: number, payload: FinancialAdjustmentPayload) =>
    apiClient.post<ApiResource<{ id: number; invoice_number: string; status: string }>>(`${url(kind)}/${id}/financial-adjustments`, payload).then(r => r.data.data);


// -------------------------------------------------------------------------
// Two-Stage Invoicing & Billing Cycles
// -------------------------------------------------------------------------

export interface BillingCycleChart {
    id: number;
    billing_cycle_id: number;
    running_chart_id: number;
    vehicle_id: number;
    driver_name_snapshot?: string | null;
    starts_at: string;
    ends_at: string;
    commercial_km: string;
    normal_ot_minutes: number;
    double_ot_minutes: number;
    triple_ot_minutes?: number;
    night_outs: number;
    tolls_amount: string;
    is_replacement: boolean;
    running_chart?: { id: number; reference: string; status: string; driver_name_snapshot?: string | null };
    vehicle?: { id: number; vehicle_number: string; registration_number: string };
}

export interface BillingCycleItem {
    id: number;
    billing_cycle_id: number;
    item_type: 'addition' | 'deduction';
    category: string;
    description: string;
    quantity: string;
    unit_rate: string;
    amount: string;
    vehicle_id?: number | null;
    vehicle_number?: string | null;
    driver_employee_id?: number | null;
    driver_name?: string | null;
    vehicle?: { id: number; vehicle_number: string; registration_number: string } | null;
    driver?: { id: number; display_name: string; employee_number?: string } | null;
}

export interface BillingCycle {
    id: number;
    cycle_number: string;
    customer_agreement_id?: number | null;
    customer_base_charge_id?: number | null;
    owner_agreement_id?: number | null;
    period_from: string;
    period_until: string;
    status: string;
    billing_mode: string;
    finalization_mode: string;
    base_rent_amount: string;
    excess_km_amount: string;
    overtime_amount: string;
    night_out_amount: string;
    tolls_amount: string;
    additions_amount: string;
    deductions_amount: string;
    net_subtotal: string;
    tax_amount: string;
    total_billed_amount: string;
    total_paid_amount: string;
    row_version: number;
    notes?: string | null;
    initial_invoice?: { id: number; invoice_number: string; grand_total: string; status: string } | null;
    final_invoice?: { id: number; invoice_number: string; grand_total: string; status: string } | null;
    supplementary_invoice?: { id: number; invoice_number: string; grand_total: string; status: string } | null;
    charts?: BillingCycleChart[];
    items?: BillingCycleItem[];
    customer_agreement?: { id: number; reference: string; party_name_snapshot: string };
    owner_agreement?: { id: number; reference: string; party_name_snapshot: string };
}

export interface VehicleAttribution {
    vehicle_id: number;
    vehicle_number: string;
    vehicle_label: string;
    is_replacement: boolean;
    charts_count: number;
    custody_days: number;
    total_km: string;
    normal_ot_hours: string;
    double_ot_hours: string;
    triple_ot_hours?: string;
    night_outs: number;
    allocated_base_rent: string;
    allocated_ot_amount: string;
    allocated_night_out_amount: string;
    attributed_additions?: string;
    attributed_deductions?: string;
    subtotal: string;
}

export interface DriverAttribution {
    driver_employee_id?: number | null;
    driver_name: string;
    driver_reference: string;
    charts_count: number;
    total_km: string;
    normal_ot_hours: string;
    normal_ot_amount: string;
    double_ot_hours: string;
    double_ot_amount: string;
    triple_ot_hours?: string;
    triple_ot_amount?: string;
    night_outs: number;
    night_out_amount: string;
    attributed_additions?: string;
    attributed_deductions?: string;
    total_earnings: string;
}

export interface EligibleRunningChart {
    id: number;
    reference: string;
    starts_at: string;
    ends_at: string;
    commercial_km: string;
    normal_ot_minutes: number;
    double_ot_minutes: number;
    triple_ot_minutes?: number;
    night_outs: number;
    driver_name: string;
    driver_reference: string;
    vehicle_id?: number | null;
    vehicle_number: string;
    vehicle_label: string;
    is_replacement: boolean;
    is_attached: boolean;
    is_already_finalized: boolean;
    billing_blocker: string | null;
}

export interface BillingCycleDocumentPreview {
    kind: 'sales' | 'purchase' | 'credit';
    invoice_date: string;
    due_date: string | null;
    period_from?: string | null;
    period_until?: string | null;
    references?: Array<{ label: string; value: string }>;
    charges: string;
    line_allowances: string;
    included_tax: string;
    subtotal_before_tax: string;
    ordinary_tax: string;
    withholding: string;
    grand_total: string;
    lines: Array<{
        line_number: number;
        description: string;
        quantity: string;
        unit: string | null;
        unit_price: string;
        formula: string | null;
        original_amount?: string | null;
        override_reason?: string | null;
        discount_amount: string;
        allowances: Array<{ label: string; amount: string; reason?: string | null }>;
        ordinary_tax: string;
        line_total: string;
    }>;
}

interface BillingCycleDocumentOptions {
    finalization_mode?: string;
    invoice_date?: string;
    due_date?: string | null;
}

export interface BillingCyclePreview {
    cycle_id: number;
    preview_token?: string;
    document_preview_token?: string;
    document_preview?: BillingCycleDocumentPreview | null;
    document_preview_errors?: Record<string, string[]>;
    review_lines?: import('./rentalBillingApi').RentalReviewLine[];
    cycle_number: string;
    status: string;
    period_from: string;
    period_until: string;
    billing_mode: string;
    finalization_mode: string;
    base_rent_amount: string;
    excess_km_amount: string;
    overtime_amount: string;
    night_out_amount: string;
    tolls_amount: string;
    additions_amount: string;
    deductions_amount: string;
    net_subtotal: string;
    tax_amount: string;
    total_billed_amount: string;
    initial_invoice?: { id: number; invoice_number: string; invoice_date?: string; status?: string; grand_total: string; paid_total: string; credit_total?: string; balance_due: string } | null;
    gross_delta_amount: string;
    charts_count: number;
    unattached_chart_count?: number;
    items_count: number;
    vehicle_attributions?: VehicleAttribution[];
    driver_attributions?: DriverAttribution[];
    line_items?: Array<{
        id: number;
        item_type: string;
        category: string;
        description: string;
        quantity: string;
        unit_rate: string;
        amount: string;
    }>;
    reassignments?: Array<{
        id: number;
        type: string;
        occurred_at: string;
        reason: string;
        previous_vehicle?: string | null;
        new_vehicle?: string | null;
        previous_driver?: string | null;
        new_driver?: string | null;
        financial_status: string;
        financial_delta: string;
    }>;
}

export interface ReassignmentRecord {
    id: number;
    reassignment_type: string;
    customer_agreement_id?: number | null;
    vehicle_use_id?: number | null;
    running_chart_id?: number | null;
    previous_vehicle_id?: number | null;
    new_vehicle_id?: number | null;
    previous_vehicle?: { id: number; vehicle_number: string; registration_number: string } | null;
    new_vehicle?: { id: number; vehicle_number: string; registration_number: string } | null;
    previous_driver_employee_id?: number | null;
    new_driver_employee_id?: number | null;
    previous_driver?: { id: number; display_name: string; employee_number: string } | null;
    new_driver?: { id: number; display_name: string; employee_number: string } | null;
    financial_status: string;
    financial_delta_amount: string;
    reason: string;
    occurred_at: string;
    previous_owner_agreement?: { currency_code_snapshot: string } | null;
    user?: { first_name: string; last_name: string } | null;
}

export const listBillingCycles = (agreementId?: number, kind?: string, page = 1) =>
    apiClient.get<ApiCollection<BillingCycle>>(`${AGREEMENT_API}/billing-cycles`, {
        params: { agreement_id: agreementId, kind, page, per_page: PAGE_SIZE },
    }).then(r => r.data);

export const createBillingCycle = (kind: AgreementKind, agreementId: number, payload: {
    period_from: string;
    period_until: string;
    billing_mode?: string;
    finalization_mode?: string;
    issue_initial_invoice?: boolean;
    use_existing_base_invoice?: boolean;
    exchange_rate?: string;
    invoice_date?: string;
    due_date?: string | null;
    notes?: string;
}) =>
    apiClient.post<ApiResource<BillingCycle>>(`${AGREEMENT_API}/${kind}/agreements/${agreementId}/billing-cycles`, payload).then(r => r.data.data);

export const getBillingCycle = (cycleId: number) =>
    apiClient.get<ApiResource<BillingCycle>>(`${AGREEMENT_API}/billing-cycles/${cycleId}`).then(r => r.data.data);

export const attachCycleCharts = (cycleId: number, chartIds: number[], expectedVersion: number) =>
    apiClient.post<ApiResource<BillingCycle>>(`${AGREEMENT_API}/billing-cycles/${cycleId}/charts`, {
        chart_ids: chartIds,
        expected_version: expectedVersion,
    }).then(r => r.data.data);

export const getEligibleCycleCharts = (cycleId: number) =>
    apiClient.get<{ data: EligibleRunningChart[] }>(`${AGREEMENT_API}/billing-cycles/${cycleId}/eligible-charts`).then(r => r.data.data);

export const getBillingCycleExportUrl = (cycleId: number, format: 'pdf' | 'print' | 'html') =>
    `${AGREEMENT_API}/billing-cycles/${cycleId}/export/${format}`;

export const addCycleItem = (cycleId: number, payload: {
    item_type: 'addition' | 'deduction';
    category: string;
    description: string;
    quantity: string;
    unit_rate: string;
    vehicle_id?: number | null;
    driver_employee_id?: number | null;
} | {
    adjustment_target: string;
    replacement_amount: string;
    description: string;
}, expectedVersion: number) =>
    apiClient.post<ApiResource<BillingCycleItem>>(`${AGREEMENT_API}/billing-cycles/${cycleId}/items`, {
        ...payload,
        expected_version: expectedVersion,
    }).then(r => r.data.data);

export const removeCycleItem = (cycleId: number, itemId: number, expectedVersion: number) =>
    apiClient.delete(`${AGREEMENT_API}/billing-cycles/${cycleId}/items/${itemId}`, {
        params: { expected_version: expectedVersion },
    });

export const previewCycleFinal = (
    cycleId: number,
    choices: import('./rentalBillingApi').RentalLineChoice[] = [],
    document?: BillingCycleDocumentOptions,
) => {
    const url = `${AGREEMENT_API}/billing-cycles/${cycleId}/preview`;
    const request = choices.length || document
        ? apiClient.post<ApiResource<BillingCyclePreview>>(url, { ...document, line_choices: choices })
        : apiClient.get<ApiResource<BillingCyclePreview>>(url);
    return request.then(r => r.data.data);
};

export const finalizeBillingCycle = (cycleId: number, payload: BillingCycleDocumentOptions & {
    preview_token?: string;
    document_preview_token?: string;
    line_choices?: import('./rentalBillingApi').RentalLineChoice[];
}, expectedVersion: number) =>
    apiClient.post<ApiResource<BillingCycle>>(`${AGREEMENT_API}/billing-cycles/${cycleId}/finalize`, {
        ...payload,
        expected_version: expectedVersion,
    }).then(r => r.data.data);

export const cancelBillingCycle = (cycleId: number, expectedVersion: number, reason?: string) =>
    apiClient.post<ApiResource<BillingCycle>>(`${AGREEMENT_API}/billing-cycles/${cycleId}/cancel`, {
        expected_version: expectedVersion,
        reason,
    }).then(r => r.data.data);

export const reassignRunningChartDriver = (chartId: number, driverEmployeeId: number, reason: string, expectedVersion: number) =>
    apiClient.post<ApiResource<ReassignmentRecord>>(`${AGREEMENT_API}/running-charts/${chartId}/reassign-driver`, {
        driver_employee_id: driverEmployeeId,
        reason,
        expected_version: expectedVersion,
    }).then(r => r.data.data);

export const reassignVehicleUseDriver = (useId: number, payload: {
    driver_employee_id: number;
    effective_at?: string;
    reason: string;
}, expectedVersion: number) =>
    apiClient.post<ApiResource<ReassignmentRecord>>(`${AGREEMENT_API}/vehicle-uses/${useId}/reassign-driver`, {
        ...payload,
        expected_version: expectedVersion,
    }).then(r => r.data.data);

export const replaceVehicleUse = (useId: number, payload: {
    new_vehicle_id: number;
    new_owner_agreement_id?: number | null;
    cutover_at: string;
    return_odometer: string;
    new_handover_odometer: string;
    reason: string;
}, expectedVersion: number) =>
    apiClient.post<ApiResource<ReassignmentRecord>>(`${AGREEMENT_API}/vehicle-uses/${useId}/replace-vehicle`, {
        ...payload,
        expected_version: expectedVersion,
    }).then(r => r.data.data);

export const listReassignments = (customerAgreementId: number, page: number, signal?: AbortSignal) =>
    apiClient.get<ApiCollection<ReassignmentRecord>>(`${AGREEMENT_API}/reassignments`, {
        params: { customer_agreement_id: customerAgreementId, page, per_page: PAGE_SIZE },
        signal,
    }).then(r => r.data);

export const generateOwnerSettlementBill = (payload: {
    owner_agreement_id: number;
    expected_version?: number;
    preview_token?: string;
    start_date: string;
    end_date: string;
    wht_rate?: number | string;
    invoice_date?: string;
    due_date?: string | null;
    exchange_rate?: string;
    line_overrides?: import('./rentalBillingApi').OwnerBillLineOverride[];
    line_choices?: import('./rentalBillingApi').RentalLineChoice[];
}) =>
    apiClient.post<ApiResource<{ id: number; invoice_number: string }>>(`${AGREEMENT_API}/owner-settlement-bill`, payload).then(r => r.data.data);

// -------------------------------------------------------------------------
// Agreement Adjustments
// -------------------------------------------------------------------------

export interface AgreementAdjustmentItem {
    id: number;
    row_version: number;
    reference: string;
    customer_agreement_id?: number | null;
    owner_agreement_id?: number | null;
    invoice_id?: number | null;
    adjustment_type: 'credit_note' | 'debit_note';
    adjustment_type_label: string;
    category: string;
    category_label: string;
    status: string;
    amount: string;
    original_amount: string;
    tax_amount: string;
    reason: string;
    customer_agreement?: { id: number; reference: string; party_name?: string } | null;
    owner_agreement?: { id: number; reference: string; party_name?: string } | null;
    invoice?: { id: number; invoice_number: string; status: string } | null;
    authorized_by?: { id: number; name: string } | null;
    authorized_at?: string | null;
    created_at?: string;
    updated_at?: string;
    history?: Array<{
        id: number;
        from_status: string;
        to_status: string;
        reason: string;
        user?: { id: number; name: string } | null;
        created_at: string;
    }>;
}

export const listAgreementAdjustments = (params?: { agreement_id?: number; kind?: 'customer' | 'owner'; status?: string; search?: string; page?: number; per_page?: number }) =>
    apiClient.get<ApiCollection<AgreementAdjustmentItem>>(`${AGREEMENT_API}/adjustments`, { params }).then(r => r.data);

export const getAgreementAdjustment = (adjustmentId: number) =>
    apiClient.get<ApiResource<AgreementAdjustmentItem>>(`${AGREEMENT_API}/adjustments/${adjustmentId}`).then(r => r.data.data);

export const createAgreementAdjustment = (payload: {
    customer_agreement_id?: number | null;
    owner_agreement_id?: number | null;
    invoice_id?: number | null;
    adjustment_type: 'credit_note' | 'debit_note';
    category: string;
    amount: string;
    reason: string;
}) =>
    apiClient.post<ApiResource<AgreementAdjustmentItem>>(`${AGREEMENT_API}/adjustments`, payload).then(r => r.data.data);

export const voidAgreementAdjustment = (adjustmentId: number, expectedVersion: number, reason: string) =>
    apiClient.post<ApiResource<AgreementAdjustmentItem>>(`${AGREEMENT_API}/adjustments/${adjustmentId}/void`, {
        expected_version: expectedVersion,
        reason,
    }).then(r => r.data.data);
