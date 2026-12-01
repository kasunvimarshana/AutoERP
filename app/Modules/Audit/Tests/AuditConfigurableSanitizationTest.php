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

use DateTimeImmutable;
use InvalidArgumentException;
use JsonSerializable;
use Modules\Audit\Constants\AuditSanitizationCheck;
use Modules\Audit\Contracts\AuditCheckConfigInterface;
use Modules\Audit\Services\AuditCheckConfig;
use Modules\Audit\Services\AuditPayloadSanitizer;
use Stringable;
use Tests\TestCase;

enum SampleAuditTestBackedEnum: string
{
    case Active = 'active';
}

enum SampleAuditTestUnitEnum
{
    case Pending;
}

final class SampleAuditJsonSerializable implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return ['serialized' => 'yes', 'password' => 'secret'];
    }
}

final class SampleAuditStringable implements Stringable
{
    public function __toString(): string
    {
        return 'stringable-value';
    }
}

final class AuditConfigurableSanitizationTest extends TestCase
{
    public function test_payload_keys_are_normalized_safely_and_credential_variants_are_redacted(): void
    {
        $sanitizer = new AuditPayloadSanitizer;
        $result = $sanitizer->sanitize([
            'API_KEY' => 'api credential',
            'clientAccessToken' => 'access credential',
            'headers[AUTHORIZATION]' => 'bearer credential',
            "pass\0word" => 'password',
            "broken\xFF" => "value\0",
            'session_timeout_minutes' => 35,
        ]);

        self::assertSame([
            'API_KEY' => '[REDACTED]',
            'clientAccessToken' => '[REDACTED]',
            'headers[AUTHORIZATION]' => '[REDACTED]',
            'password' => '[REDACTED]',
            mb_convert_encoding("broken\xFF", 'UTF-8', 'UTF-8') => 'value',
            'session_timeout_minutes' => 35,
        ], $result);
        $sanitizer->assertPayloadSize($result, null, []);
    }

    public function test_normalizing_payload_keys_does_not_silently_overwrite_evidence(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate keys after encoding normalization');

        (new AuditPayloadSanitizer)->sanitize(["a\0b" => 'first', 'ab' => 'second']);
    }

    public function test_check_overrides_use_one_instance_and_are_cleared_with_the_scope(): void
    {
        $config = app(AuditCheckConfig::class);
        self::assertSame($config, app(AuditCheckConfigInterface::class));
        $config->setSanitizationCheck('redact_sensitive_keys', false);
        self::assertSame(['password' => 'fixture'], app(AuditPayloadSanitizer::class)->sanitize(['password' => 'fixture']));

        $this->app->forgetScopedInstances();
        self::assertSame(['password' => '[REDACTED]'], app(AuditPayloadSanitizer::class)->sanitize(['password' => 'fixture']));
    }

    public function test_redact_sensitive_keys_can_be_disabled_independently(): void
    {
        $payload = ['password' => 'supersecret', 'username' => 'alice'];

        $sanitizer = new AuditPayloadSanitizer;
        $redacted = $sanitizer->sanitize($payload);
        self::assertSame('[REDACTED]', $redacted['password']);
        self::assertSame('alice', $redacted['username']);

        config()->set('audit.sanitization.checks.redact_sensitive_keys', false);
        $notRedacted = $sanitizer->sanitize($payload);
        self::assertSame('supersecret', $notRedacted['password']);
        self::assertSame('alice', $notRedacted['username']);
    }

    public function test_max_depth_can_be_disabled_independently(): void
    {
        config()->set('audit.payload.max_depth', 2);
        $deepPayload = ['level1' => ['level2' => ['level3' => 'value']]];

        $sanitizer = new AuditPayloadSanitizer;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('nesting depth');
        $sanitizer->sanitize($deepPayload);
    }

    public function test_max_depth_check_disabled_allows_deep_payloads(): void
    {
        config()->set('audit.payload.max_depth', 2);
        config()->set('audit.sanitization.checks.max_depth', false);
        $deepPayload = ['level1' => ['level2' => ['level3' => 'value']]];

        $sanitizer = new AuditPayloadSanitizer;
        $result = $sanitizer->sanitize($deepPayload);
        self::assertSame('value', $result['level1']['level2']['level3']);
    }

    public function test_max_items_per_level_can_be_disabled_independently(): void
    {
        config()->set('audit.payload.max_items_per_level', 2);
        $largeArray = ['a' => 1, 'b' => 2, 'c' => 3];

        $sanitizer = new AuditPayloadSanitizer;

        try {
            $sanitizer->sanitize($largeArray);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('items per level', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.max_items_per_level', false);
        $result = $sanitizer->sanitize($largeArray);
        self::assertCount(3, $result);
    }

    public function test_max_string_length_can_be_disabled_independently(): void
    {
        config()->set('audit.payload.max_string_length', 10);
        $payload = ['note' => 'This string is definitely longer than 10 characters'];

        $sanitizer = new AuditPayloadSanitizer;

        try {
            $sanitizer->sanitize($payload);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('character limit', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.max_string_length', false);
        $result = $sanitizer->sanitize($payload);
        self::assertSame('This string is definitely longer than 10 characters', $result['note']);
    }

    public function test_allowed_types_whitelist_and_polymorphic_handling(): void
    {
        $sanitizer = new AuditPayloadSanitizer;

        $payload = [
            'backed_enum' => SampleAuditTestBackedEnum::Active,
            'unit_enum' => SampleAuditTestUnitEnum::Pending,
            'date' => new DateTimeImmutable('2026-11-28 15:00:00+00:00'),
            'serializable' => new SampleAuditJsonSerializable,
            'stringable' => new SampleAuditStringable,
        ];

        $result = $sanitizer->sanitize($payload);
        self::assertSame('active', $result['backed_enum']);
        self::assertSame('Pending', $result['unit_enum']);
        self::assertSame('2026-11-28T15:00:00+00:00', $result['date']);
        self::assertSame('yes', $result['serializable']['serialized']);
        self::assertSame('[REDACTED]', $result['serializable']['password']);
        self::assertSame('stringable-value', $result['stringable']);
    }

    public function test_allowed_types_disabled_allows_arbitrary_objects(): void
    {
        $unknownObject = new class
        {
            public string $title = 'Arbitrary';
        };

        $sanitizer = new AuditPayloadSanitizer;

        try {
            $sanitizer->sanitize(['obj' => $unknownObject]);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('only arrays, scalars, enums, dates', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.allowed_types', false);
        $result = $sanitizer->sanitize(['obj' => $unknownObject]);
        self::assertSame('Arbitrary', $result['obj']['title']);
    }

    public function test_max_payload_size_can_be_disabled_independently(): void
    {
        config()->set('audit.payload.max_json_bytes', 30);
        $sanitizer = new AuditPayloadSanitizer;

        try {
            $sanitizer->assertPayloadSize(['key' => 'very long payload content exceeding thirty bytes'], null, []);
            self::fail('Expected InvalidArgumentException was not thrown.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('limit', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.max_payload_size', false);
        $sanitizer->assertPayloadSize(['key' => 'very long payload content exceeding thirty bytes'], null, []);
        self::assertTrue(true);
    }

    public function test_tag_checks_can_be_disabled_independently(): void
    {
        config()->set('audit.payload.max_tag_length', 5);
        config()->set('audit.payload.max_tags', 2);
        $sanitizer = new AuditPayloadSanitizer;

        // Tag string type
        try {
            /** @phpstan-ignore-next-line */
            $sanitizer->sanitizeTags([123]);
            self::fail('Expected InvalidArgumentException for non-string tag.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('strings', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.tag_string_type', false);
        /** @phpstan-ignore-next-line */
        $stringified = $sanitizer->sanitizeTags([123]);
        self::assertSame(['123'], $stringified);

        // Tag length
        try {
            $sanitizer->sanitizeTags(['verylongtag']);
            self::fail('Expected InvalidArgumentException for long tag.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('characters', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.tag_length', false);
        $longTagAllowed = $sanitizer->sanitizeTags(['verylongtag']);
        self::assertSame(['verylongtag'], $longTagAllowed);

        // Tag count
        try {
            $sanitizer->sanitizeTags(['tag1', 'tag2', 'tag3']);
            self::fail('Expected InvalidArgumentException for tag count limit.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('at most', $e->getMessage());
        }

        config()->set('audit.sanitization.checks.tag_count', false);
        $manyTagsAllowed = $sanitizer->sanitizeTags(['tag1', 'tag2', 'tag3']);
        self::assertSame(['tag1', 'tag2', 'tag3'], $manyTagsAllowed);
    }

    public function test_global_sanitization_toggle_disables_all_sanitization(): void
    {
        config()->set('audit.sanitization.enabled', false);

        $sanitizer = new AuditPayloadSanitizer;
        $payload = [
            'password' => 'plaintext-password',
            'deep' => ['a' => ['b' => ['c' => ['d' => ['e' => ['f' => ['g' => ['h' => ['i' => 1]]]]]]]]],
        ];

        $result = $sanitizer->sanitize($payload);
        self::assertSame('plaintext-password', $result['password']);

        $sanitizer->assertPayloadSize($payload, null, []);
        self::assertTrue(true);
    }

    public function test_circular_object_references_are_detected_and_handled_cleanly(): void
    {
        $a = new \stdClass;
        $b = new \stdClass;
        $a->b = $b;
        $b->a = $a;

        config()->set('audit.sanitization.checks.allowed_types', false);
        $sanitizer = new AuditPayloadSanitizer;

        $result = $sanitizer->sanitize(['root' => $a]);
        self::assertIsArray($result);
        self::assertSame('[CIRCULAR_REFERENCE: stdClass]', $result['root']['b']['a']);
    }

    public function test_arrayable_objects_are_properly_serialized(): void
    {
        $collection = collect(['key1' => 'value1', 'password' => 'secret123']);
        $sanitizer = new AuditPayloadSanitizer;

        $result = $sanitizer->sanitize(['data' => $collection]);
        self::assertSame('value1', $result['data']['key1']);
        self::assertSame('[REDACTED]', $result['data']['password']);
    }

    public function test_resources_and_closures_handling(): void
    {
        $handle = fopen('php://memory', 'r');
        $closure = static fn () => 'test';
        $sanitizer = new AuditPayloadSanitizer;

        // Rejected when AllowedTypes check is enabled
        try {
            $sanitizer->sanitize(['stream' => $handle]);
            self::fail('Expected InvalidArgumentException for resource');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('only arrays, scalars', $e->getMessage());
        }

        try {
            $sanitizer->sanitize(['closure' => $closure]);
            self::fail('Expected InvalidArgumentException for closure');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('only arrays, scalars', $e->getMessage());
        }

        // Gracefully converted when AllowedTypes is disabled
        config()->set('audit.sanitization.checks.allowed_types', false);
        $result = $sanitizer->sanitize(['stream' => $handle, 'closure' => $closure]);
        fclose($handle);

        self::assertSame('[resource: stream]', $result['stream']);
        self::assertSame('[Closure]', $result['closure']);
    }

    public function test_null_byte_sanitization_in_strings(): void
    {
        $sanitizer = new AuditPayloadSanitizer;
        $result = $sanitizer->sanitize(['payload' => "hello\0world"]);
        self::assertSame('helloworld', $result['payload']);
    }

    public function test_programmatic_in_memory_overrides(): void
    {
        $config = new AuditCheckConfig;
        $config->setSanitizationCheck(AuditSanitizationCheck::RedactSensitiveKeys, false);

        $sanitizer = new AuditPayloadSanitizer($config);
        $result = $sanitizer->sanitize(['password' => 'secret']);
        self::assertSame('secret', $result['password']);

        $config->resetOverrides();
        $resultReset = $sanitizer->sanitize(['password' => 'secret']);
        self::assertSame('[REDACTED]', $resultReset['password']);
    }
}
