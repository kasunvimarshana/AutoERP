<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Audit\Constants;

enum AuditSanitizationCheck: string
{
    case RedactSensitiveKeys = 'redact_sensitive_keys';
    case MaxDepth = 'max_depth';
    case MaxItemsPerLevel = 'max_items_per_level';
    case MaxStringLength = 'max_string_length';
    case AllowedTypes = 'allowed_types';
    case MaxPayloadSize = 'max_payload_size';
    case TagStringType = 'tag_string_type';
    case TagLength = 'tag_length';
    case TagCount = 'tag_count';
    case SanitizeEncoding = 'sanitize_encoding';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
