<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Constants;

final class AuthErrorCode
{
    public const INVALID_CREDENTIALS = 'AUTH_INVALID_CREDENTIALS';

    public const RATE_LIMITED = 'AUTH_RATE_LIMITED';

    public const INFRASTRUCTURE_FAILURE = 'AUTH_INFRASTRUCTURE_FAILURE';

    public const PROVIDER_NOT_FOUND = 'AUTH_PROVIDER_NOT_FOUND';

    public const USER_INACTIVE = 'AUTH_USER_INACTIVE';

    public const CLIENT_NOT_ALLOWED = 'AUTH_CLIENT_NOT_ALLOWED';

    public const INVALID_CLIENT_SECRET = 'AUTH_INVALID_CLIENT_SECRET';

    public const TOKEN_INVALID = 'AUTH_TOKEN_INVALID';

    public const TOKEN_EXPIRED = 'AUTH_TOKEN_EXPIRED';

    public const REFRESH_SUPERSEDED = 'AUTH_REFRESH_SUPERSEDED';

    public const TOKEN_REVOKED = 'AUTH_TOKEN_REVOKED';

    public const UNAUTHORIZED_ACCESS = 'AUTH_UNAUTHORIZED_ACCESS';

    public const TENANT_MISMATCH = 'AUTH_TENANT_MISMATCH';

    public const ORGANIZATION_UNIT_RESOLUTION_FAILED = 'AUTH_ORGANIZATION_UNIT_RESOLUTION_FAILED';

    public const SESSION_NOT_FOUND = 'AUTH_SESSION_NOT_FOUND';

    public const AUTHORIZATION_CODE_INVALID = 'AUTH_AUTHORIZATION_CODE_INVALID';

    private function __construct() {}
}
