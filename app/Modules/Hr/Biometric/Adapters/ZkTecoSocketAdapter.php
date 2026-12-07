<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Biometric\Adapters;

use Carbon\CarbonImmutable;
use DateTimeZone;
use HafizAsifAli\ZkTeco\Data\DeviceInfo;
use HafizAsifAli\ZkTeco\Data\Punch;
use HafizAsifAli\ZkTeco\DeviceConfig;
use HafizAsifAli\ZkTeco\Enums\PunchDirection;
use HafizAsifAli\ZkTeco\Enums\VerifyMethod;
use HafizAsifAli\ZkTeco\Exceptions\ZkTecoException;
use HafizAsifAli\ZkTeco\ZkDevice;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Contracts\TimezoneResolverInterface;
use Modules\Hr\Biometric\Contracts\BiometricDeviceAdapterInterface;
use Modules\Hr\DTOs\DeviceHealthResult;
use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;
use Modules\Hr\Models\HrBiometricDevice;
use Symfony\Component\HttpFoundation\Response;

final class ZkTecoSocketAdapter implements BiometricDeviceAdapterInterface
{
    public function __construct(
        private readonly TimezoneResolverInterface $timezones,
        private readonly Container $container,
    ) {}

    public function ping(HrBiometricDevice $device): DeviceHealthResult
    {
        $started = microtime(true);
        try {
            $info = $this->connectable($device)->session(static fn (ZkDevice $client): DeviceInfo => $client->info()->snapshot(withCapacity: false));

            return DeviceHealthResult::success(
                responseTimeMs: (int) round((microtime(true) - $started) * 1000),
                firmwareVersion: $info->firmwareVersion ?: null,
                deviceTime: $info->clock?->format(DATE_ATOM),
                clockDriftSeconds: $info->clockDriftSeconds(),
            );
        } catch (ZkTecoException|InvalidArgumentException $exception) {
            return DeviceHealthResult::failure($exception->getMessage());
        }
    }

    public function syncTime(HrBiometricDevice $device, CarbonImmutable $targetTime): bool
    {
        try {
            $client = $this->connectable($device);
            $localTime = $targetTime->setTimezone($client->config->timezone);
            $client->session(static fn (ZkDevice $client) => $client->info()->setClock($localTime));

            return true;
        } catch (ZkTecoException|InvalidArgumentException) {
            return false;
        }
    }

    public function fetchLogs(HrBiometricDevice $device, ?string $cursor = null): DeviceLogSyncResult
    {
        try {
            $records = $this->connectable($device)->session(static fn (ZkDevice $client): array => $client->attendance()->all()->all());
        } catch (ZkTecoException|InvalidArgumentException $exception) {
            return DeviceLogSyncResult::failure($exception->getMessage());
        }

        $punches = [];
        foreach ($records as $punch) {
            if ($punch->userId !== '' && strlen($punch->userId) <= 64) {
                $punches[] = $this->mapPunch($punch);
            }
        }

        return DeviceLogSyncResult::success($punches);
    }

    public function clearLogs(HrBiometricDevice $device): bool
    {
        return false;
    }

    public function parseIncomingPush(HrBiometricDevice $device, Request $request): DeviceLogSyncResult
    {
        return DeviceLogSyncResult::failure('This terminal is configured for socket polling.');
    }

    public function generatePushResponse(HrBiometricDevice $device, Request $request, DeviceLogSyncResult $syncResult): Response
    {
        return new JsonResponse(['status' => 'not_supported'], 400);
    }

    private function connectable(HrBiometricDevice $device): ZkDevice
    {
        if ($device->ip_address === null) {
            throw new InvalidArgumentException('Configure the terminal IP address before connecting.');
        }
        $key = (string) $device->comm_key;
        if ($key !== '' && (! ctype_digit($key) || (float) $key > 4294967295)) {
            throw new InvalidArgumentException('ZKTeco socket mode requires a numeric communication key.');
        }

        return $this->container->make(ZkDevice::class, ['config' => new DeviceConfig(
            host: $device->ip_address,
            port: $device->port ?? 4370,
            commKey: (int) $key,
            timeout: 5.0,
            timezone: new DateTimeZone($this->timezones->resolve((int) $device->tenant_id, $device->organization_unit_id)),
        )]);
    }

    private function mapPunch(Punch $punch): RawBiometricPunchData
    {
        return new RawBiometricPunchData(
            biometricUserId: $punch->userId,
            punchTime: $punch->timestamp->format(DATE_ATOM),
            punchState: match ($punch->direction) {
                PunchDirection::CheckIn => BiometricPunchState::CheckIn,
                PunchDirection::CheckOut => BiometricPunchState::CheckOut,
                PunchDirection::BreakIn => BiometricPunchState::BreakIn,
                PunchDirection::BreakOut => BiometricPunchState::BreakOut,
                PunchDirection::OvertimeIn => BiometricPunchState::OvertimeIn,
                PunchDirection::OvertimeOut => BiometricPunchState::OvertimeOut,
                PunchDirection::Unspecified => BiometricPunchState::Auto,
            },
            verifyMethod: match ($punch->verifyMethod) {
                VerifyMethod::Fingerprint => BiometricVerifyMethod::Fingerprint,
                VerifyMethod::Face => BiometricVerifyMethod::Face,
                VerifyMethod::Card => BiometricVerifyMethod::Card,
                VerifyMethod::Password => BiometricVerifyMethod::Password,
                default => BiometricVerifyMethod::Unknown,
            },
            workCode: $punch->workCode === null ? null : (string) $punch->workCode,
            rawPayload: json_encode($punch->toArray()),
        );
    }
}
