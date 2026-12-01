<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use JsonException;
use Modules\Audit\Data\AuditCursorPage;
use Modules\Audit\Data\AuditQueryData;
use Modules\Audit\Data\AuditReadScope;
use Modules\Audit\Models\AuditLog;
use Modules\Core\DTOs\DataRecord;

final class EloquentAuditLogReader implements AuditLogReaderInterface
{
    private const SUMMARY_COLUMNS = [
        'id', 'event_uuid', 'scope_type', 'event_category', 'event_name', 'source_module',
        'actor_type', 'actor_id', 'actor_name', 'subject_type', 'subject_id', 'subject_reference',
        'tenant_id', 'tenant_name', 'organization_unit_id', 'organization_unit_name',
        'tags', 'occurred_at', 'recorded_at',
    ];

    public function __construct(private readonly AuditLog $model) {}

    public function findVisibleById(AuditReadScope $scope, int $id): ?DataRecord
    {
        $model = $this->applyScope($this->model->newQuery(), $scope)->whereKey($id)->first();

        return $model instanceof Model ? $this->toRecord($model) : null;
    }

    public function cursorPage(AuditReadScope $scope, AuditQueryData $query): AuditCursorPage
    {
        $builder = $this->applyFilters($this->applyScope($this->model->newQuery(), $scope), $query)
            ->orderByDesc('occurred_at')
            ->orderByDesc('id');

        if ($query->cursor !== null) {
            [$occurredAt, $id] = $this->decodeCursor($query->cursor);
            $builder->where(function (Builder $cursorQuery) use ($occurredAt, $id): void {
                $cursorQuery
                    ->where('occurred_at', '<', $occurredAt->format('Y-m-d H:i:s'))
                    ->orWhere(function (Builder $sameTime) use ($occurredAt, $id): void {
                        $sameTime
                            ->where('occurred_at', '=', $occurredAt->format('Y-m-d H:i:s'))
                            ->where('id', '<', $id);
                    });
            });
        }

        $models = $builder->limit($query->perPage + 1)->get(self::SUMMARY_COLUMNS);
        $hasMore = $models->count() > $query->perPage;
        $models = $models->take($query->perPage)->values();

        $items = $models->map(fn (AuditLog $model): DataRecord => $this->toRecord($model))->all();

        $nextCursor = null;
        if ($hasMore && ($last = $models->last()) instanceof AuditLog) {
            $nextCursor = $this->encodeCursor(
                $last->getAttribute('occurred_at'),
                (int) $last->getKey(),
            );
        }

        return new AuditCursorPage($items, $nextCursor, $query->perPage);
    }

    private function applyScope(Builder $query, AuditReadScope $scope): Builder
    {
        if ($scope->platformWide) {
            if ($scope->tenantId !== null) {
                $query->where('tenant_id', $scope->tenantId);
            }

            return $query;
        }

        if ($scope->tenantId === null) {
            throw new InvalidArgumentException('Tenant audit scope requires a tenant identifier.');
        }

        $query->where('scope_type', 'tenant')->where('tenant_id', $scope->tenantId);

        if (! $scope->tenantWide) {
            if ($scope->organizationUnitId === null) {
                throw new InvalidArgumentException('Organization audit scope requires an organization-unit identifier.');
            }

            $query->where('organization_unit_id', $scope->organizationUnitId);
        }

        return $query;
    }

    private function applyFilters(Builder $query, AuditQueryData $filters): Builder
    {
        $this->whereExact($query, 'event_category', $filters->eventCategory);
        $this->whereExact($query, 'event_name', $filters->eventName);
        $this->whereExact($query, 'source_module', $filters->sourceModule);
        $this->whereExact($query, 'actor_type', $filters->actorType);
        $this->whereExact($query, 'actor_id', $filters->actorId);
        $this->whereExact($query, 'subject_type', $filters->subjectType);
        $this->whereExact($query, 'subject_id', $filters->subjectId);

        if ($filters->fromUtc !== null) {
            $query->where('occurred_at', '>=', $filters->fromUtc->format('Y-m-d H:i:s'));
        }

        if ($filters->toUtcExclusive !== null) {
            $query->where('occurred_at', '<', $filters->toUtcExclusive->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    private function whereExact(Builder $query, string $column, ?string $value): void
    {
        $value = $value !== null ? trim($value) : null;
        if ($value !== null && $value !== '') {
            $query->where($column, $value);
        }
    }

    /** @return array{DateTimeImmutable, int} */
    private function decodeCursor(string $cursor): array
    {
        $cursor = trim($cursor);
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $cursor) !== 1) {
            throw new InvalidArgumentException('Invalid audit cursor.');
        }

        $encoded = strtr($cursor, '-_', '+/');
        $padding = strlen($encoded) % 4;
        if ($padding !== 0) {
            $encoded .= str_repeat('=', 4 - $padding);
        }

        $decoded = base64_decode($encoded, true);
        if ($decoded === false) {
            throw new InvalidArgumentException('Invalid audit cursor.');
        }

        try {
            $payload = json_decode($decoded, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('Invalid audit cursor.');
        }

        if (
            ! is_array($payload)
            || ! isset($payload['occurred_at'], $payload['id'])
            || ! is_string($payload['occurred_at'])
            || (! is_int($payload['id']) && (! is_string($payload['id']) || ! ctype_digit($payload['id'])))
            || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/D', $payload['occurred_at']) !== 1
        ) {
            throw new InvalidArgumentException('Invalid audit cursor.');
        }

        $id = filter_var(ltrim((string) $payload['id'], '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new InvalidArgumentException('Invalid audit cursor.');
        }

        $occurredAt = DateTimeImmutable::createFromFormat(DATE_ATOM, $payload['occurred_at']);
        if ($occurredAt === false || DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid audit cursor.');
        }

        return [$occurredAt->setTimezone(new DateTimeZone('UTC')), $id];
    }

    private function encodeCursor(DateTimeImmutable $occurredAt, int $id): string
    {
        $json = json_encode([
            'occurred_at' => $occurredAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            'id' => $id,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    private function toRecord(Model $model): DataRecord
    {
        /** @var array<string, mixed> $attributes */
        $attributes = $model->attributesToArray();

        return new DataRecord($attributes);
    }
}
