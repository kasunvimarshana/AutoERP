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

use BackedEnum;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use InvalidArgumentException;
use JsonSerializable;
use Modules\Audit\Constants\AuditSanitizationCheck;
use Modules\Audit\Contracts\AuditCheckConfigInterface;
use Stringable;
use Throwable;
use UnitEnum;

final class AuditPayloadSanitizer
{
    private const HARD_RECURSION_LIMIT = 64;

    private readonly AuditCheckConfigInterface $config;

    public function __construct(?AuditCheckConfigInterface $config = null)
    {
        $this->config = $config ?? new AuditCheckConfig;
    }

    /** @param array<string, mixed>|null $payload @return array<string, mixed>|null */
    public function sanitize(?array $payload): ?array
    {
        if ($payload === null) {
            return null;
        }

        if (! $this->config->isSanitizationEnabled()) {
            return $payload;
        }

        /** @var array<string, mixed> $sanitized */
        $sanitized = $this->sanitizeValue($payload, 0, []);

        return $sanitized;
    }

    /** @param list<string> $tags @return list<string> */
    public function sanitizeTags(array $tags): array
    {
        if (! $this->config->isSanitizationEnabled()) {
            return array_values($tags);
        }

        $checkType = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::TagStringType);
        $checkLength = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::TagLength);
        $checkCount = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::TagCount);
        $checkEncoding = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::SanitizeEncoding);

        $limit = $this->config->maxTags();
        $maxTagLength = $this->config->maxTagLength();
        $resolved = [];

        foreach ($tags as $tag) {
            if (! is_string($tag)) {
                if ($checkType) {
                    throw new InvalidArgumentException('Audit event tags must be strings.');
                }

                if (is_scalar($tag) || $tag instanceof Stringable || (is_object($tag) && method_exists($tag, '__toString'))) {
                    $tag = (string) $tag;
                } else {
                    continue;
                }
            }

            if ($checkEncoding) {
                $tag = str_replace("\0", '', $tag);
                $tag = mb_convert_encoding($tag, 'UTF-8', 'UTF-8');
            }

            $tag = trim($tag);
            if ($tag === '') {
                continue;
            }

            if ($checkLength && mb_strlen($tag) > $maxTagLength) {
                throw new InvalidArgumentException("Audit event tags may not exceed {$maxTagLength} characters.");
            }

            $resolved[] = $tag;
        }

        $resolved = array_values(array_unique($resolved));
        if ($checkCount && count($resolved) > $limit) {
            throw new InvalidArgumentException("Audit event may contain at most {$limit} tags.");
        }

        return $resolved;
    }

    public function assertPayloadSize(?array $changes, ?array $metadata, array $tags): void
    {
        if (! $this->config->isSanitizationEnabled()) {
            return;
        }

        if (! $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::MaxPayloadSize)) {
            return;
        }

        $encoded = json_encode([
            'changes' => $changes,
            'metadata' => $metadata,
            'tags' => $tags,
        ], JSON_THROW_ON_ERROR);

        $maxBytes = $this->config->maxJsonBytes();
        if (strlen($encoded) > $maxBytes) {
            throw new InvalidArgumentException("Audit payload exceeds the {$maxBytes}-byte limit.");
        }
    }

    /**
     * @param  array<int, true>  $visited
     */
    private function sanitizeValue(mixed $value, int $depth, array $visited): mixed
    {
        $checkDepth = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::MaxDepth);
        $maxDepth = $this->config->maxDepth();

        if ($checkDepth && $depth > $maxDepth) {
            throw new InvalidArgumentException("Audit payload exceeds the maximum nesting depth of {$maxDepth}.");
        }

        if ($depth > self::HARD_RECURSION_LIMIT) {
            return '[MAX_DEPTH_REACHED]';
        }

        if (is_array($value)) {
            $checkItems = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::MaxItemsPerLevel);
            $maxItems = $this->config->maxItemsPerLevel();

            if ($checkItems && count($value) > $maxItems) {
                throw new InvalidArgumentException("Audit payload arrays may contain at most {$maxItems} items per level.");
            }

            $checkRedact = $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::RedactSensitiveKeys);
            $result = [];

            foreach ($value as $key => $item) {
                if ($checkRedact && is_string($key) && $this->isSensitiveKey($key)) {
                    $result[$key] = $this->config->redactedValue();

                    continue;
                }

                $result[$key] = $this->sanitizeValue($item, $depth + 1, $visited);
            }

            return $result;
        }

        if (is_string($value)) {
            if ($this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::SanitizeEncoding)) {
                $value = str_replace("\0", '', $value);
                $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
            }

            if ($this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::MaxStringLength)) {
                $this->assertStringLength($value);
            }

            return $value;
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        if (is_resource($value)) {
            if ($this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::AllowedTypes)) {
                throw new InvalidArgumentException('Audit payloads may contain only arrays, scalars, enums, dates, and null values.');
            }

            return '[resource: '.get_resource_type($value).']';
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (is_object($value)) {
            $objectId = spl_object_id($value);
            if (isset($visited[$objectId])) {
                return '[CIRCULAR_REFERENCE: '.get_class($value).']';
            }

            $visited[$objectId] = true;

            if ($value instanceof Closure) {
                if ($this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::AllowedTypes)) {
                    throw new InvalidArgumentException('Audit payloads may contain only arrays, scalars, enums, dates, and null values.');
                }

                return '[Closure]';
            }

            if ($value instanceof JsonSerializable) {
                return $this->sanitizeValue($value->jsonSerialize(), $depth + 1, $visited);
            }

            if ($value instanceof Arrayable) {
                return $this->sanitizeValue($value->toArray(), $depth + 1, $visited);
            }

            if ($value instanceof Stringable) {
                $str = (string) $value;
                if ($this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::SanitizeEncoding)) {
                    $str = str_replace("\0", '', $str);
                    $str = mb_convert_encoding($str, 'UTF-8', 'UTF-8');
                }
                if ($this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::MaxStringLength)) {
                    $this->assertStringLength($str);
                }

                return $str;
            }

            if (! $this->config->isSanitizationCheckEnabled(AuditSanitizationCheck::AllowedTypes)) {
                try {
                    return $this->sanitizeValue((array) $value, $depth + 1, $visited);
                } catch (Throwable) {
                    if (method_exists($value, '__toString')) {
                        return (string) $value;
                    }

                    return '['.get_class($value).']';
                }
            }
        }

        throw new InvalidArgumentException('Audit payloads may contain only arrays, scalars, enums, dates, and null values.');
    }

    private function isSensitiveKey(string $key): bool
    {
        $normalized = $this->normalizeKey($key);
        $sensitive = $this->config->sensitiveKeys();

        foreach ($sensitive as $candidate) {
            if (trim($candidate) === '') {
                continue;
            }

            $candidate = $this->normalizeKey($candidate);
            if ($normalized === $candidate || str_ends_with($normalized, '_'.$candidate)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeKey(string $key): string
    {
        $key = preg_replace('/(?<!^)[A-Z]/', '_$0', trim($key)) ?? $key;
        $key = strtolower(str_replace(['-', ' ', '.'], '_', $key));

        return trim(preg_replace('/_+/', '_', $key) ?? $key, '_');
    }

    private function assertStringLength(string $value): void
    {
        $maxLength = $this->config->maxStringLength();
        if (mb_strlen($value) > $maxLength) {
            throw new InvalidArgumentException("Audit payload string exceeds the {$maxLength}-character limit.");
        }
    }
}
