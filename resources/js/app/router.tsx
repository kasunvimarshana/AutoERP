/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

import { USE_PERMISSION, USE_REGISTER_PATH } from '@/modules/vehicle-rental/vehicleUse';
import { CHART_PERMISSION, CHART_REGISTER_PATH } from '@/modules/vehicle-rental/runningCharts';
import { INCIDENT_PERMISSION, INCIDENT_REGISTER_PATH } from '@/modules/vehicle-rental/incidentEvidence';
import { RESERVATION_PERMISSION, RESERVATION_REGISTER_PATH } from '@/modules/vehicle-rental/reservationApi';
import { FINANCE_PERMISSION, FINANCE_REGISTER_PATH } from '@/modules/vehicle-rental/vehicleFinanceApi';
import { EXPENSE_PERMISSION, EXPENSE_REGISTER_PATH } from '@/modules/vehicle-rental/rentalExpenseApi';
import { RENTAL_REPORTS_PATH, RENTAL_REPORTS_PERMISSION } from '@/modules/vehicle-rental/rentalReportsApi';
import { DASHBOARD_PATH as RENTAL_DASHBOARD_PATH, DASHBOARD_PERMISSION as RENTAL_DASHBOARD_PERMISSION } from '@/modules/vehicle-rental/rentalDashboardApi';
import { AgreementKind, agreementPermissions } from '@/modules/vehicle-rental/agreements';
import { lazy } from "react";
import { Route, RouterProvider, createBrowserRouter, createRoutesFromElements } from "react-router-dom";
import { AppLayout } from "./layout/AppLayout";
import { PlatformLayout } from "./layout/PlatformLayout";
import { PositiveIntegerRouteParamsBoundary } from "./routing/PositiveIntegerRouteParamsBoundary";
import { DASHBOARD_PATH, PLATFORM_HOME_PATH } from "./routePaths";
import { ProtectedRoute } from "@/modules/auth/ProtectedRoute";
import { TenantRoute } from "@/modules/auth/TenantRoute";
import { TenantEntitlementRoute } from "@/modules/auth/TenantEntitlementRoute";
import { AuthenticatedHomeRedirect } from "@/modules/auth/AuthenticatedHomeRedirect";
import { PlatformOperatorRoute } from "@/modules/auth/PlatformOperatorRoute";
import { PermissionRoute } from "@/modules/auth/PermissionRoute";
import { PLATFORM_PERMISSION } from "./access/platformPermissions";
import { RouteErrorPage } from "./errors/RouteErrorPage";
import { tenantPermissions } from "@/modules/tenant/tenantPermissions";
import { expensePermissions } from "@/modules/expense/expensePermissions";
import { inventoryPermissions } from "@/modules/inventory/inventoryPermissions";
import { invoicePermissions } from "@/modules/invoice/invoicePermissions";

const LoginPage = lazy(() => import("@/modules/auth/LoginPage"));
const AuditLogListPage = lazy(() => import("@/modules/audit/AuditLogListPage"));
const AuditLogDetailPage = lazy(() => import("@/modules/audit/AuditLogDetailPage"));
const DashboardPage = lazy(() => import("@/modules/dashboard/DashboardPage"));
const AccessOverviewPage = lazy(
    () => import("@/modules/access/AccessOverviewPage"),
);
const UserListPage = lazy(() => import("@/modules/access/UserListPage"));
const CreateUserPage = lazy(() => import("@/modules/access/CreateUserPage"));
const UserEditPage = lazy(() => import("@/modules/access/UserEditPage"));
const UserDetailPage = lazy(() => import("@/modules/access/UserDetailPage"));
const RoleListPage = lazy(() => import("@/modules/access/RoleListPage"));
const RoleCreatePage = lazy(() => import("@/modules/access/RoleCreatePage"));
const RoleEditPage = lazy(() => import("@/modules/access/RoleEditPage"));
const RoleDetailPage = lazy(() => import("@/modules/access/RoleDetailPage"));
const PermissionCataloguePage = lazy(
    () => import("@/modules/access/PermissionCataloguePage"),
);
const SettingsPage = lazy(() => import("@/modules/settings/SettingsPage"));
const QuickAccessSettingsPage = lazy(() => import("@/modules/settings/QuickAccessSettingsPage"));
const OrganizationUnitManagementPage = lazy(() => import("@/modules/organization-unit/OrganizationUnitManagementPage"));
const ReferenceDataPage = lazy(() => import("@/modules/reference-data/ReferenceDataPage"));
const TenantWorkspacePage = lazy(() => import("@/modules/tenant/TenantWorkspacePage"));
const PlatformTenantsPage = lazy(() => import("@/modules/tenant/PlatformTenantsPage"));
const TenantPlansPage = lazy(() => import("@/modules/tenant/TenantPlansPage"));
const PlatformOperatorsPage = lazy(() => import("@/modules/platform-administration/PlatformOperatorsPage"));
const PlatformSecurityPage = lazy(() => import("@/modules/platform-administration/PlatformSecurityPage"));
const PlatformAuditPage = lazy(() => import("@/modules/platform-administration/PlatformAuditPage"));
const PlatformAuditDetailPage = lazy(() => import("@/modules/platform-administration/PlatformAuditDetailPage"));
const PlatformHealthPage = lazy(() => import("@/modules/platform-administration/PlatformHealthPage"));
const UomListPage = lazy(() => import("@/modules/uom/UomListPage"));
const UomCreatePage = lazy(() => import("@/modules/uom/UomCreatePage"));
const UomEditPage = lazy(() => import("@/modules/uom/UomEditPage"));
const UomDetailPage = lazy(() => import("@/modules/uom/UomDetailPage"));
const UomConversionListPage = lazy(
    () => import("@/modules/uom/UomConversionListPage"),
);
const UomConversionForm = lazy(() => import("@/modules/uom/UomConversionForm"));
const UomConvertTool = lazy(() => import("@/modules/uom/UomConvertTool"));
const SupplierListPage = lazy(
    () => import("@/modules/supplier/SupplierListPage"),
);
const SupplierCreatePage = lazy(
    () => import("@/modules/supplier/SupplierCreatePage"),
);
const SupplierEditPage = lazy(
    () => import("@/modules/supplier/SupplierEditPage"),
);
const SupplierDetailPage = lazy(
    () => import("@/modules/supplier/SupplierDetailPage"),
);
const SupplierVehicleListPage = lazy(
    () => import("@/modules/supplier/SupplierVehicleListPage"),
);
const SupplierVehicleFormPage = lazy(
    () => import("@/modules/supplier/SupplierVehicleFormPage"),
);
const CustomerListPage = lazy(
    () => import("@/modules/customer/CustomerListPage"),
);
const CustomerCreatePage = lazy(
    () => import("@/modules/customer/CustomerCreatePage"),
);
const CustomerEditPage = lazy(
    () => import("@/modules/customer/CustomerEditPage"),
);
const CustomerDetailPage = lazy(
    () => import("@/modules/customer/CustomerDetailPage"),
);
const CustomerVehicleListPage = lazy(
    () => import("@/modules/customer/CustomerVehicleListPage"),
);
const CustomerVehicleFormPage = lazy(
    () => import("@/modules/customer/CustomerVehicleFormPage"),
);
const VehicleUseRegisterPage = lazy(() => import("@/modules/vehicle-rental/VehicleUseRegisterPage"));
const RunningChartRegisterPage = lazy(() => import("@/modules/vehicle-rental/RunningChartRegisterPage"));
const RentalAgreementsPage = lazy(() => import("@/modules/vehicle-rental/AgreementsPage"));
const RentalInvoicesAndBillsPage = lazy(() => import("@/modules/vehicle-rental/RentalInvoicesAndBillsPage"));
const CustomerInvoicesPage = lazy(() => import("@/modules/vehicle-rental/CustomerInvoicesPage"));
const SupplierBillsPage = lazy(() => import("@/modules/vehicle-rental/SupplierBillsPage"));
const IncidentRegisterPage = lazy(() => import("@/modules/vehicle-rental/IncidentRegisterPage"));
const RentalDashboardPage = lazy(() => import("@/modules/vehicle-rental/RentalDashboardPage"));
const ReservationsPage = lazy(() => import("@/modules/vehicle-rental/ReservationsPage"));
const VehicleFinancePage = lazy(() => import("@/modules/vehicle-rental/VehicleFinancePage"));
const RentalExpensesPage = lazy(() => import("@/modules/vehicle-rental/RentalExpensesPage"));
const VehicleAvailabilityPage = lazy(() => import("@/modules/vehicle-rental/VehicleAvailabilityPage"));
const RentalRunningChartReportPage = lazy(() => import("@/modules/vehicle-rental/RentalRunningChartReportPage"));
const RentalReportsPage = lazy(() => import("@/modules/vehicle-rental/RentalReportsPage"));
const RentalWorkReportPage = lazy(() => import("@/modules/vehicle-rental/reports/RentalWorkReportPage"));
const FleetUtilizationReportPage = lazy(() => import("@/modules/vehicle-rental/reports/FleetUtilizationReportPage"));
const VehicleRevenueLicenseReportPage = lazy(() => import("@/modules/vehicle-rental/reports/VehicleRevenueLicenseReportPage"));
const RentalReconciliationReportPage = lazy(() => import("@/modules/vehicle-rental/reports/RentalReconciliationReportPage"));
const RentalRevenueReportPage = lazy(() => import("@/modules/vehicle-rental/reports/RentalRevenueReportPage"));
const LesseeOutstandingReportPage = lazy(() => import("@/modules/vehicle-rental/reports/LesseeOutstandingReportPage"));
const OwnerDisbursementReportPage = lazy(() => import("@/modules/vehicle-rental/reports/OwnerDisbursementReportPage"));
const VehicleProfitabilityReportPage = lazy(() => import("@/modules/vehicle-rental/reports/VehicleProfitabilityReportPage"));
const RentalIncidentReportPage = lazy(() => import("@/modules/vehicle-rental/reports/RentalIncidentReportPage"));
const VehicleListPage = lazy(() => import("@/modules/vehicle/VehicleListPage"));
const VehicleCreatePage = lazy(
    () => import("@/modules/vehicle/VehicleCreatePage"),
);
const VehicleEditPage = lazy(() => import("@/modules/vehicle/VehicleEditPage"));
const VehicleDetailPage = lazy(
    () => import("@/modules/vehicle/VehicleDetailPage"),
);
const VehicleMasterDataPage = lazy(
    () => import("@/modules/vehicle/VehicleMasterDataPage"),
);
const ItemListPage = lazy(() => import("@/modules/item/ItemListPage"));
const ItemCreatePage = lazy(() => import("@/modules/item/ItemCreatePage"));
const ItemEditPage = lazy(() => import("@/modules/item/ItemEditPage"));
const ItemDetailPage = lazy(() => import("@/modules/item/ItemDetailPage"));
const ItemCategoryListPage = lazy(
    () => import("@/modules/item/ItemCategoryListPage"),
);
const ItemCategoryCreatePage = lazy(
    () => import("@/modules/item/ItemCategoryCreatePage"),
);
const ItemCategoryEditPage = lazy(
    () => import("@/modules/item/ItemCategoryEditPage"),
);
const ItemCategoryDetailPage = lazy(
    () => import("@/modules/item/ItemCategoryDetailPage"),
);
const ItemBrandListPage = lazy(
    () => import("@/modules/item/ItemBrandListPage"),
);
const ItemBrandCreatePage = lazy(
    () => import("@/modules/item/ItemBrandCreatePage"),
);
const ItemBrandEditPage = lazy(
    () => import("@/modules/item/ItemBrandEditPage"),
);
const ItemBrandDetailPage = lazy(
    () => import("@/modules/item/ItemBrandDetailPage"),
);
const InventoryPage = lazy(
    () => import("@/modules/inventory/pages/InventoryPage"),
);
const StockCardPage = lazy(
    () => import("@/modules/inventory/pages/StockCardPage"),
);
const WarehouseListPage = lazy(
    () => import("@/modules/warehouse/WarehouseListPage"),
);
const WarehouseCreatePage = lazy(
    () => import("@/modules/warehouse/WarehouseCreatePage"),
);
const WarehouseEditPage = lazy(
    () => import("@/modules/warehouse/WarehouseEditPage"),
);
const WarehouseDetailPage = lazy(
    () => import("@/modules/warehouse/WarehouseDetailPage"),
);
const WarehouseLocationListPage = lazy(
    () => import("@/modules/warehouse/WarehouseLocationListPage"),
);
const WarehouseLocationCreatePage = lazy(
    () => import("@/modules/warehouse/WarehouseLocationCreatePage"),
);
const WarehouseLocationEditPage = lazy(
    () => import("@/modules/warehouse/WarehouseLocationEditPage"),
);
const WarehouseLocationDetailPage = lazy(
    () => import("@/modules/warehouse/WarehouseLocationDetailPage"),
);
const FastPurchasePage = lazy(
    () => import("@/modules/purchase/pages/FastPurchasePage"),
);
const SellingWorkspacePage = lazy(
    () => import('@/modules/selling/pages/SellingWorkspacePage'),
);
const PurchaseOrderListPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseOrderListPage"),
);
const PurchaseOrderFormPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseOrderFormPage"),
);
const PurchaseOrderDetailPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseOrderDetailPage"),
);
const GoodsReceiptListPage = lazy(
    () => import("@/modules/purchase/pages/GoodsReceiptListPage"),
);
const GoodsReceiptCreatePage = lazy(
    () => import("@/modules/purchase/pages/GoodsReceiptCreatePage"),
);
const GoodsReceiptDetailPage = lazy(
    () => import("@/modules/purchase/pages/GoodsReceiptDetailPage"),
);
const PurchaseReturnListPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseReturnListPage"),
);
const PurchaseReturnCreatePage = lazy(
    () => import("@/modules/purchase/pages/PurchaseReturnCreatePage"),
);
const PurchaseReturnDetailPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseReturnDetailPage"),
);
const ManualSupplierReturnCreatePage = lazy(
    () => import("@/modules/purchase/pages/ManualSupplierReturnCreatePage"),
);
const PurchaseInvoiceListPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseInvoiceListPage"),
);
const PurchaseInvoiceCreatePage = lazy(
    () => import("@/modules/purchase/pages/PurchaseInvoiceCreatePage"),
);
const PurchasePaymentWorkspacePage = lazy(
    () => import("@/modules/purchase/pages/PurchasePaymentWorkspacePage"),
);
const PurchasePaymentCreatePage = lazy(
    () => import("@/modules/purchase/pages/PurchasePaymentCreatePage"),
);
const PurchasePaymentPreparePage = lazy(
    () => import("@/modules/purchase/pages/PurchasePaymentPreparePage"),
);
const PurchaseDebitNoteListPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseDebitNoteListPage"),
);
const PurchaseDebitNoteCreatePage = lazy(
    () => import("@/modules/purchase/pages/PurchaseDebitNoteCreatePage"),
);
const PurchaseDebitNoteDetailPage = lazy(
    () => import("@/modules/purchase/pages/PurchaseDebitNoteDetailPage"),
);
const InvoiceListPage = lazy(
    () => import("@/modules/invoice/pages/InvoiceListPage"),
);
const InvoiceDetailPage = lazy(
    () => import("@/modules/invoice/pages/InvoiceDetailPage"),
);
const InvoiceLayoutsPage = lazy(
    () => import("@/modules/invoice/pages/InvoiceLayoutsPage"),
);
const PaymentListPage = lazy(
    () => import("@/modules/payment/pages/PaymentListPage"),
);
const PaymentEntryPage = lazy(
    () => import("@/modules/payment/pages/PaymentEntryPage"),
);
const PaymentDetailPage = lazy(
    () => import("@/modules/payment/pages/PaymentDetailPage"),
);
const PaymentMethodListPage = lazy(
    () => import("@/modules/payment/pages/PaymentMethodListPage"),
);
const PaymentMethodFormPage = lazy(
    () => import("@/modules/payment/pages/PaymentMethodFormPage"),
);
const ExpenseListPage = lazy(
    () => import("@/modules/expense/pages/ExpenseListPage"),
);
const ExpenseCreatePage = lazy(
    () => import("@/modules/expense/pages/ExpenseCreatePage"),
);
const ExpenseTypesPage = lazy(
    () => import("@/modules/expense/pages/ExpenseTypesPage"),
);
const ConsumableUsagePage = lazy(
    () => import("@/modules/expense/pages/ConsumableUsagePage"),
);
const ChequeTemplateListPage = lazy(
    () => import("@/modules/payment/cheque-print/ChequeTemplateListPage"),
);
const ChequeTemplateFormPage = lazy(
    () => import("@/modules/payment/cheque-print/ChequeTemplateFormPage"),
);
const ChequePrintPreviewPage = lazy(
    () => import("@/modules/payment/cheque-print/ChequePrintPreviewPage"),
);
const VoucherListPage = lazy(
    () => import("@/modules/voucher/pages/VoucherListPage"),
);
const VoucherDetailPage = lazy(
    () => import("@/modules/voucher/pages/VoucherDetailPage"),
);
const FinanceAccountsPage = lazy(
    () => import("@/modules/finance/pages/FinanceAccountsPage"),
);
const FinanceAccountCreatePage = lazy(
    () => import("@/modules/finance/pages/FinanceAccountCreatePage"),
);
const FinanceAccountEditPage = lazy(
    () => import("@/modules/finance/pages/FinanceAccountEditPage"),
);
const FinanceAccountDetailPage = lazy(
    () => import("@/modules/finance/pages/FinanceAccountDetailPage"),
);
const FinanceJournalsPage = lazy(
    () => import("@/modules/finance/pages/FinanceJournalsPage"),
);
const FinanceJournalCreatePage = lazy(
    () => import("@/modules/finance/pages/FinanceJournalCreatePage"),
);
const FinanceJournalEditPage = lazy(
    () => import("@/modules/finance/pages/FinanceJournalEditPage"),
);
const FinanceJournalDetailPage = lazy(
    () => import("@/modules/finance/pages/FinanceJournalDetailPage"),
);
const LedgerReportPage = lazy(
    () => import("@/modules/finance/pages/LedgerReportPage"),
);
const TrialBalanceReportPage = lazy(
    () => import("@/modules/finance/pages/TrialBalanceReportPage"),
);
const AccountBalanceReportPage = lazy(
    () => import("@/modules/finance/pages/AccountBalanceReportPage"),
);
const PostingProfilePage = lazy(
    () => import("@/modules/finance/pages/PostingProfilePage"),
);
const AccountingPeriodsPage = lazy(
    () => import("@/modules/finance/pages/AccountingPeriodsPage"),
);
const FinanceReportsPage = lazy(
    () => import("@/modules/finance/pages/FinanceReportsPage"),
);
const BankReconciliationPage = lazy(
    () => import("@/modules/finance/pages/BankReconciliationPage"),
);
const CustomerOutstandingReportPage = lazy(
    () => import("@/modules/reporting/pages/CustomerOutstandingReportPage"),
);
const FinanceReversalsPage = lazy(
    () => import("@/modules/finance/pages/FinanceReversalsPage"),
);
const BudgetPage = lazy(() => import("@/modules/finance/pages/BudgetPage"));
const TaxListPage = lazy(() => import("@/modules/tax/pages/TaxListPage"));
const TaxCreatePage = lazy(() => import("@/modules/tax/pages/TaxCreatePage"));
const TaxEditPage = lazy(() => import("@/modules/tax/pages/TaxEditPage"));
const TaxGroupPage = lazy(() => import("@/modules/tax/pages/TaxGroupPage"));
const CustomerTaxProfilePage = lazy(
    () => import("@/modules/tax/pages/CustomerTaxProfilePage"),
);
const SupplierTaxProfilePage = lazy(
    () => import("@/modules/tax/pages/SupplierTaxProfilePage"),
);
const TaxPostingProfilePage = lazy(
    () => import("@/modules/tax/pages/TaxPostingProfilePage"),
);
const TaxReportPages = lazy(() => import("@/modules/tax/pages/TaxReportPages"));
const ReportListPage = lazy(
    () => import("@/modules/reporting/pages/ReportListPage"),
);
const ReportPage = lazy(() => import("@/modules/reporting/pages/ReportPage"));
const InventoryAgingReportPage = lazy(() => import("@/modules/reporting/pages/InventoryAgingReportPage"));
const StockBalanceReportPage = lazy(() => import("@/modules/reporting/pages/StockBalanceReportPage"));
const SummaryReportPage = lazy(
    () => import("@/modules/reporting/pages/SummaryReportPage"),
);
const CashierReportPage = lazy(
    () => import("@/modules/reporting/pages/CashierReportPage"),
);
const PaymentMethodWiseSummaryReportPage = lazy(
    () => import("@/modules/reporting/pages/PaymentMethodWiseSummaryReportPage"),
);
const ExpenseReportPage = lazy(
    () => import("@/modules/reporting/pages/ExpenseReportPage"),
);
const ConsumableUsageReportPage = lazy(
    () => import("@/modules/expense/pages/ConsumableUsageReportPage"),
);
const GrnPayablesReportPage = lazy(
    () => import("@/modules/reporting/pages/GrnPayablesReportPage"),
);
const GoodsReceiptSummaryReportPage = lazy(
    () => import("@/modules/reporting/pages/GoodsReceiptSummaryReportPage"),
);
const PurchaseOrderDetailReportPage = lazy(
    () => import("@/modules/reporting/pages/PurchaseOrderDetailReportPage"),
);
const TechnicianWorkReportPage = lazy(
    () => import("@/modules/reporting/pages/TechnicianWorkReportPage"),
);
const EmployeeCommissionReportPage = lazy(
    () => import("@/modules/reporting/pages/EmployeeCommissionReportPage"),
);
const VehicleServiceHistoryReportPage = lazy(
    () => import("@/modules/reporting/pages/VehicleServiceHistoryReportPage"),
);
const UpcomingServicesReportPage = lazy(
    () => import("@/modules/reporting/pages/UpcomingServicesReportPage"),
);
const ServiceJobsByJobTypeReportPage = lazy(
    () => import("@/modules/reporting/pages/ServiceJobsByJobTypeReportPage"),
);
const ServiceJobFeedbackReportPage = lazy(
    () => import("@/modules/reporting/pages/ServiceJobFeedbackReportPage"),
);
const VehicleServiceSalesSummaryReportPage = lazy(
    () => import("@/modules/reporting/pages/VehicleServiceSalesSummaryReportPage"),
);
const OperationalReportPage = lazy(
    () => import("@/modules/reporting/pages/OperationalReportPage"),
);
const EmployeeListPage = lazy(() => import("@/modules/hr/EmployeeListPage"));
const EmployeeCreatePage = lazy(
    () => import("@/modules/hr/EmployeeCreatePage"),
);
const EmployeeEditPage = lazy(() => import("@/modules/hr/EmployeeEditPage"));
const EmployeeDetailPage = lazy(
    () => import("@/modules/hr/EmployeeDetailPage"),
);
const RosterSchedulerPage = lazy(() => import("@/modules/hr/RosterSchedulerPage"));
const AttendanceManagementPage = lazy(() => import("@/modules/hr/AttendanceManagementPage"));
const AttendanceKioskPunchPage = lazy(() => import("@/modules/hr/components/KioskPunchForm"));
const LeaveManagementPage = lazy(() => import("@/modules/hr/LeaveManagementPage"));
const BiometricDeviceManagementPage = lazy(() => import("@/modules/hr/BiometricDeviceManagementPage"));
const SalaryStructurePage = lazy(() => import("@/modules/payroll/SalaryStructurePage"));
const PayRunManagementPage = lazy(() => import("@/modules/payroll/PayRunManagementPage"));
const PayrollLoanManagementPage = lazy(() =>
    import("@/modules/payroll/PayrollLoanManagementPage").then((m) => ({ default: m.PayrollLoanManagementPage })),
);
const EmployeePayslipPage = lazy(() => import("@/modules/payroll/EmployeePayslipPage"));
const PayrollAdjustmentPage = lazy(() => import("@/modules/payroll/PayrollAdjustmentPage"));
const VehicleServiceJobListPage = lazy(
    () => import("@/modules/vehicle-service/pages/VehicleServiceJobListPage"),
);
const VehicleServiceJobTypeListPage = lazy(
    () => import("@/modules/vehicle-service/pages/VehicleServiceJobTypeListPage"),
);
const PromotionWorkspacePage = lazy(
    () => import("@/modules/promotion/pages/PromotionWorkspacePage"),
);
const VehicleServiceJobCreatePage = lazy(
    () => import("@/modules/vehicle-service/pages/VehicleServiceJobCreatePage"),
);
const VehicleServiceJobEditPage = lazy(
    () => import("@/modules/vehicle-service/pages/VehicleServiceJobEditPage"),
);
const VehicleServiceJobDetailPage = lazy(
    () => import("@/modules/vehicle-service/pages/VehicleServiceJobDetailPage"),
);
const VehicleServiceInvoiceCreatePage = lazy(
    () =>
        import("@/modules/vehicle-service/pages/VehicleServiceInvoiceCreatePage"),
);
const VehicleServicePaymentPreparePage = lazy(
    () =>
        import("@/modules/vehicle-service/pages/VehicleServicePaymentPreparePage"),
);
const NotFoundPage = lazy(() => import("@/modules/not-found/NotFoundPage"));


const appRouter = createBrowserRouter(
    createRoutesFromElements(
        <Route errorElement={<RouteErrorPage />}>
            <Route path="/login" element={<LoginPage />} />
            <Route element={<ProtectedRoute />}>
                <Route index element={<AuthenticatedHomeRedirect />} />
                <Route element={<PlatformOperatorRoute />}>
                    <Route element={<PlatformLayout />}>
                        <Route path={PLATFORM_HOME_PATH} element={<PermissionRoute permission={PLATFORM_PERMISSION.tenantsView}><PlatformTenantsPage /></PermissionRoute>} />
                        <Route path="/administration/tenant-plans" element={<PermissionRoute permission={PLATFORM_PERMISSION.plansView}><TenantPlansPage /></PermissionRoute>} />
                        <Route
                            path="/administration/platform-configuration"
                            element={<PermissionRoute permission={PLATFORM_PERMISSION.configurationView}><SettingsPage mode="platform" /></PermissionRoute>}
                        />
                        <Route
                            path="/administration/platform-operators"
                            element={<PermissionRoute permission={PLATFORM_PERMISSION.operatorsView}><PlatformOperatorsPage /></PermissionRoute>}
                        />
                        <Route
                            path="/administration/platform-security"
                            element={<PermissionRoute permission={PLATFORM_PERMISSION.sessionsView}><PlatformSecurityPage /></PermissionRoute>}
                        />
                        <Route
                            path="/administration/platform-audit"
                            element={<PermissionRoute permission={PLATFORM_PERMISSION.auditView}><PlatformAuditPage /></PermissionRoute>}
                        />
                        <Route
                            path="/administration/platform-audit/:id"
                            element={<PermissionRoute permission={PLATFORM_PERMISSION.auditView}><PlatformAuditDetailPage /></PermissionRoute>}
                        />
                        <Route
                            path="/administration/platform-health"
                            element={<PermissionRoute permission={PLATFORM_PERMISSION.healthView}><PlatformHealthPage /></PermissionRoute>}
                        />
                    </Route>
                </Route>
                <Route element={<TenantRoute />}>
                    <Route element={<AppLayout />}>
                        <Route element={<TenantEntitlementRoute />}>
                            <Route element={<PositiveIntegerRouteParamsBoundary />}>
                        <Route path={DASHBOARD_PATH} element={<DashboardPage />} />
                        <Route path="/access/users" element={<UserListPage />} />
                        <Route
                            path="/access/users/create"
                            element={<CreateUserPage />}
                        />
                        <Route
                            path="/access/users/:id/edit"
                            element={<UserEditPage />}
                        />
                        <Route
                            path="/access/users/:id"
                            element={<UserDetailPage />}
                        />
                        <Route path="/access/roles" element={<RoleListPage />} />
                        <Route
                            path="/access/roles/create"
                            element={<RoleCreatePage />}
                        />
                        <Route
                            path="/access/roles/:id/edit"
                            element={<RoleEditPage />}
                        />
                        <Route
                            path="/access/roles/:id"
                            element={<RoleDetailPage />}
                        />
                        <Route
                            path="/access/permissions"
                            element={<PermissionCataloguePage />}
                        />
                        <Route
                            path="/administration/access"
                            element={<AccessOverviewPage />}
                        />
                        <Route
                            path="/administration/organization-units"
                            element={<PermissionRoute permission="organization-units.view"><OrganizationUnitManagementPage /></PermissionRoute>}
                        />
                        <Route
                            path="/administration/audit-logs"
                            element={<AuditLogListPage />}
                        />
                        <Route
                            path="/administration/audit-logs/:id"
                            element={<AuditLogDetailPage />}
                        />
                        <Route path="/settings" element={<SettingsPage />} />
                        <Route path="/settings/quick-access" element={<QuickAccessSettingsPage />} />
                        <Route
                            path="/settings/invoice-layouts"
                            element={(
                                <PermissionRoute permission={invoicePermissions.layoutsView}>
                                    <InvoiceLayoutsPage />
                                </PermissionRoute>
                            )}
                        />
                        <Route
                            path="/reference-data"
                            element={<ReferenceDataPage />}
                        />
                        <Route
                            path="/administration/tenant"
                            element={(
                                <PermissionRoute anyOf={[
                                    tenantPermissions.profileView,
                                    tenantPermissions.domainsView,
                                    tenantPermissions.documentsView,
                                ]}>
                                    <TenantWorkspacePage />
                                </PermissionRoute>
                            )}
                        />
                        <Route path="/uoms" element={<UomListPage />} />
                        <Route path="/uoms/create" element={<UomCreatePage />} />
                        <Route path="/uoms/:id/edit" element={<UomEditPage />} />
                        <Route path="/uoms/:id" element={<UomDetailPage />} />
                        <Route
                            path="/uom-conversions"
                            element={<UomConversionListPage />}
                        />
                        <Route
                            path="/uom-conversions/create"
                            element={<UomConversionForm />}
                        />
                        <Route
                            path="/uom-conversions/:id/edit"
                            element={<UomConversionForm />}
                        />
                        <Route path="/uom-convert" element={<UomConvertTool />} />
                        <Route
                            path="/suppliers"
                            element={<SupplierListPage />}
                        />
                        <Route
                            path="/suppliers/create"
                            element={<SupplierCreatePage />}
                        />
                        <Route
                            path="/suppliers/:id/edit"
                            element={<SupplierEditPage />}
                        />
                        <Route
                            path="/suppliers/:id"
                            element={<SupplierDetailPage />}
                        />
                        <Route
                            path="/supplier-vehicles"
                            element={<SupplierVehicleListPage />}
                        />
                        <Route
                            path="/supplier-vehicles/create"
                            element={<SupplierVehicleFormPage />}
                        />
                        <Route
                            path="/supplier-vehicles/:id/edit"
                            element={<SupplierVehicleFormPage />}
                        />
                        <Route
                            path="/customers"
                            element={<CustomerListPage />}
                        />
                        <Route
                            path="/customers/create"
                            element={<CustomerCreatePage />}
                        />
                        <Route
                            path="/customers/:id/edit"
                            element={<CustomerEditPage />}
                        />
                        <Route
                            path="/customers/:id"
                            element={<CustomerDetailPage />}
                        />
                        <Route
                            path="/customer-vehicles"
                            element={<CustomerVehicleListPage />}
                        />
                        <Route
                            path="/customer-vehicles/create"
                            element={<CustomerVehicleFormPage />}
                        />
                        <Route
                            path="/customer-vehicles/:id/edit"
                            element={<CustomerVehicleFormPage />}
                        />
                        <Route
                            path="/vehicles/makes"
                            element={<VehicleMasterDataPage kind="makes" />}
                        />
                        <Route
                            path="/vehicles/types"
                            element={<VehicleMasterDataPage kind="types" />}
                        />
                        <Route
                            path="/vehicles/categories"
                            element={<VehicleMasterDataPage kind="categories" />}
                        />
                        <Route
                            path="/vehicles/models"
                            element={<VehicleMasterDataPage kind="models" />}
                        />
                        <Route path="/vehicles" element={<VehicleListPage />} />
                        <Route
                            path="/vehicles/create"
                            element={<VehicleCreatePage />}
                        />
                        <Route
                            path="/vehicles/:id/edit"
                            element={<VehicleEditPage />}
                        />
                        <Route
                            path="/vehicles/:id"
                            element={<VehicleDetailPage />}
                        />
                        <Route path="/items" element={<ItemListPage />} />
                        <Route path="/items/create" element={<ItemCreatePage />} />
                        <Route path="/items/:id/edit" element={<ItemEditPage />} />
                        <Route path="/items/:id" element={<ItemDetailPage />} />
                        <Route
                            path="/item-categories"
                            element={<ItemCategoryListPage />}
                        />
                        <Route
                            path="/item-categories/create"
                            element={<ItemCategoryCreatePage />}
                        />
                        <Route
                            path="/item-categories/:id/edit"
                            element={<ItemCategoryEditPage />}
                        />
                        <Route
                            path="/item-categories/:id"
                            element={<ItemCategoryDetailPage />}
                        />
                        <Route
                            path="/item-brands"
                            element={<ItemBrandListPage />}
                        />
                        <Route
                            path="/item-brands/create"
                            element={<ItemBrandCreatePage />}
                        />
                        <Route
                            path="/item-brands/:id/edit"
                            element={<ItemBrandEditPage />}
                        />
                        <Route
                            path="/item-brands/:id"
                            element={<ItemBrandDetailPage />}
                        />
                        <Route path="/inventory" element={<InventoryPage />} />
                        <Route path="/inventory/stock-card" element={<PermissionRoute permission={inventoryPermissions.stockView}><StockCardPage /></PermissionRoute>} />
                        <Route path="/warehouses" element={<WarehouseListPage />} />
                        <Route
                            path="/warehouses/create"
                            element={<WarehouseCreatePage />}
                        />
                        <Route
                            path="/warehouses/:id/edit"
                            element={<WarehouseEditPage />}
                        />
                        <Route
                            path="/warehouses/:id"
                            element={<WarehouseDetailPage />}
                        />
                        <Route
                            path="/warehouse-locations"
                            element={<WarehouseLocationListPage />}
                        />
                        <Route
                            path="/warehouse-locations/create"
                            element={<WarehouseLocationCreatePage />}
                        />
                        <Route
                            path="/warehouse-locations/:id/edit"
                            element={<WarehouseLocationEditPage />}
                        />
                        <Route
                            path="/warehouse-locations/:id"
                            element={<WarehouseLocationDetailPage />}
                        />
                        <Route
                            path="/selling"
                            element={<SellingWorkspacePage />}
                        />
                        <Route
                            path="/selling/create"
                            element={<SellingWorkspacePage />}
                        />
                        <Route
                            path="/selling/returns"
                            element={<SellingWorkspacePage />}
                        />
                        <Route
                            path="/selling/sales"
                            element={<SellingWorkspacePage />}
                        />
                        <Route
                            path="/selling/sales/:id"
                            element={<SellingWorkspacePage />}
                        />
                        <Route
                            path="/purchase/fast-purchase"
                            element={<FastPurchasePage />}
                        />
                        <Route
                            path="/purchase/orders"
                            element={<PurchaseOrderListPage />}
                        />
                        <Route
                            path="/purchase/orders/create"
                            element={<PurchaseOrderFormPage />}
                        />
                        <Route
                            path="/purchase/orders/:id/edit"
                            element={<PurchaseOrderFormPage />}
                        />
                        <Route
                            path="/purchase/orders/:id"
                            element={<PurchaseOrderDetailPage />}
                        />
                        <Route
                            path="/purchase/goods-receipts"
                            element={<GoodsReceiptListPage />}
                        />
                        <Route
                            path="/purchase/goods-receipts/create"
                            element={<GoodsReceiptCreatePage />}
                        />
                        <Route
                            path="/purchase/goods-receipts/:id"
                            element={<GoodsReceiptDetailPage />}
                        />
                        <Route
                            path="/purchase/returns"
                            element={<PurchaseReturnListPage />}
                        />
                        <Route
                            path="/purchase/returns/create"
                            element={<PurchaseReturnCreatePage />}
                        />
                        <Route
                            path="/purchase/returns/:id"
                            element={<PurchaseReturnDetailPage />}
                        />
                        <Route
                            path="/purchase/manual-supplier-returns/create"
                            element={<ManualSupplierReturnCreatePage />}
                        />
                        <Route
                            path="/purchase/invoices"
                            element={<PurchaseInvoiceListPage />}
                        />
                        <Route
                            path="/purchase/invoices/create"
                            element={<PurchaseInvoiceCreatePage />}
                        />
                        <Route
                            path="/purchase/invoices/:id"
                            element={<InvoiceDetailPage />}
                        />
                        <Route
                            path="/purchase/payments"
                            element={<PurchasePaymentWorkspacePage />}
                        />
                        <Route
                            path="/purchase/payments/create"
                            element={<PurchasePaymentCreatePage />}
                        />
                        <Route
                            path="/purchase/payments/prepare"
                            element={<PurchasePaymentPreparePage />}
                        />
                        <Route
                            path="/purchase/payments/:id"
                            element={<PaymentDetailPage />}
                        />
                        <Route
                            path="/purchase/debit-notes"
                            element={<PurchaseDebitNoteListPage />}
                        />
                        <Route
                            path="/purchase/debit-notes/create"
                            element={<PurchaseDebitNoteCreatePage />}
                        />
                        <Route
                            path="/purchase/debit-notes/:id"
                            element={<PurchaseDebitNoteDetailPage />}
                        />
                        <Route path="/invoices" element={<InvoiceListPage />} />
                        <Route
                            path="/invoices/:id"
                            element={<InvoiceDetailPage />}
                        />
                        <Route
                            path="/payments"
                            element={<PaymentListPage />}
                        />
                        <Route
                            path="/payments/create"
                            element={<PaymentEntryPage />}
                        />
                        <Route
                            path="/payments/:id/edit"
                            element={<PaymentEntryPage />}
                        />
                        <Route
                            path="/payments/methods"
                            element={<PaymentMethodListPage />}
                        />
                        <Route
                            path="/payments/methods/create"
                            element={<PaymentMethodFormPage />}
                        />
                        <Route
                            path="/payments/methods/:id/edit"
                            element={<PaymentMethodFormPage />}
                        />
                        <Route
                            path="/payments/cheque-templates"
                            element={<ChequeTemplateListPage />}
                        />
                        <Route
                            path="/payments/cheque-templates/create"
                            element={<ChequeTemplateFormPage />}
                        />
                        <Route
                            path="/payments/cheque-templates/:id/edit"
                            element={<ChequeTemplateFormPage />}
                        />
                        <Route
                            path="/payments/:paymentId/lines/:lineId/cheque-print"
                            element={<ChequePrintPreviewPage />}
                        />
                        <Route
                            path="/payments/:id"
                            element={<PaymentDetailPage />}
                        />
                        <Route
                            path="/expenses"
                            element={<PermissionRoute permission={expensePermissions.view}><ExpenseListPage /></PermissionRoute>}
                        />
                        <Route
                            path="/expenses/create"
                            element={<PermissionRoute permission={expensePermissions.create}><ExpenseCreatePage /></PermissionRoute>}
                        />
                        <Route
                            path="/expenses/types"
                            element={<PermissionRoute permission={expensePermissions.typesView}><ExpenseTypesPage /></PermissionRoute>}
                        />
                        <Route
                            path="/expenses/consumable-usage"
                            element={<PermissionRoute permission={inventoryPermissions.consumableUsageView}><ConsumableUsagePage /></PermissionRoute>}
                        />
                        <Route path="/vouchers" element={<VoucherListPage />} />
                        <Route
                            path="/vouchers/:voucherType/:sourceId"
                            element={<VoucherDetailPage />}
                        />
                        <Route
                            path="/finance/accounts"
                            element={<FinanceAccountsPage />}
                        />
                        <Route
                            path="/finance/accounts/create"
                            element={<FinanceAccountCreatePage />}
                        />
                        <Route
                            path="/finance/accounts/:id/edit"
                            element={<FinanceAccountEditPage />}
                        />
                        <Route
                            path="/finance/accounts/:id"
                            element={<FinanceAccountDetailPage />}
                        />
                        <Route
                            path="/finance/journals"
                            element={<FinanceJournalsPage />}
                        />
                        <Route
                            path="/finance/journals/create"
                            element={<FinanceJournalCreatePage />}
                        />
                        <Route
                            path="/finance/journals/:id/edit"
                            element={<FinanceJournalEditPage />}
                        />
                        <Route
                            path="/finance/journals/:id"
                            element={<FinanceJournalDetailPage />}
                        />
                        <Route
                            path="/finance/ledger"
                            element={<LedgerReportPage />}
                        />
                        <Route
                            path="/finance/trial-balance"
                            element={<TrialBalanceReportPage />}
                        />
                        <Route
                            path="/finance/account-balances"
                            element={<AccountBalanceReportPage />}
                        />
                        <Route
                            path="/finance/posting-profiles"
                            element={<PostingProfilePage />}
                        />
                        <Route
                            path="/finance/accounting-periods"
                            element={<AccountingPeriodsPage />}
                        />
                        <Route
                            path="/finance/reversals"
                            element={<FinanceReversalsPage />}
                        />
                        <Route
                            path="/finance/reports"
                            element={<FinanceReportsPage />}
                        />
                        <Route
                            path="/finance/bank-reconciliations"
                            element={<BankReconciliationPage />}
                        />
                        <Route path="/finance/budgets" element={<BudgetPage />} />
                        <Route path="/tax/taxes" element={<TaxListPage />} />
                        <Route
                            path="/tax/taxes/create"
                            element={<TaxCreatePage />}
                        />
                        <Route
                            path="/tax/taxes/:id/edit"
                            element={<TaxEditPage />}
                        />
                        <Route path="/tax/groups" element={<TaxGroupPage />} />
                        <Route
                            path="/tax/customer-profiles"
                            element={<CustomerTaxProfilePage />}
                        />
                        <Route
                            path="/tax/supplier-profiles"
                            element={<SupplierTaxProfilePage />}
                        />
                        <Route
                            path="/tax/posting-profiles"
                            element={<TaxPostingProfilePage />}
                        />
                        <Route path="/tax/reports" element={<TaxReportPages />} />
                        <Route
                            path="/reports"
                            element={<ReportListPage />}
                        />
                        <Route
                            path="/reports/customer-outstanding"
                            element={<CustomerOutstandingReportPage />}
                        />
                        <Route
                            path="/reports/summary"
                            element={<SummaryReportPage />}
                        />
                        <Route
                            path="/reports/cashier"
                            element={<CashierReportPage />}
                        />
                        <Route
                            path="/reports/payment-method-wise-summary"
                            element={<PaymentMethodWiseSummaryReportPage />}
                        />
                        <Route
                            path="/reports/expenses"
                            element={<ExpenseReportPage />}
                        />
                        <Route
                            path="/reports/consumable-usage"
                            element={<PermissionRoute permission={inventoryPermissions.consumableUsageView}><ConsumableUsageReportPage /></PermissionRoute>}
                        />
                        <Route
                            path="/reports/purchase/detailed"
                            element={<PurchaseOrderDetailReportPage />}
                        />
                        <Route
                            path="/reports/purchase/grn-payables"
                            element={<GrnPayablesReportPage />}
                        />
                        <Route
                            path="/reports/purchase/goods-receipt-summary"
                            element={<GoodsReceiptSummaryReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/detailed"
                            element={<OperationalReportPage
                                    reportKey="vehicle-service/detailed"
                                    kind="vehicle-service"
                                />}
                        />
                        <Route
                            path="/reports/vehicle-service/employee-incentives"
                            element={<OperationalReportPage
                                    reportKey="vehicle-service/employee-incentives"
                                    kind="employee-incentive"
                                />}
                        />
                        <Route
                            path="/reports/vehicle-service/technician-work"
                            element={<TechnicianWorkReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/employee-commissions"
                            element={<EmployeeCommissionReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/service-history"
                            element={<VehicleServiceHistoryReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/upcoming-services"
                            element={<UpcomingServicesReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/jobs-by-type"
                            element={<ServiceJobsByJobTypeReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/job-feedback"
                            element={<ServiceJobFeedbackReportPage />}
                        />
                        <Route
                            path="/reports/vehicle-service/sales-summary"
                            element={<VehicleServiceSalesSummaryReportPage />}
                        />
                        <Route
                            path="/reports/inventory.aging"
                            element={<InventoryAgingReportPage />}
                        />
                        <Route
                            path="/reports/inventory.stock-balance"
                            element={<StockBalanceReportPage />}
                        />
                        <Route
                            path="/reports/:key"
                            element={<ReportPage />}
                        />
                        <Route
                            path="/hr/employees"
                            element={<EmployeeListPage />}
                        />
                        <Route
                            path="/hr/employees/create"
                            element={<EmployeeCreatePage />}
                        />
                        <Route
                            path="/hr/employees/:id/edit"
                            element={<EmployeeEditPage />}
                        />
                        <Route
                            path="/hr/employees/:id"
                            element={<EmployeeDetailPage />}
                        />
                        <Route
                            path="/hr/roster"
                            element={<RosterSchedulerPage />}
                        />
                        <Route
                            path="/hr/attendance"
                            element={<AttendanceManagementPage />}
                        />
                        <Route
                            path="/hr/attendance/kiosk"
                            element={<AttendanceKioskPunchPage />}
                        />
                        <Route
                            path="/hr/leaves"
                            element={<LeaveManagementPage />}
                        />
                        <Route
                            path="/hr/biometric-devices"
                            element={<BiometricDeviceManagementPage />}
                        />
                        <Route
                            path="/payroll/structures"
                            element={<SalaryStructurePage />}
                        />
                        <Route
                            path="/payroll/pay-runs"
                            element={<PayRunManagementPage />}
                        />
                        <Route
                            path="/payroll/loans"
                            element={<PayrollLoanManagementPage />}
                        />
                        <Route
                            path="/payroll/adjustments"
                            element={<PayrollAdjustmentPage />}
                        />
                        <Route
                            path="/payroll/payslips"
                            element={<EmployeePayslipPage />}
                        />
                        <Route path={RENTAL_DASHBOARD_PATH} element={<PermissionRoute permission={RENTAL_DASHBOARD_PERMISSION}><RentalDashboardPage /></PermissionRoute>} />
                        <Route path={RESERVATION_REGISTER_PATH} element={<PermissionRoute permission={RESERVATION_PERMISSION.view}><ReservationsPage /></PermissionRoute>} />
                        <Route path={USE_REGISTER_PATH} element={<PermissionRoute permission={USE_PERMISSION.view}><VehicleUseRegisterPage /></PermissionRoute>} />
                        <Route path={CHART_REGISTER_PATH} element={<PermissionRoute permission={CHART_PERMISSION.view}><RunningChartRegisterPage /></PermissionRoute>} />
                        <Route path={EXPENSE_REGISTER_PATH} element={<PermissionRoute permission={EXPENSE_PERMISSION.view}><RentalExpensesPage /></PermissionRoute>} />
                        <Route path={FINANCE_REGISTER_PATH} element={<PermissionRoute permission={FINANCE_PERMISSION.view}><VehicleFinancePage /></PermissionRoute>} />
                        <Route path={INCIDENT_REGISTER_PATH} element={<PermissionRoute permission={INCIDENT_PERMISSION.view}><IncidentRegisterPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/customer/agreements" element={<PermissionRoute permission={agreementPermissions.customer.view}><RentalAgreementsPage key={AgreementKind.Customer} kind={AgreementKind.Customer} /></PermissionRoute>} />
                        <Route path="/vehicle-rental/owner/agreements" element={<PermissionRoute permission={agreementPermissions.owner.view}><RentalAgreementsPage key={AgreementKind.Owner} kind={AgreementKind.Owner} /></PermissionRoute>} />
                        <Route path="/vehicle-rental/customer-invoices" element={<PermissionRoute permission={agreementPermissions.customer.view}><CustomerInvoicesPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/owner-bills" element={<PermissionRoute permission={agreementPermissions.owner.view}><SupplierBillsPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/supplier-bills" element={<PermissionRoute permission={agreementPermissions.owner.view}><SupplierBillsPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/billing" element={<PermissionRoute anyOf={[agreementPermissions.customer.view, agreementPermissions.owner.view]}><RentalInvoicesAndBillsPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/vehicles/available" element={<PermissionRoute permission={USE_PERMISSION.view}><VehicleAvailabilityPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/running-chart/report" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><PermissionRoute permission={CHART_PERMISSION.view}><RentalRunningChartReportPage /></PermissionRoute></PermissionRoute>} />
                        <Route path={RENTAL_REPORTS_PATH} element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><RentalReportsPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/fleet-utilization" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><FleetUtilizationReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/work/:report" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><RentalWorkReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/revenue-licenses" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><VehicleRevenueLicenseReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/insurance-expiry" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><VehicleRevenueLicenseReportPage key="insurance" insurance /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/reconciliation" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><RentalReconciliationReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/rental-revenue" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><RentalRevenueReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/lessee-outstanding" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><LesseeOutstandingReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/owner-disbursements" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><OwnerDisbursementReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/vehicle-profitability" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><VehicleProfitabilityReportPage /></PermissionRoute>} />
                        <Route path="/vehicle-rental/reports/incidents-summary" element={<PermissionRoute permission={RENTAL_REPORTS_PERMISSION}><PermissionRoute permission={INCIDENT_PERMISSION.view}><RentalIncidentReportPage /></PermissionRoute></PermissionRoute>} />
                        <Route
                            path="/vehicle-service/jobs"
                            element={<VehicleServiceJobListPage />}
                        />
                        <Route
                            path="/vehicle-service/job-types"
                            element={<VehicleServiceJobTypeListPage />}
                        />
                        <Route
                            path="/vehicle-service/promotions"
                            element={<PromotionWorkspacePage />}
                        />
                        <Route
                            path="/vehicle-service/jobs/create"
                            element={<VehicleServiceJobCreatePage />}
                        />
                        <Route
                            path="/vehicle-service/jobs/:id/edit"
                            element={<VehicleServiceJobEditPage />}
                        />
                        <Route
                            path="/vehicle-service/jobs/:id/invoice"
                            element={<VehicleServiceInvoiceCreatePage />}
                        />
                        <Route
                            path="/vehicle-service/jobs/:id/payment"
                            element={<VehicleServicePaymentPreparePage />}
                        />
                        <Route
                            path="/vehicle-service/jobs/:id"
                            element={<VehicleServiceJobDetailPage />}
                        />
                            </Route>
                        </Route>
                        <Route path="*" element={<NotFoundPage />} />
                    </Route>
                </Route>
            </Route>
        </Route>,
    ),
);

export function AppRouter() {
    return <RouterProvider router={appRouter} />;
}
