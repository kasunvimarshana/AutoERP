<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

return [
    /*
    |--------------------------------------------------------------------------
    | Audit Validation Checks
    |--------------------------------------------------------------------------
    |
    | Centralized validation configuration. The master switch allows globally
    | enabling or disabling audit validation, while each individual check can
    | be toggled independently for operational flexibility or integration testing.
    |
    */
    'validation' => [
        'enabled' => env('AUDIT_VALIDATION_ENABLED', true),
        'checks' => [
            'event_name' => env('AUDIT_CHECK_EVENT_NAME', true),
            'event_category' => env('AUDIT_CHECK_EVENT_CATEGORY', true),
            'source_module' => env('AUDIT_CHECK_SOURCE_MODULE', true),
            'subject_type' => env('AUDIT_CHECK_SUBJECT_TYPE', true),
            'subject_id' => env('AUDIT_CHECK_SUBJECT_ID', true),
            'subject_reference' => env('AUDIT_CHECK_SUBJECT_REFERENCE', true),
            'source_type' => env('AUDIT_CHECK_SOURCE_TYPE', true),
            'source_id' => env('AUDIT_CHECK_SOURCE_ID', true),
            'source_reference' => env('AUDIT_CHECK_SOURCE_REFERENCE', true),
            'source_co_presence' => env('AUDIT_CHECK_SOURCE_CO_PRESENCE', true),
            'producer_key' => env('AUDIT_CHECK_PRODUCER_KEY', true),
            'platform_actor_type' => env('AUDIT_CHECK_PLATFORM_ACTOR_TYPE', true),
            'platform_actor_identity' => env('AUDIT_CHECK_PLATFORM_ACTOR_IDENTITY', true),
            'platform_actor_lengths' => env('AUDIT_CHECK_PLATFORM_ACTOR_LENGTHS', true),
            'platform_impersonator' => env('AUDIT_CHECK_PLATFORM_IMPERSONATOR', true),
            'system_actor_type' => env('AUDIT_CHECK_SYSTEM_ACTOR_TYPE', true),
            'system_actor_identity' => env('AUDIT_CHECK_SYSTEM_ACTOR_IDENTITY', true),
            'system_tenant_scope' => env('AUDIT_CHECK_SYSTEM_TENANT_SCOPE', true),
            'system_organization_scope' => env('AUDIT_CHECK_SYSTEM_ORGANIZATION_SCOPE', true),
            'system_application_id' => env('AUDIT_CHECK_SYSTEM_APPLICATION_ID', true),
            'ownership_tenant_exists' => env('AUDIT_CHECK_OWNERSHIP_TENANT_EXISTS', true),
            'ownership_organization_scope' => env('AUDIT_CHECK_OWNERSHIP_ORGANIZATION_SCOPE', true),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit Sanitization Checks
    |--------------------------------------------------------------------------
    |
    | Centralized sanitization configuration. The master switch allows globally
    | enabling or disabling payload sanitization, while each individual check
    | can be toggled independently for specific environment or debug needs.
    |
    */
    'sanitization' => [
        'enabled' => env('AUDIT_SANITIZATION_ENABLED', true),
        'checks' => [
            'redact_sensitive_keys' => env('AUDIT_CHECK_REDACT_SENSITIVE_KEYS', true),
            'max_depth' => env('AUDIT_CHECK_MAX_DEPTH', true),
            'max_items_per_level' => env('AUDIT_CHECK_MAX_ITEMS_PER_LEVEL', true),
            'max_string_length' => env('AUDIT_CHECK_MAX_STRING_LENGTH', true),
            'allowed_types' => env('AUDIT_CHECK_ALLOWED_TYPES', true),
            'max_payload_size' => env('AUDIT_CHECK_MAX_PAYLOAD_SIZE', true),
            'tag_string_type' => env('AUDIT_CHECK_TAG_STRING_TYPE', true),
            'tag_length' => env('AUDIT_CHECK_TAG_LENGTH', true),
            'tag_count' => env('AUDIT_CHECK_TAG_COUNT', true),
            'sanitize_encoding' => env('AUDIT_CHECK_SANITIZE_ENCODING', true),
        ],
    ],

    'pagination' => [
        'default_per_page' => 25,
        'max_per_page' => 100,
    ],

    'payload' => [
        'max_json_bytes' => 64 * 1024,
        'max_depth' => 8,
        'max_items_per_level' => 200,
        'max_string_length' => 4_000,
        'max_tags' => 20,
        'max_tag_length' => 100,
        'redacted_value' => '[REDACTED]',
        'sensitive_keys' => [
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
        ],
    ],

    'display_timezone' => env('AUDIT_DISPLAY_TIMEZONE', config('app.timezone', 'UTC')),
    'request_id_header' => 'X-Request-ID',
];
