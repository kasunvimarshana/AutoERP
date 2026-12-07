<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\DTOs;

use Carbon\CarbonImmutable;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;

final readonly class RawBiometricPunchData
{
    public function __construct(
        public string $biometricUserId,
        public string $punchTime,
        public BiometricPunchState $punchState = BiometricPunchState::Auto,
        public BiometricVerifyMethod $verifyMethod = BiometricVerifyMethod::Unknown,
        public ?string $cardNumber = null,
        public ?string $workCode = null,
        public ?string $rawPayload = null,
    ) {}

    public static function parseTimestamp(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/D', $value)) {
            return null;
        }
        $parsed = date_parse($value);
        if ($parsed['error_count'] !== 0 || $parsed['warning_count'] !== 0) {
            return null;
        }

        return $parsed['is_localtime']
            ? CarbonImmutable::parse($value)->toIso8601String()
            : substr(str_replace('T', ' ', $value), 0, 19);
    }

    public function generateFingerprint(int $tenantId, int $deviceId): string
    {
        return hash('sha256', sprintf(
            '%d:%d:%s:%s:%s',
            $tenantId,
            $deviceId,
            $this->biometricUserId,
            $this->punchTime,
            $this->punchState->value,
        ));
    }
}
