<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Data;

use DateTimeImmutable;

final readonly class AuditQueryData
{
    public function __construct(
        public ?string $eventCategory = null,
        public ?string $eventName = null,
        public ?string $sourceModule = null,
        public ?string $actorType = null,
        public ?string $actorId = null,
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?DateTimeImmutable $fromUtc = null,
        public ?DateTimeImmutable $toUtcExclusive = null,
        public int $perPage = 25,
        public ?string $cursor = null,
    ) {}
}
