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
use Modules\Core\Models\CoreModel;

final class AuthPlatformAccessTokenModel extends CoreModel
{
    protected $table = 'auth_platform_access_tokens';

    protected $fillable = [
        'platform_session_id', 'platform_operator_id', 'token_key', 'token_digest',
        'scopes', 'grant_type', 'status', 'issued_at', 'expires_at', 'revoked_at',
        'revocation_reason', 'row_version',
    ];

    protected $hidden = ['token_digest'];

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(AuthPlatformRefreshTokenModel::class, 'access_token_id');
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'platform_operator_id' => 'integer', 'scopes' => 'array',
            'issued_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
        ]);
    }
}
