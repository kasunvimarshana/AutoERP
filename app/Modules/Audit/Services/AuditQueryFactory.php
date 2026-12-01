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

use DateTimeImmutable;
use DateTimeZone;
use Modules\Audit\Data\AuditQueryData;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Throwable;

final class AuditQueryFactory
{
    public function __construct(
        private readonly ?TimezoneResolverInterface $timezoneResolver = null,
    ) {}

    /** @param array<string, mixed> $validated */
    public function fromValidated(array $validated): AuditQueryData
    {
        try {
            $tz = $this->timezoneResolver !== null
                ? $this->timezoneResolver->resolve()
                : (string) config('audit.display_timezone', 'UTC');
            $timezone = new DateTimeZone($tz);
        } catch (Throwable) {
            $timezone = new DateTimeZone('UTC');
        }

        $from = $this->dateBoundary($validated['from_date'] ?? null, $timezone, false);
        $to = $this->dateBoundary($validated['to_date'] ?? null, $timezone, true);
        $max = max(1, (int) config('audit.pagination.max_per_page', 100));
        $default = min(max(1, (int) config('audit.pagination.default_per_page', 25)), $max);
        $requested = is_numeric($validated['per_page'] ?? null) ? (int) $validated['per_page'] : $default;

        return new AuditQueryData(
            $this->nullableString($validated['event_category'] ?? null),
            $this->nullableString($validated['event_name'] ?? null),
            $this->nullableString($validated['source_module'] ?? null),
            $this->nullableString($validated['actor_type'] ?? null),
            $this->nullableString($validated['actor_id'] ?? null),
            $this->nullableString($validated['subject_type'] ?? null),
            $this->nullableString($validated['subject_id'] ?? null),
            $from,
            $to,
            min(max($requested, 1), $max),
            $this->nullableString($validated['cursor'] ?? null),
        );
    }

    private function dateBoundary(mixed $value, DateTimeZone $timezone, bool $exclusiveEnd): ?DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($value), $utc);
        if (! $date instanceof DateTimeImmutable || DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        if ($exclusiveEnd) {
            $date = $date->modify('+1 day');
        }

        // Resolve the boundary in the display timezone after the civil date arithmetic.
        return (new DateTimeImmutable($date->format('Y-m-d'), $timezone))->setTimezone($utc);
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
