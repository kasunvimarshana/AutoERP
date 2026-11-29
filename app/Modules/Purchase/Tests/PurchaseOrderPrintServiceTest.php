<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Purchase\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Services\DecimalMath;
use Modules\OrganizationUnit\Contracts\OrganizationUnitLegalProfileReaderInterface;
use Modules\Purchase\Enums\PurchaseOrderStatus;
use Modules\Purchase\Models\PurchaseOrder;
use Modules\Purchase\Models\PurchaseOrderLine;
use Modules\Purchase\Services\PurchaseOrderPrintService;
use Modules\ReferenceData\Contracts\CurrencyDirectoryInterface;
use Modules\ReferenceData\Models\CurrencyModel;
use Tests\Support\CurrencyFixture;
use Tests\TestCase;

final class PurchaseOrderPrintServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_order_print_uses_dynamic_currency_decimal_precision(): void
    {
        $tenantId = $this->tenantId();

        $this->withTenantExecutionContext($tenantId, function () use ($tenantId): void {
            $jpyId = CurrencyFixture::create([
                'code' => 'JPY',
                'name' => 'Japanese Yen',
                'symbol' => '¥',
                'decimal_places' => 0,
            ]);
            $kwdId = CurrencyFixture::create([
                'code' => 'KWD',
                'name' => 'Kuwaiti Dinar',
                'symbol' => 'KD',
                'decimal_places' => 3,
            ]);
            $usdId = CurrencyFixture::create([
                'code' => 'USD',
                'name' => 'US Dollar',
                'symbol' => '$',
                'decimal_places' => 2,
            ]);

            $profiles = $this->createMock(OrganizationUnitLegalProfileReaderInterface::class);
            $service = new PurchaseOrderPrintService($profiles, new DecimalMath, app(CurrencyDirectoryInterface::class));

            // 1. Zero decimals (JPY)
            $jpyOrder = $this->orderFixture($tenantId, $jpyId, '500.000000', '500.000000');
            $jpyDoc = $service->viewData($jpyOrder)['document'];
            self::assertSame('500', $jpyDoc['amounts']['grand_total']['amount']);
            self::assertSame('¥ 500', $jpyDoc['amounts']['grand_total']['display']);
            self::assertSame(0, $jpyDoc['currency']['decimal_places']);
            self::assertSame('500', $jpyDoc['lines'][0]['total']['amount']);

            // 2. Three decimals (KWD)
            $kwdOrder = $this->orderFixture($tenantId, $kwdId, '1.250000', '1.250000');
            $kwdDoc = $service->viewData($kwdOrder)['document'];
            self::assertSame('1.250', $kwdDoc['amounts']['grand_total']['amount']);
            self::assertSame('KD 1.250', $kwdDoc['amounts']['grand_total']['display']);
            self::assertSame(3, $kwdDoc['currency']['decimal_places']);
            self::assertSame('1.250', $kwdDoc['lines'][0]['total']['amount']);

            // 3. Two decimals (USD)
            $usdOrder = $this->orderFixture($tenantId, $usdId, '1250.500000', '1250.500000');
            $usdDoc = $service->viewData($usdOrder)['document'];
            self::assertSame('1,250.50', $usdDoc['amounts']['grand_total']['amount']);
            self::assertSame('$ 1,250.50', $usdDoc['amounts']['grand_total']['display']);
            self::assertSame(2, $usdDoc['currency']['decimal_places']);
            self::assertSame('1,250.50', $usdDoc['lines'][0]['total']['amount']);
        });
    }

    private function orderFixture(int $tenantId, int $currencyId, string $subtotal, string $grandTotal): PurchaseOrder
    {
        $currency = CurrencyModel::query()->findOrFail($currencyId);

        $uomSuffix = Str::upper(Str::random(4));
        $uomId = (int) DB::table('unit_of_measures')->insertGetId([
            'tenant_id' => $tenantId,
            'row_version' => 1,
            'code' => 'PCS-'.$uomSuffix,
            'name' => 'Pieces '.$uomSuffix,
            'symbol' => 'pcs',
            'type' => 'unit',
            'category' => 'quantity',
            'decimal_precision' => 2,
            'allow_fractional_quantity' => false,
            'is_base' => true,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $itemId = (int) DB::table('items')->insertGetId([
            'tenant_id' => $tenantId,
            'code' => 'ITM-'.Str::upper(Str::random(5)),
            'name' => 'Test Item',
            'item_type' => 'stock',
            'tracking_type' => 'none',
            'costing_method' => 'fifo',
            'base_uom_id' => $uomId,
            'is_stockable' => true,
            'is_combo' => false,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $order = new PurchaseOrder;
        $order->forceFill([
            'tenant_id' => $tenantId,
            'purchase_order_number' => 'PO-'.Str::upper(Str::random(6)),
            'purchase_order_date' => '2026-06-15',
            'status' => PurchaseOrderStatus::Draft->value,
            'currency_id' => $currencyId,
            'exchange_rate' => '1.000000',
            'subtotal' => $subtotal,
            'discount_total' => '0.000000',
            'tax_total' => '0.000000',
            'charge_total' => '0.000000',
            'adjustment_total' => '0.000000',
            'grand_total' => $grandTotal,
        ]);
        $order->save();
        $order->setRelation('currency', $currency);

        $line = new PurchaseOrderLine;
        $line->forceFill([
            'tenant_id' => $tenantId,
            'purchase_order_id' => $order->getKey(),
            'item_id' => $itemId,
            'ordered_uom_id' => $uomId,
            'base_uom_id' => $uomId,
            'line_number' => 1,
            'description' => 'Test Item',
            'ordered_quantity' => '1.000',
            'remaining_quantity' => '1.000',
            'unit_price' => $subtotal,
            'discount_amount' => '0.000000',
            'tax_amount' => '0.000000',
            'line_total' => $subtotal,
        ]);
        $line->save();

        $order->setRelation('lines', collect([$line]));

        return $order;
    }

    private function tenantId(): int
    {
        $suffix = Str::upper(Str::random(8));

        return (int) DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'code' => 'TEN-PO-'.$suffix,
            'name' => 'PO Tenant '.$suffix,
            'slug' => 'po-tenant-'.Str::lower($suffix),
            'status' => 'active',
            'status_changed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
