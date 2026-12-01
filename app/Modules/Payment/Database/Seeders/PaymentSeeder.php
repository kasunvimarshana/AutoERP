<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Payment\Database\Seeders;

use Illuminate\Database\Seeder;
use Modules\Core\Contracts\TenantExecutionContextInterface;
use Modules\Payment\Models\ChequeTemplate;
use Modules\Payment\Models\PaymentMethod;
use Modules\Tenant\Models\TenantModel;

final class PaymentSeeder extends Seeder
{
    public function run(TenantExecutionContextInterface $context): void
    {
        $seed = function (int $tenantId) use ($context): void {
            $context->runForTenant($tenantId, function () use ($tenantId): void {
                (new ChequeTemplate)->getConnection()->transaction(function () use ($tenantId): void {
                    TenantModel::query()->lockForUpdate()->findOrFail($tenantId);
                    $this->seedDefaultMethods($tenantId);
                    $this->seedChequeTemplates($tenantId);
                }, 3);
            });
        };
        if ($context->tenantId() !== null) {
            $seed($context->tenantId());

            return;
        }
        $context->runAsControlPlane(function () use ($seed): void {
            foreach (TenantModel::query()->select('id')->lazyById() as $tenant) {
                $seed((int) $tenant->getKey());
            }
        });
    }

    private function seedDefaultMethods(int $tenantId): void
    {
        $methods = [
            ['CASH', 'Cash', 'cash', 'both', false, false, 10],
            ['CHEQUE', 'Cheque', 'cheque', 'both', true, true, 20],
            ['BANK_TRANSFER', 'Bank Transfer', 'bank_transfer', 'both', true, true, 30],
            ['CARD', 'Card', 'card', 'both', true, true, 40],
            ['MOBILE_WALLET', 'Mobile Wallet', 'mobile_wallet', 'both', true, false, 50],
            ['DIRECT_DEBIT', 'Direct Debit', 'direct_debit', 'both', true, true, 60],
            ['OTHER', 'Other', 'other', 'both', false, false, 999],
        ];

        foreach ($methods as [$code, $name, $type, $direction, $requiresReference, $requiresInstrumentDetails, $sortOrder]) {
            PaymentMethod::withTrashed()->firstOrCreate(
                ['tenant_id' => $tenantId, 'organization_unit_id' => null, 'code' => $code],
                [
                    'scope_key' => 'tenant:'.$tenantId,
                    'name' => $name,
                    'method_type' => $type,
                    'direction_allowed' => $direction,
                    'requires_reference' => $requiresReference,
                    'requires_instrument_details' => $requiresInstrumentDetails,
                    'is_active' => true,
                    'sort_order' => $sortOrder,
                    'metadata' => ['seed_source' => 'payment_module'],
                ],
            );
        }
    }

    private function seedChequeTemplates(int $tenantId): void
    {
        $templates = [
            [
                'template_name' => 'Standard CTS-2010 Cheque',
                'bank_name' => 'Standard CTS-2010',
                'page_width_mm' => 203.200,
                'page_height_mm' => 88.900,
                'date_x_mm' => 152.000,
                'date_y_mm' => 12.000,
                'payee_x_mm' => 25.000,
                'payee_y_mm' => 29.000,
                'amount_x_mm' => 152.000,
                'amount_y_mm' => 42.000,
                'amount_words_x_mm' => 30.000,
                'amount_words_y_mm' => 37.000,
                'font_size' => 11.00,
                'font_family' => 'Arial',
                'is_default' => true,
                'metadata' => [
                    'date_format' => 'd/m/Y',
                    'date_letter_spacing' => 4.5,
                    'crossing_type' => 'ac_payee',
                    'crossing_x_mm' => 18,
                    'crossing_y_mm' => 10,
                    'bearer_strike_through' => true,
                    'bearer_x_mm' => 170,
                    'bearer_y_mm' => 30,
                    'amount_words_line_2_x_mm' => 20,
                    'amount_words_line_2_y_mm' => 45,
                    'amount_prefix' => '**',
                    'amount_suffix' => '**',
                    'currency_code' => 'LKR',
                    'memo_x_mm' => 25,
                    'memo_y_mm' => 72,
                ],
            ],
            [
                'template_name' => 'Commercial Bank Standard Cheque',
                'bank_name' => 'Commercial Bank of Ceylon',
                'page_width_mm' => 203.200,
                'page_height_mm' => 88.900,
                'date_x_mm' => 152.000,
                'date_y_mm' => 11.000,
                'payee_x_mm' => 25.000,
                'payee_y_mm' => 28.500,
                'amount_x_mm' => 152.000,
                'amount_y_mm' => 42.000,
                'amount_words_x_mm' => 32.000,
                'amount_words_y_mm' => 37.000,
                'font_size' => 11.00,
                'font_family' => 'Arial',
                'is_default' => false,
                'metadata' => [
                    'date_format' => 'd/m/Y',
                    'date_letter_spacing' => 4.5,
                    'crossing_type' => 'ac_payee',
                    'crossing_x_mm' => 18,
                    'crossing_y_mm' => 10,
                    'bearer_strike_through' => true,
                    'bearer_x_mm' => 172,
                    'bearer_y_mm' => 29.5,
                    'amount_words_line_2_x_mm' => 18,
                    'amount_words_line_2_y_mm' => 45,
                    'amount_prefix' => '**',
                    'amount_suffix' => '**',
                    'currency_code' => 'LKR',
                ],
            ],
            [
                'template_name' => 'Sampath Bank Cheque',
                'bank_name' => 'Sampath Bank',
                'page_width_mm' => 203.200,
                'page_height_mm' => 88.900,
                'date_x_mm' => 150.000,
                'date_y_mm' => 12.000,
                'payee_x_mm' => 26.000,
                'payee_y_mm' => 29.000,
                'amount_x_mm' => 150.000,
                'amount_y_mm' => 44.000,
                'amount_words_x_mm' => 30.000,
                'amount_words_y_mm' => 38.000,
                'font_size' => 11.00,
                'font_family' => 'Arial',
                'is_default' => false,
                'metadata' => [
                    'date_format' => 'd/m/Y',
                    'date_letter_spacing' => 4.8,
                    'crossing_type' => 'ac_payee',
                    'crossing_x_mm' => 18,
                    'crossing_y_mm' => 12,
                    'bearer_strike_through' => true,
                    'bearer_x_mm' => 170,
                    'bearer_y_mm' => 30,
                    'amount_words_line_2_x_mm' => 18,
                    'amount_words_line_2_y_mm' => 46,
                    'amount_prefix' => '**',
                    'amount_suffix' => '**',
                    'currency_code' => 'LKR',
                ],
            ],
            [
                'template_name' => 'HNB Cheque',
                'bank_name' => 'Hatton National Bank',
                'page_width_mm' => 203.200,
                'page_height_mm' => 88.900,
                'date_x_mm' => 152.000,
                'date_y_mm' => 10.500,
                'payee_x_mm' => 24.000,
                'payee_y_mm' => 28.000,
                'amount_x_mm' => 152.000,
                'amount_y_mm' => 41.500,
                'amount_words_x_mm' => 30.000,
                'amount_words_y_mm' => 36.500,
                'font_size' => 11.00,
                'font_family' => 'Arial',
                'is_default' => false,
                'metadata' => [
                    'date_format' => 'd/m/Y',
                    'date_letter_spacing' => 4.5,
                    'crossing_type' => 'ac_payee',
                    'crossing_x_mm' => 16,
                    'crossing_y_mm' => 10,
                    'bearer_strike_through' => true,
                    'bearer_x_mm' => 172,
                    'bearer_y_mm' => 29,
                    'amount_words_line_2_x_mm' => 16,
                    'amount_words_line_2_y_mm' => 44.5,
                    'amount_prefix' => '**',
                    'amount_suffix' => '**',
                    'currency_code' => 'LKR',
                ],
            ],
            [
                'template_name' => 'BOC Standard Cheque',
                'bank_name' => 'Bank of Ceylon',
                'page_width_mm' => 203.200,
                'page_height_mm' => 88.900,
                'date_x_mm' => 151.000,
                'date_y_mm' => 11.500,
                'payee_x_mm' => 25.000,
                'payee_y_mm' => 29.500,
                'amount_x_mm' => 151.000,
                'amount_y_mm' => 43.000,
                'amount_words_x_mm' => 32.000,
                'amount_words_y_mm' => 38.500,
                'font_size' => 11.00,
                'font_family' => 'Arial',
                'is_default' => false,
                'metadata' => [
                    'date_format' => 'd/m/Y',
                    'date_letter_spacing' => 4.7,
                    'crossing_type' => 'ac_payee',
                    'crossing_x_mm' => 18,
                    'crossing_y_mm' => 11,
                    'bearer_strike_through' => true,
                    'bearer_x_mm' => 171,
                    'bearer_y_mm' => 30.5,
                    'amount_words_line_2_x_mm' => 18,
                    'amount_words_line_2_y_mm' => 46.5,
                    'amount_prefix' => '**',
                    'amount_suffix' => '**',
                    'currency_code' => 'LKR',
                ],
            ],
            [
                'template_name' => 'Continuous Voucher Cheque (1/3 A4)',
                'bank_name' => null,
                'page_width_mm' => 210.000,
                'page_height_mm' => 99.000,
                'date_x_mm' => 155.000,
                'date_y_mm' => 12.000,
                'payee_x_mm' => 25.000,
                'payee_y_mm' => 34.000,
                'amount_x_mm' => 160.000,
                'amount_y_mm' => 45.000,
                'amount_words_x_mm' => 25.000,
                'amount_words_y_mm' => 55.000,
                'font_size' => 12.00,
                'font_family' => 'Arial',
                'is_default' => false,
                'metadata' => [
                    'date_format' => 'd/m/Y',
                    'crossing_type' => 'ac_payee',
                    'crossing_x_mm' => 15,
                    'crossing_y_mm' => 10,
                    'bearer_strike_through' => true,
                    'bearer_x_mm' => 155,
                    'bearer_y_mm' => 36,
                    'amount_words_line_2_x_mm' => 25,
                    'amount_words_line_2_y_mm' => 62,
                    'amount_prefix' => '**',
                    'amount_suffix' => '**',
                    'currency_code' => 'LKR',
                    'memo_x_mm' => 25,
                    'memo_y_mm' => 75,
                ],
            ],
        ];

        $hasDefault = ChequeTemplate::query()->whereNull('organization_unit_id')->where('is_default', true)->exists();
        foreach ($templates as $tpl) {
            $isDefault = $tpl['is_default'] && ! $hasDefault;
            ChequeTemplate::withTrashed()->firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'organization_unit_id' => null,
                    'template_name' => $tpl['template_name'],
                ],
                [
                    'bank_name' => $tpl['bank_name'],
                    'page_width_mm' => $tpl['page_width_mm'],
                    'page_height_mm' => $tpl['page_height_mm'],
                    'date_x_mm' => $tpl['date_x_mm'],
                    'date_y_mm' => $tpl['date_y_mm'],
                    'payee_x_mm' => $tpl['payee_x_mm'],
                    'payee_y_mm' => $tpl['payee_y_mm'],
                    'amount_x_mm' => $tpl['amount_x_mm'],
                    'amount_y_mm' => $tpl['amount_y_mm'],
                    'amount_words_x_mm' => $tpl['amount_words_x_mm'],
                    'amount_words_y_mm' => $tpl['amount_words_y_mm'],
                    'font_size' => $tpl['font_size'],
                    'font_family' => $tpl['font_family'],
                    'is_default' => $isDefault,
                    'is_active' => true,
                    'default_scope_key' => $isDefault ? 'tenant:'.$tenantId : null,
                    'metadata' => $tpl['metadata'],
                    'row_version' => 1,
                ],
            );
        }
    }
}
