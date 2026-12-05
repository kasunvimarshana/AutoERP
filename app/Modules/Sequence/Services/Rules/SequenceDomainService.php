<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Services\Rules;

use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Sequence\Constants\SequencePeriodType;
use Modules\Sequence\Services\Contracts\SequenceDomainServiceInterface;

final class SequenceDomainService implements SequenceDomainServiceInterface
{
    public function __construct(private readonly TimezoneResolverInterface $timezone) {}

    public function normalizeDocumentType(string $value): string
    {
        $normalized = trim($value);
        if ($normalized === '' || mb_strlen($normalized) > 255) {
            throw new InvalidArgumentException('Document type must contain between 1 and 255 characters.');
        }

        return $normalized;
    }

    public function normalizePeriodType(?string $value): string
    {
        $normalized = strtolower(trim((string) $value));
        $normalized = $normalized === '' ? (string) config('sequence.defaults.period_type', SequencePeriodType::YEARLY) : $normalized;
        if (! SequencePeriodType::isValid($normalized)) {
            throw new InvalidArgumentException('Period type must be yearly, monthly, or infinite.');
        }

        return $normalized;
    }

    public function normalizeOptionalText(?string $value): ?string
    {
        $normalized = trim((string) $value);
        if (mb_strlen($normalized) > 255) {
            throw new InvalidArgumentException('Prefix and suffix may contain up to 255 characters.');
        }

        return $normalized === '' ? null : $normalized;
    }

    public function normalizePadding(mixed $value): int
    {
        $padding = $this->normalizeNextNumber($value);
        if ($padding > 18) {
            throw new InvalidArgumentException('Padding must be between 1 and 18.');
        }

        return $padding;
    }

    public function normalizeNextNumber(mixed $value): int
    {
        $integer = is_int($value) || is_string($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if ($integer === false || $integer < 1) {
            throw new InvalidArgumentException('Sequence values must be positive integers within the supported range.');
        }

        return $integer;
    }

    public function resolvePeriodValue(
        string $periodType,
        ?string $periodValue,
        ?string $atDate,
        int $tenantId,
        ?int $organizationUnitId,
    ): ?string {
        $periodValue = trim((string) $periodValue);
        if ($periodType === SequencePeriodType::INFINITE) {
            if ($periodValue !== '') {
                throw new InvalidArgumentException('An infinite sequence cannot have a period value.');
            }

            return null;
        }

        $monthly = $periodType === SequencePeriodType::MONTHLY;
        if ($periodValue !== '') {
            if (! $this->periodValueMatchesType($periodValue, $periodType)) {
                throw new InvalidArgumentException($monthly ? 'Use YYYY-MM for a monthly period.' : 'Use YYYY for a yearly period.');
            }

            return $periodValue;
        }

        $civilDate = trim((string) $atDate);
        if ($civilDate === '') {
            $civilDate = $this->timezone->todayDateString($tenantId, $organizationUnitId);
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $civilDate);
        if ($date === false || $date->format('Y-m-d') !== $civilDate || $date->format('Y') === '0000') {
            throw new InvalidArgumentException('Use a valid business date in YYYY-MM-DD format.');
        }

        return $date->format($monthly ? 'Y-m' : 'Y');
    }

    public function periodValueMatchesType(?string $periodValue, string $periodType): bool
    {
        return match ($periodType) {
            SequencePeriodType::INFINITE => $periodValue === null,
            SequencePeriodType::MONTHLY => preg_match('/\A(?!0000)[0-9]{4}-(?:0[1-9]|1[0-2])\z/', $periodValue ?? '') === 1,
            SequencePeriodType::YEARLY => preg_match('/\A(?!0000)[0-9]{4}\z/', $periodValue ?? '') === 1,
            default => false,
        };
    }

    public function scopeKey(?int $organizationUnitId, ?string $periodValue): string
    {
        return ($organizationUnitId ?? 'global').':'.($periodValue ?? 'none');
    }

    public function numberSettings(array $payload, array $stored = []): array
    {
        $settings = $stored + $payload;

        return [
            'prefix' => $stored['prefix'] ?? $this->initialAffix($payload, 'prefix'),
            'suffix' => $stored['suffix'] ?? $this->initialAffix($payload, 'suffix'),
            'padding' => $this->normalizePadding($settings['padding'] ?? config('sequence.defaults.padding', 5)),
            'next_number' => $this->normalizeNextNumber($settings['next_number'] ?? config('sequence.defaults.next_number', 1)),
        ];
    }

    private function initialAffix(array $payload, string $field): string
    {
        return array_key_exists($field, $payload)
            ? ($this->normalizeOptionalText($payload[$field]) ?? '')
            : (string) config('sequence.defaults.'.$field, '');
    }

    public function formattingTokens(array $payload, int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): array
    {
        $tokens = [
            'TENANT_ID' => $tenantId,
            'ORG_ID' => $organizationUnitId,
            'DOC_TYPE' => $documentType,
            'PERIOD' => $periodValue,
        ];

        foreach ($payload['tokens'] ?? [] as $key => $value) {
            $token = is_string($key) ? strtoupper(trim($key)) : '';
            if ($token === '' || array_key_exists($token, $tokens) || (! is_scalar($value) && $value !== null)) {
                throw new InvalidArgumentException('Custom tokens must have distinct names and contain scalar or null values. Built-in token values come from the sequence scope.');
            }

            $tokens[$token] = $value;
        }

        return $tokens;
    }

    public function formatSequenceNumber(string $prefix, string $suffix, int $padding, int $number, array $tokens = []): string
    {
        $replacements = [];
        foreach ($tokens as $key => $value) {
            $replacements['{'.$key.'}'] = (string) ($value ?? '');
        }

        return strtr($prefix, $replacements)
            .str_pad((string) $number, $padding, '0', STR_PAD_LEFT)
            .strtr($suffix, $replacements);
    }
}
