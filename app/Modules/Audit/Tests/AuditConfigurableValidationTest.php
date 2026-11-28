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
use Modules\Audit\Constants\AuditActorType;
use Modules\Audit\Constants\AuditEventCategory;
use Modules\Audit\Constants\AuditValidationCheck;
use Modules\Audit\Data\AuditEventData;
use Modules\Audit\Data\PlatformAuditActorData;
use Modules\Audit\Data\SystemAuditEventData;
use Modules\Audit\Services\AuditCheckConfig;
use Modules\Audit\Services\AuditEventValidator;
use Tests\TestCase;

final class AuditConfigurableValidationTest extends TestCase
{
    public function test_event_category_check_can_be_disabled_independently(): void
    {
        $validator = new AuditEventValidator;
        $event = new AuditEventData(
            eventName: 'custom.event.occurred',
            eventCategory: 'custom_category',
            sourceModule: 'custom_module',
            subjectType: 'order',
            subjectId: '123',
        );

        try {
            $validator->validate($event);
            self::fail('Expected InvalidArgumentException for unknown category.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('category', $e->getMessage());
        }

        config()->set('audit.validation.checks.event_category', false);
        $validator->validate($event);
        self::assertTrue(true);
    }

    public function test_event_name_check_can_be_disabled_independently(): void
    {
        $validator = new AuditEventValidator;
        $invalidEvent = new AuditEventData(
            eventName: 'UPPERCASE_EVENT_NAME_WITH_SPACES ',
            eventCategory: AuditEventCategory::DATA,
            sourceModule: 'audit',
            subjectType: 'order',
            subjectId: '123',
        );

        try {
            $validator->validate($invalidEvent);
            self::fail('Expected InvalidArgumentException for non-canonical event name.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('event name', $e->getMessage());
        }

        config()->set('audit.validation.checks.event_name', false);
        $validator->validate($invalidEvent);
        self::assertTrue(true);
    }

    public function test_source_co_presence_check_can_be_disabled_independently(): void
    {
        $validator = new AuditEventValidator;
        $event = new AuditEventData(
            eventName: 'order.updated',
            eventCategory: AuditEventCategory::DATA,
            sourceModule: 'orders',
            subjectType: 'order',
            subjectId: '123',
            sourceType: 'import_batch',
            sourceId: null, // missing sourceId!
        );

        try {
            $validator->validate($event);
            self::fail('Expected InvalidArgumentException for missing sourceId.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('source type and source identifier', $e->getMessage());
        }

        config()->set('audit.validation.checks.source_co_presence', false);
        $validator->validate($event);
        self::assertTrue(true);
    }

    public function test_platform_actor_checks_can_be_disabled_independently(): void
    {
        $validator = new AuditEventValidator;
        $actor = new PlatformAuditActorData(
            actorType: 'unregistered_type',
            actorId: 'admin-1',
            actorName: 'Admin',
            impersonatorUserId: -5,
        );

        try {
            $validator->validatePlatformActor($actor);
            self::fail('Expected InvalidArgumentException for unsupported actor type.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('actor type', $e->getMessage());
        }

        config()->set('audit.validation.checks.platform_actor_type', false);

        try {
            $validator->validatePlatformActor($actor);
            self::fail('Expected InvalidArgumentException for negative impersonator ID.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsStringIgnoringCase('impersonator', $e->getMessage());
        }

        config()->set('audit.validation.checks.platform_impersonator', false);
        $validator->validatePlatformActor($actor);
        self::assertTrue(true);
    }

    public function test_system_actor_checks_can_be_disabled_independently(): void
    {
        $validator = new AuditEventValidator;
        $systemEvent = new SystemAuditEventData(
            event: new AuditEventData(
                eventName: 'cron.job.executed',
                eventCategory: AuditEventCategory::SYSTEM,
                sourceModule: 'scheduler',
                subjectType: 'task',
                subjectId: '99',
            ),
            tenantId: -1,
            organizationUnitId: null,
            actorType: AuditActorType::USER, // User type is rejected for system events by default
            actorId: 'scheduler',
            actorName: 'Cron Daemon',
        );

        try {
            $validator->validateSystem($systemEvent);
            self::fail('Expected InvalidArgumentException for USER actor type on system event.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('non-user actor type', $e->getMessage());
        }

        config()->set('audit.validation.checks.system_actor_type', false);

        try {
            $validator->validateSystem($systemEvent);
            self::fail('Expected InvalidArgumentException for negative tenant ID.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Tenant identifier must be positive', $e->getMessage());
        }

        config()->set('audit.validation.checks.system_tenant_scope', false);
        $validator->validateSystem($systemEvent);
        self::assertTrue(true);
    }

    public function test_global_validation_toggle_disables_all_validations(): void
    {
        config()->set('audit.validation.enabled', false);

        $validator = new AuditEventValidator;
        $invalidEvent = new AuditEventData(
            eventName: 'INVALID EVENT NAME!!',
            eventCategory: 'bogus_category',
            sourceModule: 'INVALID MODULE',
            subjectType: 'INVALID TYPE',
            subjectId: '',
        );

        $validator->validate($invalidEvent);
        self::assertTrue(true);
    }

    public function test_programmatic_in_memory_overrides_and_reset(): void
    {
        $config = new AuditCheckConfig;
        $config->setValidationCheck(AuditValidationCheck::EventCategory, false);

        $validator = new AuditEventValidator($config);
        $event = new AuditEventData(
            eventName: 'custom.event',
            eventCategory: 'custom_unregistered_category',
            sourceModule: 'custom',
            subjectType: 'order',
            subjectId: '1',
        );

        $validator->validate($event);
        self::assertTrue(true);

        $config->resetOverrides();
        try {
            $validator->validate($event);
            self::fail('Expected InvalidArgumentException after reset');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('category', $e->getMessage());
        }
    }

    public function test_empty_string_source_type_does_not_fail_as_required(): void
    {
        $validator = new AuditEventValidator;
        $event = new AuditEventData(
            eventName: 'order.created',
            eventCategory: AuditEventCategory::DATA,
            sourceModule: 'orders',
            subjectType: 'order',
            subjectId: '123',
            sourceType: '',
            sourceId: '',
        );

        $validator->validate($event);
        self::assertTrue(true);
    }
}
