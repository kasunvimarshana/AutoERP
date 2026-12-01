<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Tests;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Audit\Data\AuditQueryData;
use Modules\Audit\Data\AuditReadScope;
use Modules\Audit\Models\AuditLog;
use Modules\Audit\Repositories\EloquentAuditLogReader;
use Modules\Audit\Services\AuditOwnershipValidator;
use Modules\Audit\Services\AuditQueryFactory;
use Modules\Audit\Services\AuditRequestContextResolver;
use Modules\Core\Contracts\OrganizationUnitDirectoryInterface;
use Modules\Core\Contracts\TenantDirectoryInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Tests\TestCase;

final class AuditReaderTimezoneAndCursorTest extends TestCase
{
    public function test_cli_request_placeholder_does_not_create_http_evidence(): void
    {
        $this->app->instance('request', Request::create('/'));

        $snapshot = app(AuditRequestContextResolver::class)->resolve();
        self::assertNull($snapshot['request_id']);
        self::assertNull($snapshot['request_method']);
        self::assertNull($snapshot['route_path']);
    }

    public function test_cursor_decoding_rejects_malformed_input_gracefully(): void
    {
        $reader = new EloquentAuditLogReader(new AuditLog);
        $scope = new AuditReadScope(tenantId: 1, organizationUnitId: null, tenantWide: true);

        // Invalid base64
        try {
            $reader->cursorPage($scope, new AuditQueryData(cursor: '!!!not-base-64!!!'));
            self::fail('Expected InvalidArgumentException for malformed cursor');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid audit cursor.', $e->getMessage());
        }

        // Valid base64, but not JSON
        $badJson = rtrim(strtr(base64_encode('plain text'), '+/', '-_'), '=');
        try {
            $reader->cursorPage($scope, new AuditQueryData(cursor: $badJson));
            self::fail('Expected InvalidArgumentException for non-JSON cursor payload');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid audit cursor.', $e->getMessage());
        }

        // Valid JSON, but missing required keys
        $missingKeys = rtrim(strtr(base64_encode(json_encode(['foo' => 'bar'])), '+/', '-_'), '=');
        try {
            $reader->cursorPage($scope, new AuditQueryData(cursor: $missingKeys));
            self::fail('Expected InvalidArgumentException for missing keys');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid audit cursor.', $e->getMessage());
        }

        // Valid JSON with keys, but invalid date string
        $badDate = rtrim(strtr(base64_encode(json_encode(['occurred_at' => 'not-a-valid-date-ever', 'id' => 1])), '+/', '-_'), '=');
        try {
            $reader->cursorPage($scope, new AuditQueryData(cursor: $badDate));
            self::fail('Expected InvalidArgumentException for invalid date string');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Invalid audit cursor.', $e->getMessage());
        }

        // Invalid IDs (negative, zero, float string)
        foreach ([-1, 0, '1.5', 'not-a-number', (string) PHP_INT_MAX.'0'] as $badId) {
            $badCursor = rtrim(strtr(base64_encode(json_encode(['occurred_at' => '2026-11-28T12:00:00Z', 'id' => $badId])), '+/', '-_'), '=');
            try {
                $reader->cursorPage($scope, new AuditQueryData(cursor: $badCursor));
                self::fail('Expected InvalidArgumentException for bad cursor id: '.$badId);
            } catch (InvalidArgumentException $e) {
                self::assertSame('Invalid audit cursor.', $e->getMessage());
            }
        }

        foreach (['', 'now', '2026-02-30T00:00:00+00:00', '2026-01-01T25:00:00+00:00'] as $invalidDate) {
            $cursor = rtrim(strtr(base64_encode(json_encode(['occurred_at' => $invalidDate, 'id' => 1])), '+/', '-_'), '=');
            try {
                $reader->cursorPage($scope, new AuditQueryData(cursor: $cursor));
                self::fail('Expected an invalid audit cursor to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Invalid audit cursor.', $exception->getMessage());
            }
        }
    }

    public function test_date_boundaries_are_resolved_independently_across_civil_time_transitions(): void
    {
        $resolver = $this->createMock(TimezoneResolverInterface::class);
        $resolver->method('resolve')->willReturnOnConsecutiveCalls('America/Sao_Paulo', 'Pacific/Apia');
        $factory = new AuditQueryFactory($resolver);

        $day = $factory->fromValidated(['from_date' => '2018-11-04', 'to_date' => '2018-11-04']);
        self::assertSame('2018-11-04T03:00:00+00:00', $day->fromUtc?->format(DATE_ATOM));
        self::assertSame('2018-11-05T02:00:00+00:00', $day->toUtcExclusive?->format(DATE_ATOM));

        $skipped = $factory->fromValidated(['from_date' => '2011-12-30', 'to_date' => '2011-12-30']);
        self::assertSame($skipped->fromUtc?->getTimestamp(), $skipped->toUtcExclusive?->getTimestamp());
    }

    public function test_query_factory_handles_invalid_timezone_gracefully(): void
    {
        $resolver = $this->createMock(TimezoneResolverInterface::class);
        $resolver->method('resolve')->willReturn('Invalid/Non_Existent_Timezone');

        $factory = new AuditQueryFactory($resolver);
        $query = $factory->fromValidated([
            'from_date' => '2026-11-28',
            'to_date' => '2026-11-28',
        ]);

        self::assertNotNull($query->fromUtc);
        self::assertNotNull($query->toUtcExclusive);
        self::assertSame('UTC', $query->fromUtc->getTimezone()->getName());
    }

    public function test_ownership_validator_checks_can_be_disabled_independently(): void
    {
        $tenants = $this->createMock(TenantDirectoryInterface::class);
        $tenants->method('summary')->willReturn(null); // Tenant not found!

        $orgUnits = $this->createMock(OrganizationUnitDirectoryInterface::class);
        $orgUnits->method('ownershipSummary')->willReturn(null); // Org not found!

        $validator = new AuditOwnershipValidator($tenants, $orgUnits);

        // By default, missing tenant throws
        try {
            $validator->validateSystemScope(tenantId: 999, organizationUnitId: null);
            self::fail('Expected InvalidArgumentException for missing tenant');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('tenant scope does not exist', $e->getMessage());
        }

        // When disabled, missing tenant does not throw
        config()->set('audit.validation.checks.ownership_tenant_exists', false);
        $result = $validator->validateSystemScope(tenantId: 999, organizationUnitId: null);
        self::assertNull($result['tenant_name']);

        // Missing org unit throws by default when check is enabled
        try {
            $validator->validateSystemScope(tenantId: 999, organizationUnitId: 888);
            self::fail('Expected InvalidArgumentException for missing organization unit');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('organization unit does not belong', $e->getMessage());
        }

        // When disabled, missing org unit does not throw
        config()->set('audit.validation.checks.ownership_organization_scope', false);
        $resultWithOrg = $validator->validateSystemScope(tenantId: 999, organizationUnitId: 888);
        self::assertNull($resultWithOrg['organization_unit_name']);
    }
}
