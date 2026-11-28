<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Services;

use Modules\Audit\Constants\AuditSanitizationCheck;
use Modules\Audit\Constants\AuditValidationCheck;
use Modules\Audit\Contracts\AuditCheckConfigInterface;
use Throwable;

final class AuditCheckConfig implements AuditCheckConfigInterface
{
    private const DEFAULT_SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'password_hash',
        'passphrase',
        'secret',
        'client_secret',
        'token',
        'access_token',
        'refresh_token',
        'id_token',
        'csrf_token',
        'authorization',
        'bearer',
        'cookie',
        'session',
        'session_id',
        'api_key',
        'private_key',
        'card_number',
        'cvv',
        'cvc',
        'pin',
        'otp',
        'one_time_password',
        'recovery_code',
    ];

    /** @var array<string, bool> */
    private array $validationOverrides = [];

    /** @var array<string, bool> */
    private array $sanitizationOverrides = [];

    public function isValidationEnabled(): bool
    {
        return (bool) $this->getConfig('audit.validation.enabled', true);
    }

    public function isValidationCheckEnabled(AuditValidationCheck|string $check): bool
    {
        if (! $this->isValidationEnabled()) {
            return false;
        }

        $canonical = $check instanceof AuditValidationCheck ? $check : AuditValidationCheck::tryFrom((string) $check);
        $key = $canonical !== null ? $canonical->value : (is_string($check) ? $check : '');

        if ($key === '') {
            return false;
        }

        if (array_key_exists($key, $this->validationOverrides)) {
            return $this->validationOverrides[$key];
        }

        return (bool) $this->getConfig("audit.validation.checks.{$key}", true);
    }

    public function isSanitizationEnabled(): bool
    {
        return (bool) $this->getConfig('audit.sanitization.enabled', true);
    }

    public function isSanitizationCheckEnabled(AuditSanitizationCheck|string $check): bool
    {
        if (! $this->isSanitizationEnabled()) {
            return false;
        }

        $canonical = $check instanceof AuditSanitizationCheck ? $check : AuditSanitizationCheck::tryFrom((string) $check);
        $key = $canonical !== null ? $canonical->value : (is_string($check) ? $check : '');

        if ($key === '') {
            return false;
        }

        if (array_key_exists($key, $this->sanitizationOverrides)) {
            return $this->sanitizationOverrides[$key];
        }

        return (bool) $this->getConfig("audit.sanitization.checks.{$key}", true);
    }

    public function setValidationCheck(AuditValidationCheck|string $check, bool $enabled): void
    {
        $key = $check instanceof AuditValidationCheck ? $check->value : (string) $check;
        $this->validationOverrides[$key] = $enabled;
    }

    public function setSanitizationCheck(AuditSanitizationCheck|string $check, bool $enabled): void
    {
        $key = $check instanceof AuditSanitizationCheck ? $check->value : (string) $check;
        $this->sanitizationOverrides[$key] = $enabled;
    }

    public function resetOverrides(): void
    {
        $this->validationOverrides = [];
        $this->sanitizationOverrides = [];
    }

    public function maxJsonBytes(): int
    {
        return max(1, (int) $this->getConfig('audit.payload.max_json_bytes', 65_536));
    }

    public function maxDepth(): int
    {
        return max(1, (int) $this->getConfig('audit.payload.max_depth', 8));
    }

    public function maxItemsPerLevel(): int
    {
        return max(1, (int) $this->getConfig('audit.payload.max_items_per_level', 200));
    }

    public function maxStringLength(): int
    {
        return max(1, (int) $this->getConfig('audit.payload.max_string_length', 4_000));
    }

    public function maxTags(): int
    {
        return max(1, (int) $this->getConfig('audit.payload.max_tags', 20));
    }

    public function maxTagLength(): int
    {
        return max(1, (int) $this->getConfig('audit.payload.max_tag_length', 100));
    }

    public function redactedValue(): string
    {
        return (string) $this->getConfig('audit.payload.redacted_value', '[REDACTED]');
    }

    /** @return list<string> */
    public function sensitiveKeys(): array
    {
        $keys = $this->getConfig('audit.payload.sensitive_keys', self::DEFAULT_SENSITIVE_KEYS);

        return is_array($keys) ? array_values(array_filter($keys, is_string(...))) : self::DEFAULT_SENSITIVE_KEYS;
    }

    private function getConfig(string $key, mixed $default = null): mixed
    {
        try {
            if (function_exists('app') && app()->bound('config')) {
                return config($key, $default);
            }
        } catch (Throwable) {
            // Container not booted in pure unit tests
        }

        return $default;
    }
}
