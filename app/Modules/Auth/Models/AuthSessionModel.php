<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Models\TenantOwnedModel;

final class AuthSessionModel extends TenantOwnedModel
{
    protected $table = 'auth_sessions';

    public function accessTokens(): HasMany
    {
        return $this->hasMany(AuthAccessTokenModel::class, 'session_id');
    }

    public function authorizationCodes(): HasMany
    {
        return $this->hasMany(AuthAuthorizationCodeModel::class, 'session_id');
    }

    protected $fillable = [
        'public_id', 'tenant_id', 'organization_unit_id', 'provider_id', 'identity_id',
        'user_id', 'status', 'ip_address', 'user_agent', 'device_name',
        'authenticated_at', 'last_activity_at', 'expires_at', 'revoked_at',
        'revocation_reason', 'row_version',
    ];

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'authenticated_at' => 'immutable_datetime', 'last_activity_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime',
        ]);
    }
}
