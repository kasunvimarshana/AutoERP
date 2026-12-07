<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\VehicleRental\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Core\Tenancy\TenantFeature;
use Modules\Payment\Constants\PaymentPermission;
use Modules\Reporting\Services\ReportingAuthorizationService;
use Modules\User\Constants\UserGuard;
use Modules\User\Constants\UserOrganizationUnitStatus;
use Modules\VehicleRental\Data\AgreementContext;
use Modules\VehicleRental\Enums\AgreementAction;
use Modules\VehicleRental\Enums\AgreementKind;
use Modules\VehicleRental\Enums\VehicleUseAction;
use Modules\VehicleRental\Services\AgreementService;
use Modules\VehicleRental\Services\RentalAuthorization;
use Modules\VehicleRental\Services\VehicleUseService;
use Tests\Support\ActiveTenantSubscriptionFixture;
use Tests\Support\CurrencyFixture;
use Tests\Support\OrganizationUnitFixture;
use Tests\Support\TenantAuthenticationFixture;
use Tests\Support\TenantUserFixture;

trait BuildsRentalFixture
{
    protected string $rentalRoot = '/api/v1/vehicle-rental';

    protected string $fixturePassword = 'secret-password';

    protected function fixture(): array
    {
        $code = Str::upper(Str::random(10));
        $currency = CurrencyFixture::create(['name' => 'Rental '.$code, 'symbol' => 'R']);
        $tenant = DB::table('tenants')->insertGetId(['uuid' => (string) Str::uuid(), 'code' => $code, 'name' => $code, 'slug' => strtolower($code), 'status' => 'active', 'status_changed_at' => now(), 'base_currency_id' => $currency, 'created_at' => now(), 'updated_at' => now()]);
        $org = OrganizationUnitFixture::create(['tenant_id' => $tenant, 'code' => $code, 'name' => 'Rental '.$code]);
        $actor = TenantUserFixture::create(['tenant_id' => $tenant, 'email' => strtolower($code).'@example.test']);
        $customer = DB::table('customers')->insertGetId(['tenant_id' => $tenant, 'customer_number' => $code, 'code' => $code, 'name' => 'Customer '.$code, 'customer_type' => 'individual', 'status' => 'active']);
        $supplier = DB::table('suppliers')->insertGetId(['tenant_id' => $tenant, 'supplier_number' => $code, 'code' => $code, 'name' => 'Owner '.$code, 'supplier_type' => 'individual', 'status' => 'active']);
        $vehicle = DB::table('vehicles')->insertGetId(['tenant_id' => $tenant, 'vehicle_number' => $code, 'registration_number' => $code, 'status' => 'active']);
        $input = ['reference' => 'AG-'.$code, 'party_id' => $customer, 'currency_id' => $currency, 'agreed_on' => '2026-09-01', 'starts_on' => '2026-09-07', 'ends_on' => null, 'basis' => 'monthly', 'driver_mode' => 'self_drive', 'terms' => ['excess_km_rate' => '90']];

        return [new AgreementContext($tenant, $org, $actor), $input, array_replace($input, ['party_id' => $supplier, 'vehicle_id' => $vehicle, 'terms' => ['excess_km_rate' => '60', 'included_km' => '0']])];
    }

    protected function loginFixture(?array $permissions = null, ?array $modules = null): array
    {
        [$context, $customer, $owner] = $this->fixture();
        ActiveTenantSubscriptionFixture::create($context->tenantId, $modules ?? [TenantFeature::VEHICLE_RENTAL]);
        DB::table('user_organization_units')->insert(['tenant_id' => $context->tenantId, 'organization_unit_id' => $context->organizationUnitId, 'user_id' => $context->actorId, 'status' => UserOrganizationUnitStatus::ACTIVE, 'is_default' => true, 'default_marker' => UserOrganizationUnitStatus::DEFAULT_MARKER, 'row_version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $email = DB::table('users')->where('id', $context->actorId)->value('email');
        TenantAuthenticationFixture::provision($context->tenantId, $context->actorId, $email);
        $this->grant($context, $permissions ?? array_keys(RentalAuthorization::descriptions()));
        $this->flushHeaders();
        $token = $this->withHeader('X-Tenant-Id', (string) $context->tenantId)->postJson('/api/v1/auth/login', ['organization_unit_id' => $context->organizationUnitId, 'identifier' => $email, 'password' => $this->fixturePassword])->assertOk()->json('token');
        $this->withToken($token);

        return [$context, $customer, $owner];
    }

    protected function grant(AgreementContext $context, array $permissions): void
    {
        $allDescriptions = RentalAuthorization::descriptions() + PaymentPermission::descriptions() + ReportingAuthorizationService::descriptions();
        foreach ($permissions as $name) {
            $permission = DB::table('permissions')->insertGetId([
                'tenant_id' => $context->tenantId,
                'name' => $name,
                'guard_name' => UserGuard::TENANT_API,
                'module' => 'VehicleRental',
                'description' => $allDescriptions[$name] ?? $name,
                'row_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('user_permissions')->insert([
                'tenant_id' => $context->tenantId,
                'user_id' => $context->actorId,
                'permission_id' => $permission,
                'row_version' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function activeFixture(callable $work): void
    {
        [$context, $customer, $owner] = $this->fixture();
        $this->withTenantExecutionContext($context->tenantId, function () use ($context, $customer, $owner, $work): void {
            $agreements = app(AgreementService::class);
            $c = $agreements->create(AgreementKind::Customer, $context, $customer);
            $o = $agreements->create(AgreementKind::Owner, $context, $owner);
            $c = $agreements->change(AgreementKind::Customer, $context, $c->id, $c->row_version, AgreementAction::Activate);
            $o = $agreements->change(AgreementKind::Owner, $context, $o->id, $o->row_version, AgreementAction::Activate);
            $input = ['vehicle_id' => $owner['vehicle_id'], 'owner_agreement_id' => $o->id, 'starts_at' => '2026-09-07T09:00:00+05:30', 'ends_at' => '2026-09-08T09:00:00+05:30'];
            $work($context, $c, $o, $input);
        });
    }

    private function custodyFixture(callable $work): void
    {
        $this->activeFixture(function ($context, $customer, $owner, $input) use ($work): void {
            $s = app(VehicleUseService::class);
            $use = $s->plan($context, $customer->id, $customer->row_version, $input);
            $use = $s->transition($context, $use->id, $use->row_version, VehicleUseAction::Handover, ['occurred_at' => $input['starts_at'], 'odometer' => '100', 'reason' => 'Collected']);
            $facts = ['reference' => 'CHART-A', 'starts_at' => '2026-09-07T09:00:15+05:30', 'ends_at' => '2026-09-07T17:00:30+05:30', 'start_odometer' => '100', 'end_odometer' => '150.25', 'garage_km' => '0', 'normal_ot_minutes' => 90];
            $work($context, $use, $facts);
        });
    }
}
