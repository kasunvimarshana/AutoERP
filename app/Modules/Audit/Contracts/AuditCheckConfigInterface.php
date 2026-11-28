<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Contracts;

use Modules\Audit\Constants\AuditSanitizationCheck;
use Modules\Audit\Constants\AuditValidationCheck;

interface AuditCheckConfigInterface
{
    public function isValidationEnabled(): bool;

    public function isValidationCheckEnabled(AuditValidationCheck|string $check): bool;

    public function isSanitizationEnabled(): bool;

    public function isSanitizationCheckEnabled(AuditSanitizationCheck|string $check): bool;

    public function setValidationCheck(AuditValidationCheck|string $check, bool $enabled): void;

    public function setSanitizationCheck(AuditSanitizationCheck|string $check, bool $enabled): void;

    public function resetOverrides(): void;

    public function maxJsonBytes(): int;

    public function maxDepth(): int;

    public function maxItemsPerLevel(): int;

    public function maxStringLength(): int;

    public function maxTags(): int;

    public function maxTagLength(): int;

    public function redactedValue(): string;

    /** @return list<string> */
    public function sensitiveKeys(): array;
}
