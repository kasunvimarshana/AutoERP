<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Reporting\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Modules\Configuration\Constants\ConfigurationKey;
use Modules\Configuration\Contracts\ConfigurationResolverInterface;
use Modules\Core\Services\DecimalMath;
use Modules\Customer\Models\Customer;
use Modules\Finance\Models\FinanceAccount;
use Modules\Finance\Models\FinanceAccountBalance;
use Modules\Finance\Models\FinanceBankReconciliation;
use Modules\Finance\Models\FinanceBudget;
use Modules\Finance\Models\FinanceJournalEntry;
use Modules\Finance\Models\FinanceLedgerEntry;
use Modules\Hr\Models\HrEmployee;
use Modules\Inventory\Enums\ValuationLayerStatus;
use Modules\Inventory\Models\InventoryAllocation;
use Modules\Inventory\Models\InventoryAllocationIssue;
use Modules\Inventory\Models\InventoryBatch;
use Modules\Inventory\Models\InventoryBatchPriceRevision;
use Modules\Inventory\Models\InventoryMovement;
use Modules\Inventory\Models\InventoryReservation;
use Modules\Inventory\Models\InventorySerialNumber;
use Modules\Inventory\Models\InventoryStockBalance;
use Modules\Inventory\Models\InventoryValuationConsumption;
use Modules\Inventory\Models\InventoryValuationLayer;
use Modules\Invoice\Enums\InvoiceDirection;
use Modules\Invoice\Models\Invoice;
use Modules\Invoice\Models\InvoiceBalance;
use Modules\Item\Models\Item;
use Modules\Payment\Enums\AllocationStatus;
use Modules\Payment\Enums\PaymentDirection;
use Modules\Payment\Enums\PaymentPostingStatus;
use Modules\Payment\Enums\PaymentSourceType;
use Modules\Payment\Models\Payment;
use Modules\Payment\Models\PaymentAllocation;
use Modules\Payment\Models\PaymentLine;
use Modules\Payment\Models\PaymentRefund;
use Modules\Payment\Models\PaymentReversal;
use Modules\Payment\Models\PaymentUnappliedBalance;
use Modules\Purchase\Models\GoodsReceiptNote;
use Modules\Purchase\Models\PurchaseDebitNote;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseReturn;
use Modules\Reporting\DTOs\ReportColumn;
use Modules\Reporting\DTOs\ReportDefinition;
use Modules\Reporting\DTOs\ReportFilter;
use Modules\Supplier\Models\Supplier;
use Modules\Supplier\Models\SupplierItemMapping;
use Modules\Tax\Models\TaxTransaction;
use Modules\UOM\Models\UnitOfMeasureModel;
use Modules\Vehicle\Models\Vehicle;
use Modules\VehicleRental\Models\CustomerAgreement;
use Modules\VehicleRental\Models\OwnerAgreement;
use Modules\VehicleRental\Models\RentalExpense;
use Modules\VehicleRental\Models\RentalReservation;
use Modules\VehicleRental\Models\RunningChart;
use Modules\VehicleRental\Models\VehicleFinanceInstallment;
use Modules\VehicleRental\Services\RentalInvoiceQuery;
use Modules\VehicleService\Enums\VehicleServiceJobStatus;
use Modules\VehicleService\Models\VehicleServiceJob;
use Modules\VehicleService\Models\VehicleServiceJobLine;
use Modules\VehicleService\Models\VehicleServiceLineEmployee;
use Modules\VehicleService\Models\VehicleServiceStatusHistory;
use Modules\Warehouse\Models\WarehouseModel;

final class ReportCatalog
{
    /** @var array<string, ReportDefinition>|null */
    private ?array $reports = null;

    public function __construct(
        private readonly VehicleServiceProfitabilityCalculator $profitability,
        private readonly DecimalMath $math,
        private readonly ConfigurationResolverInterface $configuration,
        private readonly VehicleServiceHistoryReportService $vehicleServiceHistory,
        private readonly UpcomingServicesReportService $upcomingServices,
        private readonly ServiceJobsByJobTypeReportService $serviceJobsByJobType,
        private readonly ServiceJobFeedbackReportService $serviceJobFeedbackReport,
        private readonly InventoryAgingRows $inventoryAgingRows,
        private readonly RentalInvoiceQuery $rentalInvoices,
    ) {}

    /**
     * @return array<string, ReportDefinition>
     */
    public function all(): array
    {
        return $this->reports ??= $this->build();
    }

    public function get(string $key): ReportDefinition
    {
        return $this->all()[$key] ?? throw new InvalidArgumentException("Report [{$key}] is not defined.");
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function index(): array
    {
        return array_values(array_map(fn (ReportDefinition $report): array => $report->toArray(), $this->all()));
    }

    /**
     * @return array<string, ReportDefinition>
     */
    private function build(): array
    {
        $reports = [
            $this->masters('masters.uom', 'UOM', UnitOfMeasureModel::class, [
                $this->col('code', 'Code', sort: 'code'),
                $this->col('name', 'Name', sort: 'name'),
                $this->col('category', 'Category', sort: 'category'),
                $this->col('decimal_precision', 'Precision', sort: 'decimal_precision'),
                $this->col('is_base', 'Base', format: 'boolean', sort: 'is_base'),
                $this->col('is_active', 'Active', format: 'boolean', sort: 'is_active'),
            ], ['code', 'name', 'category']),
            $this->masters('masters.item', 'Item', Item::class, [
                $this->col('code', 'Code', sort: 'code'),
                $this->col('name', 'Name', sort: 'name'),
                $this->col('item_type', 'Type', format: 'enum', sort: 'item_type'),
                $this->col('category', 'Category', 'category.name'),
                $this->col('brand', 'Brand', 'brand.name'),
                $this->col('base_uom', 'Base UOM', 'baseUom.code'),
                $this->col('tracking_type', 'Tracking', format: 'enum', sort: 'tracking_type'),
                $this->col('is_stockable', 'Stockable', format: 'boolean', sort: 'is_stockable'),
                $this->col('is_active', 'Active', format: 'boolean', sort: 'is_active'),
            ], ['code', 'name', 'category.name', 'brand.name'], ['category', 'brand', 'baseUom']),
            $this->party('masters.supplier', 'Supplier Report', Supplier::class),
            $this->party('masters.customer', 'Customer Report', Customer::class),
            $this->masters('masters.vehicle', 'Vehicle Report', Vehicle::class, [
                $this->col('vehicle_number', 'Vehicle No.', sort: 'vehicle_number'),
                $this->col('code', 'Code', sort: 'code'),
                $this->col('registration_number', 'Registration', sort: 'registration_number'),
                $this->col('make', 'Make', 'make.name'),
                $this->col('model', 'Model', 'model.name'),
                $this->col('customer', 'Customer', 'customer.name'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['vehicle_number', 'code', 'registration_number', 'make.name', 'model.name', 'customer.name'], ['make', 'model', 'customer']),
            $this->masters('masters.employee', 'Employee Report', HrEmployee::class, [
                $this->col('employee_number', 'Employee No.', sort: 'employee_number'),
                $this->col('display_name', 'Name', sort: 'display_name'),
                $this->col('department', 'Department', 'department.name'),
                $this->col('designation', 'Designation', 'designation.name'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
                $this->col('availability_status', 'Availability', format: 'enum', sort: 'availability_status'),
                $this->col('joined_date', 'Joined', format: 'date', sort: 'joined_date'),
            ], ['employee_number', 'display_name', 'email', 'department.name', 'designation.name'], ['department', 'designation'], 'joined_date'),
            $this->masters('masters.warehouse', 'Warehouse', WarehouseModel::class, [
                $this->col('code', 'Code', sort: 'code'),
                $this->col('name', 'Name', sort: 'name'),
                $this->col('warehouse_type', 'Type', sort: 'warehouse_type'),
                $this->col('is_default', 'Default', format: 'boolean', sort: 'is_default'),
                $this->col('is_active', 'Active', format: 'boolean', sort: 'is_active'),
            ], ['code', 'name', 'warehouse_type']),

            $this->inventory('inventory.low-stock', 'Low Stock Report', InventoryStockBalance::class, [
                $this->itemCol(), $this->col('warehouse', 'Warehouse', 'warehouse.name'), $this->col('location', 'Location', 'warehouseLocation.name'),
                $this->qty('quantity_available', 'Available'), $this->col('uom', 'UOM', 'item.baseUom.code'),
                new ReportColumn(
                    key: 'low_stock_threshold',
                    label: 'Low Stock Threshold',
                    format: 'decimal',
                    value: static fn (InventoryStockBalance $balance): string => is_array($balance->item?->metadata)
                        ? (string) (data_get($balance->item->metadata, 'inventory.low_stock_threshold', $balance->item->metadata['low_stock_threshold'] ?? '0.000000'))
                        : '0.000000',
                ),
            ], ['item.code', 'item.name', 'warehouse.name'], ['item', 'item.baseUom', 'warehouse', 'warehouseLocation']),
            $this->inventory('inventory.stock-movement', 'Stock Movement', InventoryMovement::class, [
                $this->col('movement_date', 'Date', format: 'date', sort: 'movement_date'), $this->itemCol(), $this->col('warehouse', 'Warehouse', 'warehouse.name'),
                $this->col('movement_type', 'Type', format: 'enum', sort: 'movement_type'), $this->col('direction', 'Direction', format: 'enum', sort: 'direction'),
                $this->qty('quantity', 'Quantity'), $this->col('uom', 'UOM', 'baseUom.code'), $this->money('total_cost', 'Cost'), $this->col('source_type', 'Source', sort: 'source_type'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['movement_number', 'item.code', 'item.name', 'warehouse.name', 'source_type'], ['item', 'baseUom', 'warehouse'], 'movement_date'),
            $this->inventory('inventory.batch-lot', 'Batch/Lot', InventoryBatch::class, [
                $this->col('batch_number', 'Batch', sort: 'batch_number'), $this->itemCol(), $this->col('manufacture_date', 'Manufactured', format: 'date', sort: 'manufacture_date'),
                $this->col('expiry_date', 'Expiry', format: 'date', sort: 'expiry_date'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['batch_number', 'lot_number', 'item.code', 'item.name'], ['item'], 'expiry_date'),
            $this->inventory('inventory.batch-expiry', 'Batch Expiry Report', InventoryBatch::class, [
                $this->col('batch_number', 'Batch', sort: 'batch_number'), $this->col('lot_number', 'Lot', sort: 'lot_number'), $this->itemCol(),
                $this->col('expiry_date', 'Expiry', format: 'date', sort: 'expiry_date'),
                new ReportColumn(
                    key: 'days_to_expiry',
                    label: 'Days To Expiry',
                    value: static fn (InventoryBatch $batch): ?int => $batch->expiry_date === null
                        ? null
                        : (int) now()->startOfDay()->diffInDays($batch->expiry_date->startOfDay(), false),
                ),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['batch_number', 'lot_number', 'item.code', 'item.name'], ['item'], 'expiry_date'),
            $this->inventory('inventory.batch-price', 'Batch Price Revisions', InventoryBatchPriceRevision::class, [
                $this->col('batch', 'Batch', 'batch.batch_number'), $this->col('lot', 'Lot', 'batch.lot_number'),
                $this->col('item', 'Item', 'batch.item.name'), $this->col('price_type', 'Price Type', format: 'enum', sort: 'price_type'),
                $this->col('currency', 'Currency', 'currency.code'), $this->col('uom', 'UOM', 'uom.code'),
                $this->money('amount', 'Price', false), $this->col('effective_from', 'Effective From', format: 'date', sort: 'effective_from'),
                $this->col('effective_to', 'Effective To', format: 'date', sort: 'effective_to'),
                $this->col('revision', 'Revision', sort: 'revision'), $this->col('is_current', 'Current', format: 'boolean', sort: 'is_current'),
            ], ['batch.batch_number', 'batch.lot_number', 'batch.item.code', 'batch.item.name'], ['batch', 'batch.item', 'currency', 'uom'], 'effective_from'),
            $this->inventory('inventory.serial', 'Serial', InventorySerialNumber::class, [
                $this->col('serial_number', 'Serial', sort: 'serial_number'), $this->itemCol(), $this->col('batch', 'Batch', 'batch.batch_number'),
                $this->col('warehouse', 'Warehouse', 'warehouse.name'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['serial_number', 'item.code', 'item.name', 'batch.batch_number', 'warehouse.name'], ['item', 'batch', 'warehouse']),
            $this->inventoryFlow('inventory.reservation', 'Reservation', InventoryReservation::class, 'reservation_date', 'quantity_reserved'),
            $this->inventoryFlow('inventory.allocation', 'Allocation', InventoryAllocation::class, 'allocation_date', 'quantity_allocated'),
            $this->inventory('inventory.valuation-layer', 'Valuation Layer', InventoryValuationLayer::class, [
                $this->itemCol(), $this->col('warehouse', 'Warehouse', 'warehouse.name'), $this->col('batch', 'Batch', 'batch.batch_number'),
                $this->col('valuation_method', 'Method', format: 'enum', sort: 'valuation_method'),
                $this->qty('original_quantity', 'Original Qty'), $this->qty('remaining_quantity', 'Remaining Qty'),
                $this->money('unit_cost', 'Unit Cost', false), $this->money('remaining_value', 'Remaining Value'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['item.code', 'item.name', 'warehouse.name', 'batch.batch_number'], ['item', 'warehouse', 'batch']),
            $this->inventoryValuation(),
            $this->inventoryAging(),
            $this->inventory('inventory.valuation-consumption', 'Valuation Consumption', InventoryValuationConsumption::class, [
                $this->col('movement', 'Issue Movement', 'issueMovement.movement_number'),
                $this->col('item', 'Item', 'valuationLayer.item.name'),
                $this->qty('quantity_consumed', 'Consumed Qty'), $this->money('unit_cost', 'Unit Cost', false),
                $this->money('total_cost', 'Consumed Cost'), $this->col('reversed_at', 'Reversed', format: 'datetime', sort: 'reversed_at'),
            ], ['issueMovement.movement_number', 'valuationLayer.item.code', 'valuationLayer.item.name'], ['issueMovement', 'valuationLayer.item']),
            $this->inventory('inventory.allocation-issue', 'Allocation Issue', InventoryAllocationIssue::class, [
                $this->col('allocation', 'Allocation', 'allocation.allocation_number'),
                $this->col('movement', 'Movement', 'movement.movement_number'),
                $this->qty('quantity_issued', 'Issued Qty'), $this->money('unit_cost', 'Unit Cost', false),
                $this->money('total_cost', 'Issue Cost'),
            ], ['allocation.allocation_number', 'movement.movement_number'], ['allocation', 'movement']),
            $this->inventory('inventory.cost', 'Inventory Cost', InventoryMovement::class, [
                $this->col('movement_date', 'Date', format: 'date', sort: 'movement_date'), $this->itemCol(),
                $this->col('movement_type', 'Type', format: 'enum', sort: 'movement_type'),
                $this->qty('quantity', 'Quantity'), $this->money('unit_cost', 'Unit Cost', false),
                $this->money('total_cost', 'Total Cost'), $this->money('balance_value_after', 'Balance Value', false),
            ], ['movement_number', 'item.code', 'item.name'], ['item'], 'movement_date'),

            $this->purchase('purchase.orders', 'Purchase Orders', PurchaseOrder::class, 'purchase_order_date', 'purchase_order_number', 'grand_total'),
            $this->purchase('purchase.grns', 'GRNs', GoodsReceiptNote::class, 'received_date', 'grn_number', 'grand_total'),
            $this->purchase('purchase.returns', 'Purchase Returns', PurchaseReturn::class, 'return_date', 'return_number', 'grand_total'),
            $this->purchase('purchase.debit-notes', 'Debit Notes', PurchaseDebitNote::class, 'debit_note_date', 'debit_note_number', 'amount'),
            $this->definition('purchase.supplier-item-mapping', 'Supplier Item Mapping', 'Purchase', SupplierItemMapping::class, [
                $this->col('supplier', 'Supplier', 'supplier.name'), $this->itemCol(), $this->col('supplier_item_code', 'Supplier Code', sort: 'supplier_item_code'),
                $this->col('supplier_item_name', 'Supplier Name', sort: 'supplier_item_name'), $this->col('uom', 'Purchase UOM', 'defaultPurchaseUom.code'),
                $this->qty('minimum_order_quantity', 'MOQ', false), $this->col('lead_time_days', 'Lead Time', sort: 'lead_time_days'), $this->col('is_preferred', 'Preferred', format: 'boolean', sort: 'is_preferred'),
            ], ['supplier.name', 'item.code', 'item.name', 'supplier_item_code', 'supplier_item_name'], ['supplier', 'item', 'defaultPurchaseUom'], includeGlobalOrganization: true),

            $this->serviceJob('vehicle-service.jobs', 'Vehicle Service Jobs'),
            $this->profitabilityReport(),
            $this->definition('vehicle-service.job-status', 'Job Status', 'Vehicle Service', VehicleServiceStatusHistory::class, [
                $this->col('changed_at', 'Changed At', format: 'datetime', sort: 'changed_at'), $this->col('job', 'Job', 'job.job_number'),
                $this->col('old_status', 'From', format: 'enum', sort: 'old_status'), $this->col('new_status', 'To', format: 'enum', sort: 'new_status'),
            ], ['job.job_number', 'old_status', 'new_status'], ['job'], 'changed_at'),
            $this->labour('vehicle-service.labour-assignment', 'Labour Assignment'),
            $this->labour('vehicle-service.technician-work', 'Technician Work'),
            $this->labour('vehicle-service.employee-commissions', 'Employee Commission Report'),
            $this->vehicleServiceHistory->definition(),
            $this->upcomingServices->definition(),
            $this->serviceJobsByJobType->definition(),
            $this->serviceJobFeedbackReport->definition(),
            $this->definition('vehicle-service.supervisor-commission', 'Supervisor Commission', 'Vehicle Service', VehicleServiceJob::class, [
                $this->col('job_date', 'Date', format: 'date', sort: 'job_date'), $this->col('job_number', 'Job', sort: 'job_number'),
                $this->col('supervisor', 'Supervisor', 'supervisor.display_name'), $this->money('supervisor_commission_value', 'Value', false),
                $this->money('supervisor_commission_amount', 'Commission'), $this->money('grand_total', 'Job Total'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['job_number', 'supervisor.display_name'], ['supervisor'], 'job_date'),
            $this->definition('vehicle-service.parts-usage', 'Parts Usage', 'Vehicle Service', VehicleServiceJobLine::class, [
                $this->col('job', 'Job', 'job.job_number'), $this->itemCol(), $this->qty('quantity', 'Quantity'), $this->money('unit_cost', 'Unit Cost', false), $this->money('line_total', 'Line Total'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['job.job_number', 'item.code', 'item.name'], ['job', 'item'], constraints: ['is_inventory_tracked' => true]),

            $this->invoice('invoice.register', 'Invoice Register', Invoice::class, 'invoice_date', 'invoice_number', 'grand_total'),
            $this->definition('invoice.balance', 'Invoice Balance', 'Invoice & Payment', InvoiceBalance::class, [
                $this->col('invoice', 'Invoice', 'invoice.invoice_number'), $this->money('invoice_total', 'Invoice Total'), $this->money('paid_amount', 'Paid'),
                $this->money('credit_allocated_amount', 'Credits'), $this->money('remaining_amount', 'Remaining'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['invoice.invoice_number'], ['invoice']),
            $this->payment('payment.register', 'Payment Register', Payment::class, 'payment_date', 'payment_number', 'total_amount'),
            $this->voucherPayment('voucher.receipts', 'Receipt Voucher Register', 'inbound'),
            $this->voucherPayment('voucher.payments', 'Payment Voucher Register', 'outbound'),
            $this->definition('payment.allocation', 'Payment Allocation', 'Invoice & Payment', PaymentAllocation::class, [
                $this->col('allocation_date', 'Date', format: 'date', sort: 'allocation_date'), $this->col('payment', 'Payment', 'payment.payment_number'),
                $this->col('invoice', 'Invoice', 'invoice.invoice_number'), $this->money('invoice_total', 'Invoice Total'), $this->money('allocated_amount', 'Allocated'),
                $this->money('invoice_balance_after', 'Balance After'), $this->col('allocation_method', 'Method', format: 'enum', sort: 'allocation_method'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['payment.payment_number', 'invoice.invoice_number'], ['payment', 'invoice'], 'allocation_date'),
            $this->definition('payment.advance', 'Advance Payment Report', 'Invoice & Payment', Payment::class, [
                $this->col('payment_date', 'Date', format: 'date', sort: 'payment_date'), $this->col('payment_number', 'Payment', sort: 'payment_number'),
                $this->col('party_type', 'Party Type', format: 'enum', sort: 'party_type'), $this->col('party_id', 'Party ID', sort: 'party_id'),
                $this->col('source_type', 'Source', format: 'enum', sort: 'source_type'), $this->col('source_id', 'Source ID', sort: 'source_id'),
                $this->money('total_amount', 'Amount'), $this->money('allocated_amount', 'Allocated'), $this->money('unapplied_amount', 'Unapplied'),
                $this->col('allocation_status', 'Allocation Status', format: 'enum', sort: 'allocation_status'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['payment_number', 'party_type', 'source_type'], [], 'payment_date', constraints: ['payment_type' => 'advance']),
            $this->definition('payment.unapplied', 'Unapplied Balance Report', 'Invoice & Payment', PaymentUnappliedBalance::class, [
                $this->col('payment', 'Payment', 'payment.payment_number'), $this->money('original_amount', 'Original'), $this->money('allocated_amount', 'Allocated'),
                $this->money('refunded_amount', 'Refunded'), $this->money('remaining_amount', 'Remaining'), $this->col('balance_type', 'Type', format: 'enum', sort: 'balance_type'),
                $this->col('party_type', 'Party Type', format: 'enum', sort: 'party_type'), $this->col('party_id', 'Party ID', sort: 'party_id'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['payment.payment_number', 'party_type'], ['payment']),
            $this->creditReport('payment.customer-credit', 'Customer Credit Report', 'customer'),
            $this->creditReport('payment.supplier-credit', 'Supplier Credit Report', 'supplier'),
            $this->definition('payment.refund', 'Refund Report', 'Invoice & Payment', PaymentRefund::class, [
                $this->col('refund_date', 'Date', format: 'date', sort: 'refund_date'), $this->col('refund_number', 'Refund', sort: 'refund_number'),
                $this->col('payment', 'Payment', 'payment.payment_number'), $this->col('party_type', 'Party Type', format: 'enum', sort: 'party_type'),
                $this->col('party_id', 'Party ID', sort: 'party_id'), $this->money('amount', 'Amount'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['refund_number', 'payment.payment_number', 'party_type'], ['payment'], 'refund_date'),
            $this->definition('payment.reversal', 'Payment Reversal Report', 'Invoice & Payment', PaymentReversal::class, [
                $this->col('reversal_date', 'Date', format: 'date', sort: 'reversal_date'), $this->col('reversal_number', 'Reversal', sort: 'reversal_number'),
                $this->col('payment', 'Payment', 'payment.payment_number'), $this->money('original_amount', 'Original'), $this->money('reversed_amount', 'Reversed'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['reversal_number', 'payment.payment_number'], ['payment'], 'reversal_date'),
            $this->voucherPaymentReversal('voucher.reversals.payment', 'Payment Reversal Voucher Register'),
            $this->paymentLineReport('payment.cheque-status', 'Cheque Status Report', ['cheque']),
            $this->paymentLineReport('payment.cheque-received', 'Cheque Received Register', ['cheque'], 'inbound'),
            $this->paymentLineReport('payment.cheque-issued', 'Cheque Issued Register', ['cheque'], 'outbound'),
            $this->paymentLineReport('payment.bank-transfer', 'Bank Transfer Report', ['bank_transfer', 'direct_debit']),
            $this->paymentLineReport('payment.bank-receipts', 'Bank Receipt Register', ['bank_transfer', 'direct_debit'], 'inbound'),
            $this->paymentLineReport('payment.bank-payments', 'Bank Payment Register', ['bank_transfer', 'direct_debit'], 'outbound'),
            $this->paymentLineReport('payment.cash-collection', 'Cash Collection Report', ['cash'], 'inbound'),
            $this->paymentLineReport('payment.cash-payments', 'Cash Payment Register', ['cash'], 'outbound'),

            $this->definition('finance.account-balances', 'Account Balances', 'Finance', FinanceAccountBalance::class, [
                $this->col('account', 'Account', 'account.code'), $this->col('account_name', 'Account Name', 'account.name'), $this->money('opening_debit', 'Opening Dr'),
                $this->money('opening_credit', 'Opening Cr'), $this->money('period_debit', 'Period Dr'), $this->money('period_credit', 'Period Cr'),
                $this->money('closing_debit', 'Closing Dr'), $this->money('closing_credit', 'Closing Cr'),
            ], ['account.code', 'account.name'], ['account']),
            $this->chartOfAccounts(),
            $this->definition('finance.journals', 'Journal Entries', 'Finance', FinanceJournalEntry::class, [
                $this->col('journal_date', 'Date', format: 'date', sort: 'journal_date'), $this->col('journal_number', 'Journal', sort: 'journal_number'),
                $this->col('journal_type', 'Type', format: 'enum', sort: 'journal_type'), $this->col('source_module', 'Source Module', sort: 'source_module'),
                $this->col('source_number', 'Source Number', sort: 'source_number'), $this->money('total_debit', 'Debit'), $this->money('total_credit', 'Credit'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['journal_number', 'description'], [], 'journal_date'),
            $this->voucherJournal('voucher.journals', 'Journal Voucher Register', 'general'),
            $this->voucherJournal('voucher.contra', 'Contra Voucher Register', 'contra'),
            $this->voucherJournal('voucher.adjustments', 'Adjustment Voucher Register', 'adjustment'),
            $this->voucherJournal('voucher.opening', 'Opening Voucher Register', 'opening'),
            $this->voucherJournal('voucher.reversals.finance', 'Finance Reversal Voucher Register', 'reversal'),
            $this->definition('finance.ledger', 'Ledger', 'Finance', FinanceLedgerEntry::class, [
                $this->col('entry_date', 'Date', format: 'date', sort: 'entry_date'), $this->col('account', 'Account', 'account.code'), $this->col('account_name', 'Account Name', 'account.name'),
                $this->col('journal', 'Journal', 'journalEntry.journal_number'), $this->col('source_module', 'Source Module', sort: 'source_module'),
                $this->col('source_number', 'Source Number', sort: 'source_number'), $this->money('debit', 'Transaction Debit', false), $this->money('credit', 'Transaction Credit', false), $this->money('base_debit', 'Base Debit'), $this->money('base_credit', 'Base Credit'), $this->money('balance_after', 'Base Balance', false),
            ], ['account.code', 'account.name', 'journalEntry.journal_number'], ['account', 'journalEntry'], 'entry_date'),
            $this->definition('finance.trial-balance', 'Trial Balance', 'Finance', FinanceAccountBalance::class, [
                $this->col('account', 'Account', 'account.code'), $this->col('account_name', 'Account Name', 'account.name'), $this->money('closing_debit', 'Debit'), $this->money('closing_credit', 'Credit'),
            ], ['account.code', 'account.name'], ['account']),
            $this->cashFlowReport(),
            $this->aging('finance.ar-aging', 'Accounts Receivable Aging', 'outbound'),
            $this->aging('finance.ap-aging', 'Accounts Payable Aging', 'inbound'),
            $this->definition('finance.bank-reconciliation', 'Bank Reconciliation Report', 'Finance', FinanceBankReconciliation::class, [
                $this->col('statement_date', 'Statement Date', format: 'date', sort: 'statement_date'),
                $this->col('statement_reference', 'Statement', sort: 'statement_reference'),
                $this->col('bank_account', 'Bank Account', 'bankAccount.code'),
                $this->money('opening_balance', 'Opening'),
                $this->money('closing_balance', 'Closing'),
                $this->money('reconciled_balance', 'Reconciled'),
                $this->col('status', 'Status', sort: 'status'),
            ], ['statement_reference', 'bankAccount.code', 'bankAccount.name'], ['bankAccount'], 'statement_date'),
            $this->definition('finance.budget-vs-actual', 'Actual vs Budget', 'Finance', FinanceBudget::class, [
                $this->col('budget_year', 'Year', sort: 'budget_year'),
                $this->col('name', 'Budget', sort: 'name'),
                $this->col('status', 'Status', sort: 'status'),
                new ReportColumn(
                    key: 'line_count',
                    label: 'Lines',
                    value: static fn (FinanceBudget $budget): int => $budget->lines->count(),
                ),
            ], ['name'], ['lines'], null),

            $this->taxTransactions('tax.transactions', 'Tax Transactions'),
            $this->taxTransactions('tax.summary', 'Tax Summary'),
            $this->taxTransactions('tax.liability', 'Tax Liability', ['payable' => true]),
            $this->taxTransactions('finance.tax-liability', 'Tax Liability Report', ['payable' => true]),
            $this->taxTransactions('finance.tax-reconciliation', 'Tax Reconciliation Report'),
            $this->taxTransactions('tax.receivable', 'Tax Receivable', ['receivable' => true]),
            $this->taxTransactions('tax.vat', 'VAT Report', ['tax_type' => 'VAT']),
            $this->taxTransactions('tax.wht', 'WHT Report', ['is_withholding' => true]),

            $this->definition('vehicle-rental.running-chart', 'Daily Running Chart', 'Vehicle Rental', RunningChart::class, [
                $this->col('starts_at', 'Date', format: 'date', sort: 'starts_at'),
                $this->col('reference', 'Chart Ref', sort: 'reference'),
                $this->col('vehicle', 'Vehicle', 'vehicleUse.vehicle_label_snapshot'),
                $this->col('driver', 'Driver', 'driver_name_snapshot'),
                $this->col('start_odometer', 'Start KM', sort: 'start_odometer'),
                $this->col('end_odometer', 'Finish KM', sort: 'end_odometer'),
                $this->col('commercial_km', 'Commercial KM', sort: 'commercial_km'),
                $this->col('garage_km', 'Garage KM', sort: 'garage_km'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['reference', 'driver_name_snapshot', 'vehicleUse.vehicle_label_snapshot'], ['vehicleUse'], 'starts_at', workspaceTimestamps: true),

            $this->definition('vehicle-rental.driver-overtime', 'Driver Overtime and Night-Out', 'Vehicle Rental', RunningChart::class, [
                $this->col('starts_at', 'Date', format: 'date', sort: 'starts_at'),
                $this->col('reference', 'Chart Ref', sort: 'reference'),
                $this->col('driver', 'Driver', 'driver_name_snapshot'),
                $this->col('vehicle', 'Vehicle', 'vehicleUse.vehicle_label_snapshot'),
                $this->col('normal_ot_minutes', 'Normal OT (min)', sort: 'normal_ot_minutes'),
                $this->col('double_ot_minutes', 'Double OT (min)', sort: 'double_ot_minutes'),
                $this->col('triple_ot_minutes', 'Triple OT (min)', sort: 'triple_ot_minutes'),
                $this->col('night_outs', 'Night Outs', sort: 'night_outs'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['reference', 'driver_name_snapshot', 'vehicleUse.vehicle_label_snapshot'], ['vehicleUse'], 'starts_at', workspaceTimestamps: true),

            $this->definition('vehicle-rental.customer-agreements', 'Customer Rental Agreements', 'Vehicle Rental', CustomerAgreement::class, [
                $this->col('reference', 'Agreement Ref', sort: 'reference'),
                $this->col('customer', 'Customer', 'party_name_snapshot'),
                $this->col('agreed_on', 'Agreed On', format: 'date', sort: 'agreed_on'),
                $this->col('starts_on', 'Starts On', format: 'date', sort: 'starts_on'),
                $this->col('ends_on', 'Ends On', format: 'date', sort: 'ends_on'),
                $this->col('basis', 'Basis', format: 'enum', sort: 'basis'),
                $this->col('driver_mode', 'Driver Mode', format: 'enum', sort: 'driver_mode'),
                $this->col('currency', 'Currency', 'currency_code_snapshot'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['reference', 'party_name_snapshot'], [], 'starts_on'),

            $this->definition('vehicle-rental.owner-agreements', 'Owner Rental Agreements', 'Vehicle Rental', OwnerAgreement::class, [
                $this->col('reference', 'Agreement Ref', sort: 'reference'),
                $this->col('owner', 'Supplier/Owner', 'party_name_snapshot'),
                new ReportColumn('vehicle', 'Vehicle', value: static fn (OwnerAgreement $agreement): string => $agreement->vehicle_registration_snapshot ?: $agreement->vehicle_number_snapshot),
                $this->col('agreed_on', 'Agreed On', format: 'date', sort: 'agreed_on'),
                $this->col('starts_on', 'Starts On', format: 'date', sort: 'starts_on'),
                $this->col('ends_on', 'Ends On', format: 'date', sort: 'ends_on'),
                $this->col('basis', 'Basis', format: 'enum', sort: 'basis'),
                $this->col('currency', 'Currency', 'currency_code_snapshot'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['reference', 'party_name_snapshot', 'vehicle_registration_snapshot', 'vehicle_number_snapshot'], [], 'starts_on'),

            $this->rentalOwnerVouchers(),

            $this->definition('vehicle-rental.reservations', 'Rental Reservations', 'Vehicle Rental', RentalReservation::class, [
                $this->col('reservation_number', 'Reservation No', sort: 'reservation_number'),
                $this->col('customer', 'Customer', 'customer_name_snapshot'),
                $this->col('requested_start_at', 'Requested Start', format: 'datetime', sort: 'requested_start_at'),
                $this->col('requested_end_at', 'Requested End', format: 'datetime', sort: 'requested_end_at'),
                $this->col('rental_mode', 'Driver Mode', format: 'enum', sort: 'rental_mode'),
                $this->col('billing_cycle', 'Cycle', format: 'enum', sort: 'billing_cycle'),
                $this->col('currency', 'Currency', 'currency_code_snapshot'),
                $this->money('estimated_amount', 'Est. Amount', false),
                $this->money('estimated_deposit_amount', 'Est. Deposit', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['reservation_number', 'customer_name_snapshot'], [], 'requested_start_at', workspaceTimestamps: true),

            $this->definition('vehicle-rental.lease-installments', 'Vehicle Lease Installments', 'Vehicle Rental', VehicleFinanceInstallment::class, [
                $this->col('installment_number', 'Installment #', sort: 'installment_number'),
                $this->col('agreement', 'Agreement', 'financeAgreement.agreement_number'),
                $this->col('vehicle', 'Vehicle', 'financeAgreement.vehicle_label_snapshot'),
                $this->col('currency', 'Currency', 'financeAgreement.currency_code_snapshot'),
                $this->col('due_date', 'Due Date', format: 'date', sort: 'due_date'),
                $this->money('principal_due', 'Principal', false),
                $this->money('interest_due', 'Interest', false),
                $this->money('fee_due', 'Fee', false),
                $this->money('total_due', 'Total Due', false),
                $this->money('paid_amount', 'Paid', false),
                $this->money('balance_due', 'Balance Due', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['financeAgreement.agreement_number', 'financeAgreement.vehicle_label_snapshot'], ['financeAgreement'], 'due_date'),

            $this->definition('vehicle-rental.expenses', 'Fleet Rental Expenses', 'Vehicle Rental', RentalExpense::class, [
                $this->col('expense_number', 'Expense No', sort: 'expense_number'),
                $this->col('expense_date', 'Date', format: 'date', sort: 'expense_date'),
                $this->col('expense_type', 'Type', format: 'enum', sort: 'expense_type'),
                $this->col('vehicle', 'Vehicle', 'vehicle_label_snapshot'),
                $this->col('currency', 'Currency', 'currency_code_snapshot'),
                $this->money('net_amount', 'Net', false),
                $this->money('tax_amount', 'Tax', false),
                $this->money('gross_amount', 'Gross', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ], ['expense_number', 'vehicle_label_snapshot', 'reference_number'], [], 'expense_date'),
        ];

        return collect($reports)->keyBy->key->all();
    }

    /**
     * @param  class-string  $model
     * @param  array<int, ReportColumn>  $columns
     * @param  array<int, string>  $search
     * @param  array<int, string>  $relations
     * @param  array<string, mixed>  $constraints
     */
    private function definition(string $key, string $title, string $group, string $model, array $columns, array $search = [], array $relations = [], ?string $dateColumn = null, bool $includeGlobalOrganization = false, array $constraints = [], bool $workspaceTimestamps = false): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: $group,
            model: $model,
            columns: $columns,
            search: $search,
            relations: $relations,
            filters: [$this->filter('status', 'Status', 'status')],
            dateColumn: $dateColumn,
            defaultSort: $dateColumn !== null && ! str_contains($dateColumn, '.') ? $dateColumn : 'id',
            includeGlobalOrganization: $includeGlobalOrganization,
            constraints: $constraints,
            workspaceTimestamps: $workspaceTimestamps,
        );
    }

    private function masters(string $key, string $title, string $model, array $columns, array $search, array $relations = [], ?string $dateColumn = null): ReportDefinition
    {
        return $this->definition($key, $title, 'Masters', $model, $columns, $search, $relations, $dateColumn, true);
    }

    /**
     * @return list<ReportDefinition>
     */
    private function taxTransactions(string $key, string $title, array $constraints = []): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Tax',
            model: TaxTransaction::class,
            columns: [
                $this->col('transaction_date', 'Date', format: 'date', sort: 'transaction_date'),
                $this->col('tax_code', 'Tax Code', sort: 'tax_code'),
                $this->col('tax_name', 'Tax Name', sort: 'tax_name'),
                $this->col('tax_type', 'Tax Type', sort: 'tax_type'),
                $this->col('source_number', 'Source Number', sort: 'source_number'),
                $this->col('party_type', 'Party Type', format: 'enum', sort: 'party_type'),
                $this->money('taxable_amount', 'Taxable'),
                $this->money('tax_amount', 'Tax'),
                $this->money('withholding_amount', 'Withholding'),
                $this->col('is_withholding', 'WHT', format: 'boolean', sort: 'is_withholding'),
            ],
            search: ['tax_code', 'tax_name', 'tax_type', 'source_number'],
            filters: [
                $this->filter('tax_type', 'Tax Type', 'tax_type'),
                $this->filter('tax_code', 'Tax Code', 'tax_code'),
                $this->filter('party_type', 'Party Type', 'party_type'),
            ],
            dateColumn: 'transaction_date',
            defaultSort: 'transaction_date',
            constraints: $constraints,
            description: 'Tax Engine transaction report export.',
            orientation: 'landscape',
        );
    }

    private function party(string $key, string $title, string $model): ReportDefinition
    {
        return $this->masters($key, $title, $model, [
            $this->col('code', 'Code', sort: 'code'), $this->col('name', 'Name', sort: 'name'), $this->col('display_name', 'Display Name', sort: 'display_name'),
            $this->col('email', 'Email', sort: 'email'), $this->col('phone', 'Phone', sort: 'phone'), $this->col('status', 'Status', format: 'enum', sort: 'status'), $this->money('credit_limit', 'Credit Limit', false),
        ], ['code', 'name', 'display_name', 'email', 'phone'], relations: ['creditProfile']);
    }

    private function inventory(string $key, string $title, string $model, array $columns, array $search, array $relations = [], ?string $dateColumn = null): ReportDefinition
    {
        return $this->definition($key, $title, 'Inventory', $model, $columns, $search, $relations, $dateColumn);
    }

    private function inventoryValuation(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'inventory.valuation',
            title: 'Inventory Valuation Report',
            group: 'Inventory',
            model: InventoryValuationLayer::class,
            columns: [
                $this->itemCol(), $this->col('warehouse', 'Warehouse', 'warehouse.name'), $this->col('batch', 'Batch', 'batch.batch_number'),
                $this->qty('remaining_quantity', 'Quantity'), $this->money('unit_cost', 'Unit Cost', false),
                $this->ageDaysColumn('Item Age (days)'), $this->money('remaining_value', 'Value'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['item.code', 'item.name'],
            relations: ['item', 'warehouse', 'batch', 'movement'],
            filters: [new ReportFilter(
                key: 'status',
                label: 'Status (optional)',
                field: 'status',
                type: 'select',
                options: array_map(
                    static fn (ValuationLayerStatus $status): array => ['value' => $status->value, 'label' => ucfirst($status->value)],
                    ValuationLayerStatus::cases(),
                ),
            )],
            dateColumn: 'movement.posted_at',
            defaultSort: 'id',
            searchLabel: 'Item Search',
            dateFilterHint: 'Date range and Item Age use the first stock entry posting date in UTC. Quantities and values are current; weighted-average balances can include later receipts.',
        );
    }

    private function inventoryAging(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'inventory.aging',
            title: 'Item Wise Ageing Report',
            group: 'Inventory',
            model: InventoryValuationLayer::class,
            columns: [
                $this->itemCol(),
                new ReportColumn('document', 'Document', path: 'source_document_label', format: 'link', hrefPath: 'source_document_url'),
                new ReportColumn(
                    key: 'transaction_at',
                    label: 'Transaction Date (UTC)',
                    format: 'datetime',
                    value: static fn (InventoryValuationLayer $layer): ?string => $layer->movement?->posted_at?->copy()->utc()->toDateTimeString(),
                ),
                $this->money('unit_cost', 'Cost Price', false),
                $this->qty('original_quantity', 'Received Qty', false),
                $this->qty('remaining_quantity', 'Stock', false),
                $this->ageDaysColumn('Days'),
                $this->col('warehouse', 'Warehouse', 'warehouse.name'),
                $this->col('location', 'Location', 'warehouseLocation.name'),
            ],
            search: ['item.code', 'item.name'],
            relations: ['item', 'warehouse', 'warehouseLocation', 'movement'],
            filters: [
                new ReportFilter('warehouse_id', 'Warehouse', 'warehouse_id'),
                new ReportFilter('warehouse_location_id', 'Location', 'warehouse_location_id'),
            ],
            dateColumn: 'movement.posted_at',
            scope: static fn (Builder $query): Builder => $query
                ->where('status', ValuationLayerStatus::Open->value)
                ->where('remaining_quantity', '>', 0),
            searchLabel: 'Item Search',
            dateFilterHint: 'Dates and Days use UTC and the first stock entry posting time. Stock is the quantity remaining today. Weighted-average rows show pooled received qty and current average cost.',
            prepareRows: function (array $layers): void {
                $this->inventoryAgingRows->prepare($layers);
            },
            excludedFilterKeys: ['warehouse_id', 'warehouse_location_id'],
        );
    }

    private function inventoryFlow(string $key, string $title, string $model, string $dateColumn, string $quantityColumn): ReportDefinition
    {
        return $this->inventory($key, $title, $model, [
            $this->col($dateColumn, 'Date', format: 'date', sort: $dateColumn), $this->itemCol(), $this->col('warehouse', 'Warehouse', 'warehouse.name'),
            $this->col('batch', 'Batch', 'batch.batch_number'), $this->qty($quantityColumn, 'Quantity'), $this->col('uom', 'UOM', 'baseUom.code'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
        ], ['item.code', 'item.name', 'warehouse.name', 'batch.batch_number'], ['item', 'baseUom', 'warehouse', 'batch'], $dateColumn);
    }

    private function purchase(string $key, string $title, string $model, string $dateColumn, string $numberColumn, string $amountColumn): ReportDefinition
    {
        return $this->definition($key, $title, 'Purchase', $model, [
            $this->col($dateColumn, 'Date', format: 'date', sort: $dateColumn), $this->col($numberColumn, 'Number', sort: $numberColumn),
            $this->col('supplier', 'Supplier', 'supplier.name'), $this->col('warehouse', 'Warehouse', 'warehouse.name'), $this->money($amountColumn, 'Amount'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
        ], [$numberColumn, 'supplier.name', 'warehouse.name'], ['supplier', 'warehouse'], $dateColumn);
    }

    private function serviceJob(string $key, string $title): ReportDefinition
    {
        return $this->definition($key, $title, 'Vehicle Service', VehicleServiceJob::class, [
            $this->col('job_date', 'Date', format: 'date', sort: 'job_date'), $this->col('job_number', 'Job', sort: 'job_number'), $this->col('customer', 'Customer', 'customer.name'),
            $this->col('vehicle', 'Vehicle', 'vehicle.vehicle_number'), $this->col('supervisor', 'Supervisor', 'supervisor.display_name'), $this->money('grand_total', 'Total'), $this->col('status', 'Status', format: 'enum', sort: 'status'),
        ], ['job_number', 'customer.name', 'vehicle.vehicle_number', 'supervisor.display_name'], ['customer', 'vehicle', 'supervisor'], 'job_date');
    }

    private function profitabilityReport(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'vehicle-service.profitability',
            title: 'Vehicle Service Profitability Report',
            group: 'Vehicle Service',
            model: VehicleServiceJob::class,
            columns: [
                $this->col('job_date', 'Date', format: 'date', sort: 'job_date'),
                $this->col('job_number', 'Job', sort: 'job_number'),
                $this->col('customer', 'Customer', 'customer.name'),
                $this->col('vehicle', 'Vehicle', 'vehicle.vehicle_number'),
                $this->calculatedMoney('revenue', 'Revenue'),
                $this->calculatedMoney('direct_cost', 'Direct Cost'),
                $this->calculatedMoney('commission', 'Commission'),
                $this->calculatedMoney('gross_profit', 'Gross Profit'),
                new ReportColumn(
                    key: 'margin',
                    label: 'Margin %',
                    format: 'decimal',
                    value: fn (VehicleServiceJob $job): string => $this->profitability->value($job, 'margin'),
                ),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['job_number', 'customer.name', 'vehicle.vehicle_number'],
            relations: ['customer', 'vehicle', 'lines', 'employeeAssignments'],
            filters: [$this->filter('status', 'Status', 'status')],
            dateColumn: 'job_date',
            defaultSort: 'job_date',
            defaultDirection: 'desc',
            description: 'Revenue, direct line cost, stored commission, gross profit, and margin by service job.',
            orientation: 'landscape',
        );
    }

    private function labour(string $key, string $title): ReportDefinition
    {
        return $this->definition($key, $title, 'Vehicle Service', VehicleServiceLineEmployee::class, [
            $this->col('assigned_at', 'Assigned', format: 'datetime', sort: 'assigned_at'), $this->col('job', 'Job', 'job.job_number'),
            $this->col('job_status', 'Job status', 'job.status', 'enum'), $this->col('employee', 'Employee', 'employee.display_name'),
            $this->qty('assigned_hours', 'Hours'), $this->money('rate', 'Rate', false),
            new ReportColumn(
                key: 'commission_amount',
                label: 'Commission',
                sortBy: 'commission_amount',
                format: 'money',
                summarize: true,
                value: static fn (VehicleServiceLineEmployee $assignment): string => $assignment->job?->status === VehicleServiceJobStatus::Cancelled
                    ? '0.000000'
                    : (string) $assignment->commission_amount,
            ),
            $this->col('completed_at', 'Completed', format: 'datetime', sort: 'completed_at'),
        ], ['job.job_number', 'employee.display_name'], ['job', 'employee'], 'assigned_at');
    }

    private function invoice(string $key, string $title, string $model, string $dateColumn, string $numberColumn, string $amountColumn): ReportDefinition
    {
        return $this->definition($key, $title, 'Invoice & Payment', $model, [
            $this->col($dateColumn, 'Date', format: 'date', sort: $dateColumn), $this->col($numberColumn, 'Number', sort: $numberColumn), $this->col('party_name', 'Party', sort: 'party_name'),
            $this->col('currency', 'Currency', 'currency_code_snapshot'), $this->col('exchange_rate', 'Exchange Rate', format: 'decimal', sort: 'exchange_rate'),
            $this->money($amountColumn, 'Amount', false), $this->money('paid_total', 'Paid', false), $this->money('balance_due', 'Balance', false), $this->col('status', 'Status', format: 'enum', sort: 'status'),
        ], [$numberColumn, 'party_name'], [], $dateColumn);
    }

    private function payment(string $key, string $title, string $model, string $dateColumn, string $numberColumn, string $amountColumn): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Invoice & Payment',
            model: $model,
            columns: [
                $this->col($dateColumn, 'Date', format: 'date', sort: $dateColumn),
                $this->col($numberColumn, 'Number', sort: $numberColumn),
                $this->col('party_type', 'Party Type', format: 'enum', sort: 'party_type'),
                $this->col('party_id', 'Party ID', sort: 'party_id'),
                $this->col('currency', 'Currency', 'currency_code_snapshot'),
                $this->col('exchange_rate', 'Exchange Rate', format: 'decimal', sort: 'exchange_rate'),
                $this->money($amountColumn, 'Amount', false),
                $this->money('allocated_amount', 'Allocated', false),
                $this->money('unapplied_amount', 'Unapplied', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: [$numberColumn, 'reference_number', 'party_type'],
            filters: [
                $this->filter('status', 'Status', 'status'),
                $this->filter('direction', 'Direction', 'direction'),
                $this->filter('party_type', 'Party Type', 'party_type'),
                $this->filter('party_id', 'Party ID', 'party_id'),
            ],
            dateColumn: $dateColumn,
            defaultSort: $dateColumn,
            defaultDirection: 'desc',
            description: 'Payment module register with allocation and unapplied balance totals.',
        );
    }

    private function voucherPayment(string $key, string $title, string $direction): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Vouchers',
            model: Payment::class,
            columns: [
                $this->col('payment_date', 'Date', format: 'date', sort: 'payment_date'),
                $this->col('payment_number', 'Voucher', sort: 'payment_number'),
                $this->col('payee_name', 'Payer / Payee', sort: 'payee_name'),
                $this->col('party_type', 'Party Type', format: 'enum', sort: 'party_type'),
                $this->col('source_type', 'Source', format: 'enum', sort: 'source_type'),
                $this->col('currency', 'Currency', 'currency_code_snapshot'),
                $this->col('exchange_rate', 'Exchange Rate', format: 'decimal', sort: 'exchange_rate'),
                $this->money('total_amount', 'Amount', false),
                $this->money('allocated_amount', 'Allocated', false),
                $this->money('unapplied_amount', 'Unallocated', false),
                $this->col('document_status', 'Document', format: 'enum', sort: 'document_status'),
                $this->col('allocation_status', 'Allocation', format: 'enum', sort: 'allocation_status'),
                $this->col('posting_status', 'Posting', format: 'enum', sort: 'posting_status'),
                $this->col('instrument_status', 'Instrument', format: 'enum', sort: 'instrument_status'),
            ],
            search: ['payment_number', 'payee_name', 'reference_number', 'source_type'],
            filters: [
                $this->filter('document_status', 'Document Status', 'document_status'),
                $this->filter('allocation_status', 'Allocation Status', 'allocation_status'),
                $this->filter('posting_status', 'Posting Status', 'posting_status'),
                $this->filter('instrument_status', 'Instrument Status', 'instrument_status'),
            ],
            dateColumn: 'payment_date',
            defaultSort: 'payment_date',
            defaultDirection: 'desc',
            scope: static fn ($query) => $query->where('direction', $direction),
            description: 'Voucher presentation register backed by Payment source records.',
            orientation: 'landscape',
        );
    }

    private function rentalOwnerVouchers(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'vehicle-rental.owner-vouchers',
            title: 'Rental Owner Payment Vouchers',
            group: 'Vehicle Rental',
            model: Payment::class,
            columns: [
                $this->col('payment_date', 'Voucher Date', format: 'date', sort: 'payment_date'),
                new ReportColumn('payment_number', 'Voucher', sortBy: 'payment_number', format: 'link', hrefPath: 'payment_url'),
                new ReportColumn('payee_name', 'Owner / Payee', value: static fn (Payment $payment): ?string => $payment->payee_name ?: ($payment->party_name_snapshot ?: $payment->party_code_snapshot)),
                new ReportColumn('bills', 'Rental Bill References', value: static fn (Payment $payment): string => $payment->allocations
                    ->pluck('invoice_number_snapshot')->filter()->unique()->implode(', ')),
                new ReportColumn('tender', 'Tender / Reference', value: static function (Payment $payment): ?string {
                    $tenders = $payment->lines->where('organization_unit_id', $payment->organization_unit_id)
                        ->map(static fn (PaymentLine $line): string => trim(implode(' ', array_filter([
                            $line->payment_method_name_snapshot,
                            $line->instrument_number ?: $line->reference_number,
                        ]))))->filter()->unique();

                    return $tenders->isEmpty() ? ($payment->cheque_number ?: $payment->reference_number) : $tenders->implode(', ');
                }),
                new ReportColumn('currency', 'Currency', value: static fn (Payment $payment): ?string => $payment->currency_code_snapshot ?: $payment->currency?->code),
                $this->money('total_amount', 'Voucher Amount', false),
                $this->money('unapplied_amount', 'Unapplied', false),
                $this->col('posting_status', 'Posting', format: 'enum', sort: 'posting_status'),
                $this->col('instrument_status', 'Instrument', format: 'enum', sort: 'instrument_status'),
            ],
            search: ['payment_number', 'payee_name', 'party_name_snapshot', 'party_code_snapshot', 'reference_number', 'cheque_number'],
            filters: [
                $this->filter('posting_status', 'Posting', 'posting_status'),
                $this->filter('instrument_status', 'Instrument', 'instrument_status'),
            ],
            dateColumn: 'payment_date',
            defaultSort: 'payment_date',
            scope: fn (Builder $payments): Builder => $payments
                ->where('direction', PaymentDirection::Outbound)
                ->where('party_type', 'supplier')
                ->whereIn('posting_status', [PaymentPostingStatus::Posted, PaymentPostingStatus::Reversed])
                ->where(fn (Builder $source): Builder => $source->where('source_type', PaymentSourceType::RentalOwnerPayment)
                    ->orWhereHas('allocations', fn (Builder $allocations): Builder => $this->rentalBillAllocations($allocations)))
                ->with([
                    'currency:id,code',
                    'lines' => fn (HasMany $lines) => $lines->orderBy('line_number'),
                    'allocations' => fn (HasMany $allocations): Builder => $this->rentalBillAllocations($allocations->getQuery())->orderBy('id'),
                ]),
            description: 'One row per posted or reversed voucher, filtered by its original payment date. Voucher amounts cover the whole payment. Rental bills show recorded allocation links, including reversed links. Use the owner statement for allocations by business date and vehicle.',
            orientation: 'landscape',
            prepareRows: static function (array $payments): void {
                foreach ($payments as $payment) {
                    $payment->setAttribute('payment_url', '/payments/'.$payment->getKey());
                }
            },
        );
    }

    private function rentalBillAllocations(Builder $allocations): Builder
    {
        $bill = $this->rentalInvoices->whereRental(Invoice::query())->select('invoices.id')
            ->whereColumn('invoices.id', 'payment_allocations.invoice_id')
            ->whereColumn('invoices.organization_unit_id', 'payment_allocations.organization_unit_id')
            ->where('invoices.direction', InvoiceDirection::Inbound)
            ->where('invoices.party_type', 'supplier')
            ->where('invoices.party_id', '=', Payment::query()->select('party_id')
                ->whereColumn('payments.id', 'payment_allocations.payment_id'));

        return $allocations->whereIn('payment_allocations.status', [AllocationStatus::Pending, AllocationStatus::Active, AllocationStatus::Reversed])
            ->whereHas('payment', fn (Builder $payment): Builder => $payment
                ->whereColumn('payments.organization_unit_id', 'payment_allocations.organization_unit_id'))
            ->whereExists($bill);
    }

    private function voucherPaymentReversal(string $key, string $title): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Vouchers',
            model: PaymentReversal::class,
            columns: [
                $this->col('reversal_date', 'Date', format: 'date', sort: 'reversal_date'),
                $this->col('reversal_number', 'Voucher', sort: 'reversal_number'),
                $this->col('payment', 'Original Payment', 'payment.payment_number'),
                $this->col('currency', 'Currency', 'payment.currency_code_snapshot'),
                $this->money('original_amount', 'Original', false),
                $this->money('reversed_amount', 'Reversed', false),
                $this->col('reason', 'Reason', sort: 'reason'),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['reversal_number', 'payment.payment_number', 'reason'],
            relations: ['payment'],
            filters: [$this->filter('status', 'Status', 'status')],
            dateColumn: 'reversal_date',
            defaultSort: 'reversal_date',
            defaultDirection: 'desc',
            description: 'Reversal vouchers backed by Payment reversal records.',
            orientation: 'landscape',
        );
    }

    private function voucherJournal(string $key, string $title, string $journalType): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Vouchers',
            model: FinanceJournalEntry::class,
            columns: [
                $this->col('journal_date', 'Date', format: 'date', sort: 'journal_date'),
                $this->col('journal_number', 'Voucher', sort: 'journal_number'),
                $this->col('source_module', 'Source Module', sort: 'source_module'),
                $this->col('source_number', 'Source Number', sort: 'source_number'),
                $this->col('description', 'Narration', sort: 'description'),
                $this->col('exchange_rate', 'Exchange Rate', format: 'decimal', sort: 'exchange_rate'),
                $this->money('total_debit', 'Transaction Debit', false),
                $this->money('total_credit', 'Transaction Credit', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['journal_number', 'source_number', 'description'],
            filters: [$this->filter('status', 'Status', 'status')],
            dateColumn: 'journal_date',
            defaultSort: 'journal_date',
            defaultDirection: 'desc',
            scope: static fn ($query) => $query->where('journal_type', $journalType),
            description: 'Voucher register backed by Finance journal source records.',
            orientation: 'landscape',
        );
    }

    private function creditReport(string $key, string $title, string $partyType): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Invoice & Payment',
            model: PaymentUnappliedBalance::class,
            columns: [
                $this->col('payment_date', 'Payment Date', 'payment.payment_date', 'date'),
                $this->col('payment', 'Payment', 'payment.payment_number'),
                $this->col('party_id', 'Party ID', sort: 'party_id'),
                $this->col('balance_type', 'Type', format: 'enum', sort: 'balance_type'),
                $this->col('currency', 'Currency', 'payment.currency_code_snapshot'),
                $this->col('exchange_rate', 'Exchange Rate', 'payment.exchange_rate', 'decimal'),
                $this->money('original_amount', 'Original', false),
                $this->money('allocated_amount', 'Allocated', false),
                $this->money('refunded_amount', 'Refunded', false),
                $this->money('remaining_amount', 'Credit', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['payment.payment_number', 'balance_type'],
            relations: ['payment'],
            filters: [$this->filter('status', 'Status', 'status')],
            dateColumn: 'payment.payment_date',
            defaultSort: 'id',
            defaultDirection: 'desc',
            scope: static fn ($query) => $query
                ->where('party_type', $partyType)
                ->where('remaining_amount', '>', '0')
                ->whereIn('balance_type', ['credit', 'overpayment', 'advance', 'deposit']),
            description: 'Open credit balances owned by Payment and available for later settlement.',
        );
    }

    /**
     * @param  list<string>  $methodTypes
     */
    private function paymentLineReport(string $key, string $title, array $methodTypes, ?string $direction = null): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Invoice & Payment',
            model: PaymentLine::class,
            columns: [
                $this->col('payment_date', 'Payment Date', 'payment.payment_date', 'date'),
                $this->col('payment', 'Payment', 'payment.payment_number'),
                $this->col('method', 'Method', 'paymentMethod.name'),
                $this->col('method_type', 'Type', 'paymentMethod.method_type', 'enum'),
                $this->col('reference_number', 'Reference', sort: 'reference_number'),
                $this->col('currency', 'Currency', 'payment.currency_code_snapshot'),
                $this->col('exchange_rate', 'Exchange Rate', 'payment.exchange_rate', 'decimal'),
                $this->money('amount', 'Amount', false),
                $this->money('cleared_amount', 'Cleared', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['payment.payment_number', 'reference_number', 'paymentMethod.name'],
            relations: ['payment', 'paymentMethod'],
            filters: [
                $this->filter('status', 'Status', 'status'),
                $this->filter('method_type', 'Payment Method', 'paymentMethod.method_type'),
            ],
            dateColumn: 'payment.payment_date',
            defaultSort: 'id',
            defaultDirection: 'desc',
            scope: static function ($query) use ($methodTypes, $direction) {
                $query->whereHas('paymentMethod', fn ($method) => $method->whereIn('method_type', $methodTypes));

                if ($direction !== null) {
                    $query->whereHas('payment', fn ($payment) => $payment->where('direction', $direction));
                }

                return $query;
            },
            description: 'Payment line settlement report driven by Payment method configuration.',
            orientation: 'landscape',
        );
    }

    private function aging(string $key, string $title, string $direction): ReportDefinition
    {
        return new ReportDefinition(
            key: $key,
            title: $title,
            group: 'Finance',
            model: InvoiceBalance::class,
            columns: [
                $this->col('invoice_number', 'Invoice', 'invoice.invoice_number'),
                $this->col('invoice_date', 'Invoice Date', 'invoice.invoice_date', 'date'),
                $this->col('due_date', 'Due Date', 'invoice.due_date', 'date'),
                new ReportColumn(
                    key: 'days_overdue',
                    label: 'Days Overdue',
                    value: fn (InvoiceBalance $balance): int => $this->agingDays($balance),
                ),
                new ReportColumn(
                    key: 'aging_bucket',
                    label: 'Aging Bucket',
                    value: function (InvoiceBalance $balance): string {
                        $days = $this->agingDays($balance);

                        return match (true) {
                            $days <= 0 => 'Current',
                            $days <= 30 => '1-30',
                            $days <= 60 => '31-60',
                            $days <= 90 => '61-90',
                            default => '90+',
                        };
                    },
                ),
                $this->col('currency', 'Currency', 'invoice.currency_code_snapshot'),
                $this->col('exchange_rate', 'Exchange Rate', 'invoice.exchange_rate', 'decimal'),
                $this->money('invoice_total', 'Invoice Total', false),
                $this->money('remaining_amount', 'Outstanding', false),
                $this->col('status', 'Status', format: 'enum', sort: 'status'),
            ],
            search: ['invoice.invoice_number'],
            relations: ['invoice'],
            defaultSort: 'id',
            defaultDirection: 'asc',
            scope: static fn ($query) => $query
                ->where('remaining_amount', '>', '0')
                ->whereHas('invoice', fn ($invoice) => $invoice
                    ->where('direction', $direction)
                    ->whereNotIn('status', ['cancelled', 'void'])),
            description: 'Outstanding invoice balances grouped by age from the Invoice source of truth.',
        );
    }

    private function agingDays(InvoiceBalance $balance): int
    {
        $dueDate = $balance->invoice?->due_date ?? $balance->invoice?->invoice_date;
        if ($dueDate === null) {
            return 0;
        }

        $tenantId = (int) $balance->tenant_id;
        $organizationUnitId = $balance->organization_unit_id === null ? null : (int) $balance->organization_unit_id;
        $timezone = (string) $this->configuration->value(
            ConfigurationKey::WORKSPACE_TIMEZONE,
            $tenantId,
            $organizationUnitId,
        );
        $today = CarbonImmutable::now($timezone)->startOfDay();
        $due = CarbonImmutable::parse($dueDate->toDateString(), $timezone)->startOfDay();
        if ($due->greaterThanOrEqualTo($today)) {
            return 0;
        }

        return (int) $due->diffInDays($today);
    }

    private function chartOfAccounts(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'finance.chart-of-accounts',
            title: 'Chart of Accounts',
            group: 'Finance',
            model: FinanceAccount::class,
            columns: [
                $this->col('code', 'Account', sort: 'code'),
                $this->col('name', 'Account Name', sort: 'name'),
                $this->col('account_type', 'Type', 'accountType.name'),
                $this->col('category', 'Category', 'accountCategory.name'),
                $this->col('parent', 'Parent', 'parent.code'),
                $this->col('normal_balance', 'Normal Balance', format: 'enum', sort: 'normal_balance'),
                $this->col('is_posting_account', 'Postable', format: 'boolean', sort: 'is_posting_account'),
                $this->col('is_active', 'Active', format: 'boolean', sort: 'is_active'),
            ],
            search: ['code', 'name', 'accountType.name', 'accountCategory.name'],
            relations: ['accountType', 'accountCategory', 'parent'],
            defaultSort: 'code',
            defaultDirection: 'asc',
        );
    }

    private function cashFlowReport(): ReportDefinition
    {
        return new ReportDefinition(
            key: 'finance.cash-flow',
            title: 'Cash Flow',
            group: 'Finance',
            model: FinanceLedgerEntry::class,
            columns: [
                $this->col('entry_date', 'Date', format: 'date', sort: 'entry_date'),
                $this->col('account', 'Cash/Bank Account', 'account.code'),
                $this->col('account_name', 'Account Name', 'account.name'),
                $this->col('source_module', 'Source Module', sort: 'source_module'),
                $this->col('source_number', 'Source Number', sort: 'source_number'),
                $this->money('base_debit', 'Inflow'),
                $this->money('base_credit', 'Outflow'),
            ],
            search: ['account.code', 'account.name', 'source_number'],
            relations: ['account'],
            dateColumn: 'entry_date',
            defaultSort: 'entry_date',
            scope: static fn ($query) => $query->whereHas('account', fn ($account) => $account
                ->where('is_cash_account', true)
                ->orWhere('is_bank_account', true)),
            description: 'Ledger-derived cash and bank account movements.',
        );
    }

    private function col(string $key, string $label, ?string $path = null, string $format = 'text', ?string $sort = null): ReportColumn
    {
        return new ReportColumn($key, $label, $path, $sort, $format);
    }

    private function qty(string $key, string $label, bool $summarize = true): ReportColumn
    {
        return new ReportColumn($key, $label, null, $key, 'decimal', $summarize);
    }

    private function money(string $key, string $label, bool $summarize = true): ReportColumn
    {
        return new ReportColumn($key, $label, null, $key, 'money', $summarize);
    }

    private function calculatedMoney(string $key, string $label): ReportColumn
    {
        return new ReportColumn(
            key: $key,
            label: $label,
            format: 'money',
            summarize: true,
            value: fn (VehicleServiceJob $job): string => $this->profitability->value($job, $key),
        );
    }

    private function itemCol(): ReportColumn
    {
        return $this->col('item', 'Item', 'item.name');
    }

    private function ageDaysColumn(string $label): ReportColumn
    {
        return new ReportColumn(
            key: 'age_days',
            label: $label,
            value: function (InventoryValuationLayer $layer): int {
                $postedAt = $layer->movement?->posted_at ?? $layer->created_at;
                if ($postedAt === null) {
                    return 0;
                }

                $tenantId = (int) $layer->tenant_id;
                $timezone = (string) $this->configuration->value(
                    ConfigurationKey::WORKSPACE_TIMEZONE,
                    $tenantId,
                );

                $today = CarbonImmutable::now($timezone)->startOfDay();
                $layerDate = CarbonImmutable::parse($postedAt)->setTimezone($timezone)->startOfDay();

                return (int) $layerDate->diffInDays($today);
            },
        );
    }

    private function filter(string $key, string $label, string $field): ReportFilter
    {
        return new ReportFilter($key, $label, $field);
    }
}
