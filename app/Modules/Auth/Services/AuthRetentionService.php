<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Auth\Services;

use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Builder;
use Modules\Auth\Enums\AuthorizationCodeStatus;
use Modules\Auth\Enums\SessionStatus;
use Modules\Auth\Enums\TokenStatus;
use Modules\Auth\Models\AuthAccessTokenModel;
use Modules\Auth\Models\AuthAuthorizationCodeModel;
use Modules\Auth\Models\AuthLoginAttemptModel;
use Modules\Auth\Models\AuthPlatformAccessTokenModel;
use Modules\Auth\Models\AuthPlatformLoginAttemptModel;
use Modules\Auth\Models\AuthPlatformRefreshTokenModel;
use Modules\Auth\Models\AuthPlatformSessionModel;
use Modules\Auth\Models\AuthProcessedIntegrationEventModel;
use Modules\Auth\Models\AuthRefreshTokenModel;
use Modules\Auth\Models\AuthSessionModel;
use Modules\Core\Contracts\ClockInterface;
use Modules\Core\Contracts\TenantExecutionContextInterface;

final readonly class AuthRetentionService
{
    private const REFRESH_PURGE_BATCH_SIZE = 500;

    public function __construct(
        private DatabaseManager $database,
        private ClockInterface $clock,
        private TenantExecutionContextInterface $executionContext,
    ) {}

    /** @return array<string,int> */
    public function purge(): array
    {
        return $this->executionContext->runAsControlPlane(function (): array {
            $now = $this->clock->now();
            $codeCutoff = $now->modify('-'.max(1, (int) config('module-auth.retention.authorization_codes_days', 7)).' days');
            $attemptCutoff = $now->modify('-'.max(1, (int) config('module-auth.retention.login_attempts_days', 90)).' days');
            $tokenCutoff = $now->modify('-'.max(1, (int) config('module-auth.retention.terminal_tokens_days', 30)).' days');
            $sessionCutoff = $now->modify('-'.max(1, (int) config('module-auth.retention.terminal_sessions_days', 90)).' days');
            $eventCutoff = $now->modify('-'.max(1, (int) config('module-auth.retention.processed_events_days', 30)).' days');
            $deliveryCutoff = $now->modify('-'.max(1, (int) config('module-auth.retention.invitation_deliveries_days', 90)).' days');

            return $this->database->transaction(function () use (

                $codeCutoff,
                $attemptCutoff,
                $tokenCutoff,
                $sessionCutoff,
                $eventCutoff,
                $deliveryCutoff,
            ): array {
                $counts = [];

                $counts['authorization_codes'] = AuthAuthorizationCodeModel::query()
                    ->where('expires_at', '<', $codeCutoff)
                    ->whereIn('status', [
                        AuthorizationCodeStatus::CONSUMED->value,
                        AuthorizationCodeStatus::REVOKED->value,
                        AuthorizationCodeStatus::EXPIRED->value,
                        AuthorizationCodeStatus::ACTIVE->value,
                    ])->delete();

                $counts['tenant_login_attempts'] = AuthLoginAttemptModel::query()
                    ->where('attempted_at', '<', $attemptCutoff)->delete();
                $counts['platform_login_attempts'] = AuthPlatformLoginAttemptModel::query()
                    ->where('attempted_at', '<', $attemptCutoff)->delete();

                $terminalTokens = [
                    TokenStatus::ROTATED->value,
                    TokenStatus::REVOKED->value,
                    TokenStatus::EXPIRED->value,
                ];
                $counts['tenant_refresh_tokens'] = $this->purgeTenantRefreshTokens(
                    $tokenCutoff,
                    $terminalTokens,
                );
                $counts['platform_refresh_tokens'] = $this->eligible(AuthPlatformRefreshTokenModel::query(), $terminalTokens, $tokenCutoff)->delete();

                $terminalAccess = [TokenStatus::REVOKED->value, TokenStatus::EXPIRED->value];
                $counts['tenant_access_tokens'] = $this->eligible(AuthAccessTokenModel::query(), $terminalAccess, $tokenCutoff)
                    ->doesntHave('refreshTokens')->delete();
                $counts['platform_access_tokens'] = $this->eligible(AuthPlatformAccessTokenModel::query(), $terminalAccess, $tokenCutoff)
                    ->doesntHave('refreshTokens')->delete();

                $terminalSessions = [SessionStatus::REVOKED->value, SessionStatus::EXPIRED->value];
                $counts['tenant_sessions'] = $this->eligible(AuthSessionModel::query(), $terminalSessions, $sessionCutoff)
                    ->doesntHave('accessTokens')->doesntHave('authorizationCodes')->delete();
                $counts['platform_sessions'] = $this->eligible(AuthPlatformSessionModel::query(), $terminalSessions, $sessionCutoff)
                    ->doesntHave('accessTokens')->delete();

                $counts['processed_events'] = AuthProcessedIntegrationEventModel::query()
                    ->where('processed_at', '<', $eventCutoff)->delete();
                $counts['invitation_deliveries'] = $this->database->table('auth_registration_invitation_deliveries')
                    ->where('updated_at', '<', $deliveryCutoff)
                    ->whereNotIn('status', ['queued', 'sending'])
                    ->delete();

                return $counts;
            }, 3);
        });
    }

    /** @param list<string> $terminalStatuses */
    private function purgeTenantRefreshTokens(
        DateTimeInterface $cutoff,
        array $terminalStatuses,
    ): int {
        $deletedTotal = 0;

        do {
            $candidateIds = $this->eligible(AuthRefreshTokenModel::query(), $terminalStatuses, $cutoff)
                ->doesntHave('children')
                ->orderByDesc('id')
                ->limit(self::REFRESH_PURGE_BATCH_SIZE)
                ->pluck('id')
                ->all();

            if ($candidateIds === []) {
                break;
            }

            $deleted = AuthRefreshTokenModel::query()
                ->whereKey($candidateIds)
                ->delete();

            $deletedTotal += $deleted;
        } while ($deleted > 0);

        return $deletedTotal;
    }

    /** @param list<string> $terminalStatuses */
    private function eligible(Builder $query, array $terminalStatuses, DateTimeInterface $cutoff): Builder
    {
        return $query->where(function (Builder $eligible) use ($terminalStatuses, $cutoff): void {
            $eligible->where(function (Builder $terminal) use ($terminalStatuses, $cutoff): void {
                $terminal->whereIn('status', $terminalStatuses)->where('updated_at', '<', $cutoff);
            })->orWhere('expires_at', '<', $cutoff);
        });
    }
}
