<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Sequence\Services\Contracts;

interface SequenceDomainServiceInterface
{
    public function normalizeDocumentType(string $value): string;

    public function normalizePeriodType(?string $value): string;

    public function normalizeOptionalText(?string $value): ?string;

    public function normalizePadding(mixed $value): int;

    public function normalizeNextNumber(mixed $value): int;

    public function resolvePeriodValue(string $periodType, ?string $periodValue, ?string $atDate, int $tenantId, ?int $organizationUnitId): ?string;

    public function periodValueMatchesType(?string $periodValue, string $periodType): bool;

    public function scopeKey(?int $organizationUnitId, ?string $periodValue): string;

    /** @return array{prefix: string, suffix: string, padding: int, next_number: int} */
    public function numberSettings(array $payload, array $stored = []): array;

    /** @return array<string, scalar|null> */
    public function formattingTokens(array $payload, int $tenantId, ?int $organizationUnitId, string $documentType, ?string $periodValue): array;

    /** @param array<string, scalar|null> $tokens */
    public function formatSequenceNumber(string $prefix, string $suffix, int $padding, int $number, array $tokens = []): string;
}
