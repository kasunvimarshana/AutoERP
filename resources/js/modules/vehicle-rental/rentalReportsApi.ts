/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { apiClient } from '@/shared/api/apiClient';
import type { VehicleStatus } from '@/modules/vehicle/vehicleTypes';
import { exportReportBlob } from '@/shared/utils/reportExport';

export const RENTAL_REPORTS_PATH = '/vehicle-rental/reports';
export const RENTAL_REPORTS_PERMISSION = 'vehicle-rental.reports.view';

export interface ReportHeader {
    company_name: string;
    report_title: string;
    duration: string;
    start_date: string;
    end_date: string;
    report_date: string;
}

export interface ReportFooter {
    software_provider: string;
}

// 1. Fleet Utilization Report
export interface FleetUtilizationReportParams {
    start_date: string;
    end_date: string;
    ownership_type?: 'all' | 'company' | 'owner_leased';
    custody_status?: 'all' | 'in_custody' | 'planned' | 'available';
    vehicle_id?: number | null;
}

export interface FleetUtilizationReportData {
    header: ReportHeader & { status_at: string; status_at_label: string };
    filters: { ownership_type: string; custody_status: string };
    summary: {
        total_vehicles: number;
        company_owned_count: number;
        owner_leased_count: number;
        unverified_supply_count: number;
        in_custody_count: number;
        available_count: number;
        planned_count: number;
        average_utilization_rate: number | null;
        supply_days: number;
        covered_custody_days: number;
        uncovered_custody_days: number;
        total_distance_km: number;
    };
    rows: Array<{
        vehicle_id: number;
        registration_number: string;
        vehicle_make_model: string;
        ownership_type: string;
        owner_name: string;
        owner_agreement_number: string;
        custody_status: string;
        status_key: string;
        current_customer: string;
        current_agreement: string;
        current_driver: string;
        current_odometer: string;
        period_distance_km: number;
        days_in_custody: number;
        utilization_rate: number | null;
        supply_days: number;
        covered_custody_days: number;
    }>;
    footer: ReportFooter;
}

export const fetchFleetUtilizationReport = (params: FleetUtilizationReportParams, signal?: AbortSignal) =>
    apiClient.get<FleetUtilizationReportData>('/api/v1/vehicle-rental/reports/fleet-utilization', { params, signal }).then(r => r.data);

export const getFleetUtilizationReportExportUrl = (params: FleetUtilizationReportParams, format: 'pdf' | 'print' | 'html') => {
    const query = new URLSearchParams({
        start_date: params.start_date,
        end_date: params.end_date,
        ...(params.ownership_type ? { ownership_type: params.ownership_type } : {}),
        ...(params.custody_status ? { custody_status: params.custody_status } : {}),
        ...(params.vehicle_id ? { vehicle_id: String(params.vehicle_id) } : {}),
    });
    return `/api/v1/vehicle-rental/reports/fleet-utilization/export/${format}?${query.toString()}`;
};

export interface RentalPeriodFilters {
    start_date: string;
    end_date: string;
    page?: number;
}

export interface RentalFinancialReportData {
    header: ReportHeader;
    description: string;
    tables: Array<{ title: string; columns: string[]; numeric: boolean[]; rows: Array<Array<string | number>> }>;
    pagination?: { page: number; per_page: number; total: number };
}

export interface RentalWorkReportParams extends RentalPeriodFilters {
    include_earlier?: 0 | 1;
    unfinished_only?: 0 | 1;
}

export const fetchRentalWorkReport = (report: string, params: RentalWorkReportParams, signal?: AbortSignal) =>
    apiClient.get<RentalFinancialReportData>(`/api/v1/vehicle-rental/reports/work/${report}`, { params, signal }).then(r => r.data);

export interface RentalRevenueReportParams extends RentalPeriodFilters {
    customer_id?: number;
    agreement_id?: number;
    report_type: 'summary' | 'invoice_listing';
}

export interface OwnerDisbursementReportParams extends RentalPeriodFilters {
    supplier_id?: number;
    owner_agreement_id?: number;
    vehicle_id?: number;
    report_type: 'summary' | 'wht_ledger' | 'statement_detail_1' | 'statement_detail_2' | 'owner_statement' | 'vehicle_statement';
}

export interface VehicleProfitabilityReportParams extends RentalPeriodFilters {
    ownership_type: 'all' | 'company' | 'owner_leased';
    vehicle_id?: number;
}

export interface RentalReconciliationReportParams extends RentalPeriodFilters {
    direction?: 'inbound' | 'outbound';
    exceptions_only?: 1;
}

export type OwnerDisbursementReportData = RentalFinancialReportData;

export const fetchRentalRevenueReport = (params: RentalRevenueReportParams, signal?: AbortSignal) =>
    apiClient.get<RentalFinancialReportData>('/api/v1/vehicle-rental/reports/rental-revenue', { params, signal }).then(r => r.data);

export const fetchOwnerDisbursementReport = (params: OwnerDisbursementReportParams, signal?: AbortSignal) =>
    apiClient.get<RentalFinancialReportData>('/api/v1/vehicle-rental/reports/owner-disbursements', { params, signal }).then(r => r.data);

export const fetchVehicleProfitabilityReport = (params: VehicleProfitabilityReportParams, signal?: AbortSignal) =>
    apiClient.get<RentalFinancialReportData>('/api/v1/vehicle-rental/reports/vehicle-profitability', { params, signal }).then(r => r.data);

export const fetchRentalReconciliationReport = (params: RentalReconciliationReportParams, signal?: AbortSignal) =>
    apiClient.get<RentalFinancialReportData>('/api/v1/vehicle-rental/reports/reconciliation', { params, signal }).then(r => r.data);

// 5. Rental Incident Report
export interface RentalIncidentReportParams {
    start_date: string;
    end_date: string;
    incident_type?: string;
    status?: string;
    vehicle_id?: number | null;
}

export interface RentalIncidentReportData {
    header: ReportHeader;
    filters: { incident_type: string | null; status: string | null; vehicle_id: number | null };
    summary: {
        total_incidents: number;
        recorded_count: number;
        confirmed_count: number;
        rejected_count: number;
        type_breakdown: Record<string, number>;
    };
    rows: Array<{
        incident_id: number;
        reference: string;
        occurred_on: string;
        vehicle_number: string;
        customer_name: string;
        agreement_reference: string;
        incident_type: string;
        status: string;
        status_key: 'recorded' | 'confirmed' | 'rejected';
        evidence_reference: string;
        description: string;
        attachment_count: number;
        reviewed_at: string;
    }>;
    footer: ReportFooter;
}

export const fetchRentalIncidentReport = (params: RentalIncidentReportParams, signal?: AbortSignal) =>
    apiClient.get<RentalIncidentReportData>('/api/v1/vehicle-rental/reports/incidents-summary', { params, signal }).then(r => r.data);

export const getRentalIncidentReportExportUrl = (params: RentalIncidentReportParams, format: 'pdf' | 'print' | 'html') => {
    const query = new URLSearchParams({
        start_date: params.start_date,
        end_date: params.end_date,
        ...(params.incident_type ? { incident_type: params.incident_type } : {}),
        ...(params.status ? { status: params.status } : {}),
        ...(params.vehicle_id ? { vehicle_id: String(params.vehicle_id) } : {}),
    });
    return `/api/v1/vehicle-rental/reports/incidents-summary/export/${format}?${query.toString()}`;
};

// 6. Vehicle Revenue License Expiry Report (pmcrelicence.frx)
export interface VehicleRevenueLicenseReportParams {
    start_date?: string;
    end_date?: string;
    status?: 'all' | 'expired' | 'expiring_soon' | 'active' | 'missing';
    evidence?: 'document' | 'legacy' | 'missing_expiry' | 'invalid_dates' | 'future_issue' | 'inactive' | 'no_record';
    ownership_type?: 'company' | 'owner_leased' | 'unverified';
    vehicle_status?: VehicleStatus;
    warning_days?: number | string;
    search?: string;
    vehicle_id?: number | null;
    page?: number;
}

export interface VehicleRevenueLicenseReportData {
    header: {
        company_name: string;
        system_title: string;
        report_title: string;
        period_description: string;
        filter_summary: string[];
        start_date: string | null;
        end_date: string | null;
        as_of_date: string;
        warning_days: number;
        generated_at: string;
    };
    summary: {
        total_vehicles: number;
        expired_count: number;
        expiring_soon_count: number;
        active_count: number;
        missing_count: number;
    };
    data: Array<{
        vehicle_id: number;
        vehicle_no: string;
        fleet_number: string;
        vehicle_status: string;
        owner_name: string;
        owner_agreement: string | null;
        ownership_records: string[];
        ownership_type: string;
        issued_date: string | null;
        expire_date: string;
        raw_expire_date: string | null;
        recorded_expire_date: string | null;
        days_remaining: number | null;
        days_remaining_label: string;
        document_number: string;
        status: Exclude<NonNullable<VehicleRevenueLicenseReportParams['status']>, 'all'>;
        status_label: string;
        document_status: string | null;
        evidence: NonNullable<VehicleRevenueLicenseReportParams['evidence']>;
        evidence_label: string;
    }>;
    pagination: { page: number; per_page: number; total: number } | null;
}

export const fetchVehicleRevenueLicenseReport = (params: VehicleRevenueLicenseReportParams, signal?: AbortSignal) =>
    apiClient.get<VehicleRevenueLicenseReportData>('/api/v1/vehicle-rental/reports/revenue-licenses', { params, signal }).then(r => r.data);

export const fetchVehicleInsuranceExpiryReport = (params: VehicleRevenueLicenseReportParams, signal?: AbortSignal) =>
    apiClient.get<VehicleRevenueLicenseReportData>('/api/v1/vehicle-rental/reports/insurance-expiry', { params, signal }).then(r => r.data);

export const getVehicleRevenueLicenseReportExportUrl = (params: VehicleRevenueLicenseReportParams, format: 'pdf' | 'print' | 'html') => {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
        if (key !== 'page' && value != null && value !== '') query.set(key, String(value));
    }
    return `/api/v1/vehicle-rental/reports/revenue-licenses/export/${format}?${query.toString()}`;
};

// 7. Lessee Outstanding Age Analysis Report (pmdebinv5.frx)
export interface LesseeOutstandingReportParams {
    as_of_date?: string;
    customer_id?: number | null;
    agreement_id?: number | null;
    aging_bucket?: 'all' | '0_30' | '31_60' | '61_90' | '90_plus';
}

export interface LesseeOutstandingReportData {
    header: {
        company_name: string;
        system_title: string;
        report_title: string;
        as_of_date: string;
        report_today: string;
        generated_at: string;
    };
    summary: {
        total_lessees_count: number;
        total_invoices_count: number;
        grand_total_original_amount: string | null;
        grand_total_balance_amount: string | null;
        by_currency: Array<{
            currency_code: string;
            original_amount: string;
            balance_amount: string;
            buckets: Record<'0_30' | '31_60' | '61_90' | '90_plus', string>;
        }>;
    };
    groups: Array<{
        customer_id: number;
        currency_code: string;
        lessee_code: string;
        lessee_name: string;
        phone: string;
        contact_person: string;
        subtotal_original_amount: string;
        subtotal_balance_amount: string;
        invoices: Array<{
            invoice_id: number;
            txn_type: string;
            invoice_date: string;
            raw_invoice_date: string;
            due_date: string | null;
            invoice_number: string;
            agreement_duration: string;
            agreement_reference: string;
            vehicle_no: string;
            original_amount: string;
            balance_amount: string;
            age_days: number;
        }>;
    }>;
}

export const fetchLesseeOutstandingReport = (params: LesseeOutstandingReportParams, signal?: AbortSignal) =>
    apiClient.get<LesseeOutstandingReportData>('/api/v1/vehicle-rental/reports/lessee-outstanding', { params, signal }).then(r => r.data);

export const getLesseeOutstandingReportExportUrl = (params: LesseeOutstandingReportParams, format: 'pdf' | 'print' | 'html') => {
    const query = new URLSearchParams({
        ...(params.as_of_date ? { as_of_date: params.as_of_date } : {}),
        ...(params.customer_id ? { customer_id: String(params.customer_id) } : {}),
        ...(params.agreement_id ? { agreement_id: String(params.agreement_id) } : {}),
        ...(params.aging_bucket ? { aging_bucket: params.aging_bucket } : {}),
    });
    return `/api/v1/vehicle-rental/reports/lessee-outstanding/export/${format}?${query.toString()}`;
};

export const exportRentalReport = (
    endpoint: string,
    params: Record<string, unknown>,
    format: 'pdf' | 'print' | 'html',
    previewWindow?: Window | null,
    filename?: string,
) => {
    return exportReportBlob({
        url: `/api/v1/vehicle-rental/reports/${endpoint}/export/${format}`,
        params,
        format,
        previewWindow,
        filename,
    });
};
