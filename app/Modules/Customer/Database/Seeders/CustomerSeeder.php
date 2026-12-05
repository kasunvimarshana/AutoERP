<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Customer\Database\Seeders;

use Database\Seeders\Concerns\ResolvesSeedContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Customer\DTOs\CustomerCreditProfileData;
use Modules\Customer\Models\Customer;
use Modules\Customer\Models\CustomerCategory;
use Modules\Customer\Models\CustomerCategoryAssignment;
use Modules\Customer\Services\CustomerCreditProfileService;
use Modules\Sequence\Repositories\SequenceRepositoryInterface;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class CustomerSeeder extends Seeder
{
    use ResolvesSeedContext;

    public function run(): void
    {
        if (! Schema::hasTable('customers')) {
            return;
        }

        $tenant = $this->defaultTenant();
        $organizationUnit = $this->defaultOrganizationUnit($tenant);
        if ($tenant === null) {
            return;
        }

        DB::transaction(function () use ($tenant, $organizationUnit): void {
            $category = CustomerCategory::query()->updateOrCreate(
                ['tenant_id' => $tenant->getKey(), 'code' => 'GENERAL'],
                [
                    'organization_unit_id' => $organizationUnit?->getKey(),
                    'parent_id' => null,
                    'name' => 'General Customers',
                    'description' => 'Default customer category.',
                    'is_active' => true,
                    'sort_order' => 1,
                ],
            );

            $customer = Customer::query()->updateOrCreate(
                ['tenant_id' => $tenant->getKey(), 'customer_number' => 'CUS-000001'],
                [
                    'organization_unit_id' => $organizationUnit?->getKey(),
                    'code' => 'CUS-WALKIN',
                    'name' => 'Walk-in Customer',
                    'display_name' => 'Walk-in Customer',
                    'customer_type' => 'retail',
                    'status' => 'active',
                    'email' => 'customer@example.com',
                    'default_currency_id' => $this->defaultCurrency()?->getKey(),
                    'is_tax_exempt' => false,
                    'marketing_consent' => false,
                    'preferred_communication_channel' => 'email',
                    'notes' => 'Default customer for local development and testing.',
                    'metadata' => ['seed_source' => 'customer_module'],
                ],
            );

            $creditProfiles = app(CustomerCreditProfileService::class);
            if ($creditProfiles->get($customer) === null) {
                $creditProfiles->set($customer, new CustomerCreditProfileData(
                    creditAllowed: false,
                ));
            }

            if (Schema::hasTable('customer_category_assignments')) {
                CustomerCategoryAssignment::query()->updateOrCreate(
                    [
                        'customer_id' => $customer->getKey(),
                        'customer_category_id' => $category->getKey(),
                    ],
                    [
                        'tenant_id' => $tenant->getKey(),
                        'organization_unit_id' => $organizationUnit?->getKey(),
                    ],
                );
            }

            if (Schema::hasTable('sequences')) {
                $tenantId = (int) $tenant->getKey();
                $sequences = app(SequenceRepositoryInterface::class);
                $existing = $sequences->findByScope($tenantId, null, 'customer', null);
                if ($existing === null) {
                    $sequences->insertIfMissing([
                        'tenant_id' => $tenantId,
                        'document_type' => 'customer',
                        'scope_key' => app(SequenceDomainServiceInterface::class)->scopeKey(null, null),
                        'organization_unit_id' => null,
                        'prefix' => 'CUS-',
                        'suffix' => '',
                        'padding' => 6,
                        'next_number' => 2,
                        'period_type' => 'infinite',
                        'period_value' => null,
                        'row_version' => 1,
                        'metadata' => ['seed_source' => 'customer_module'],
                    ]);
                }

                $sequence = $sequences->findByScopeForUpdate($tenantId, null, 'customer', null);
                if ($sequence !== null && (int) $sequence->require('next_number') === 1) {
                    $sequences->updateNextNumberWithVersion($sequence->id(), (int) $sequence->require('row_version'), 2);
                }
            }
        }, 3);
    }
}
