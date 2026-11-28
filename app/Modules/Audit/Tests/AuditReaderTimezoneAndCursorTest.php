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

use InvalidArgumentException;
use Modules\Audit\Data\AuditQueryData;
use Modules\Audit\Data\AuditReadScope;
use Modules\Audit\Models\AuditLog;
use Modules\Audit\Repositories\EloquentAuditLogReader;
use Modules\Audit\Services\AuditOwnershipValidator;
use Modules\Audit\Services\AuditQueryFactory;
use Modules\Core\Contracts\OrganizationUnitDirectoryInterface;
use Modules\Core\Contracts\TenantDirectoryInterface;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Tests\TestCase;

final class AuditReaderTimezoneAndCursorTest extends TestCase
{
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
        foreach ([-1, 0, '1.5', 'not-a-number'] as $badId) {
            $badCursor = rtrim(strtr(base64_encode(json_encode(['occurred_at' => '2026-11-28T12:00:00Z', 'id' => $badId])), '+/', '-_'), '=');
            try {
                $reader->cursorPage($scope, new AuditQueryData(cursor: $badCursor));
                self::fail('Expected InvalidArgumentException for bad cursor id: '.$badId);
            } catch (InvalidArgumentException $e) {
                self::assertSame('Invalid audit cursor.', $e->getMessage());
            }
        }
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
