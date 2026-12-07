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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Hr\Biometric\Contracts\BiometricDeviceAdapterInterface;
use Modules\Hr\DTOs\DeviceHealthResult;
use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;
use Modules\Hr\Models\HrBiometricDevice;
use Symfony\Component\HttpFoundation\Response;

final class HikvisionIsapiAdapter implements BiometricDeviceAdapterInterface
{
    private const DEFAULT_PORT = 80;

    private const PAGE_SIZE = 50;

    public function ping(HrBiometricDevice $device): DeviceHealthResult
    {
        $ip = $device->ip_address;
        $port = $device->port ?? self::DEFAULT_PORT;

        if (empty($ip)) {
            return DeviceHealthResult::failure('Device IP address is not configured.');
        }

        $url = "http://{$ip}:{$port}/ISAPI/System/deviceInfo";
        $startTime = microtime(true);

        try {
            $client = Http::timeout(3)->withoutRedirecting();
            if (! empty($device->comm_key)) {
                $client = $client->withDigestAuth('admin', $device->comm_key);
            }

            $response = $client->get($url);
            $latencyMs = (int) round((microtime(true) - $startTime) * 1000);

            if ($response->successful()) {
                return DeviceHealthResult::success(
                    responseTimeMs: $latencyMs,
                    firmwareVersion: 'Hikvision-ISAPI',
                    deviceTime: CarbonImmutable::now()->toIso8601String(),
                    metadata: ['status_code' => $response->status()],
                );
            }

            return DeviceHealthResult::failure("ISAPI returned HTTP {$response->status()}");
        } catch (\Throwable $e) {
            return DeviceHealthResult::failure("Cannot reach Hikvision device: {$e->getMessage()}");
        }
    }

    public function syncTime(HrBiometricDevice $device, CarbonImmutable $targetTime): bool
    {
        $ip = $device->ip_address;
        $port = $device->port ?? self::DEFAULT_PORT;

        if (empty($ip)) {
            return false;
        }

        $url = "http://{$ip}:{$port}/ISAPI/System/time";
        // The device uses a POSIX offset, whose sign is opposite the UTC offset.
        $offset = abs($targetTime->offset);
        $deviceTimezone = sprintf('CST%s%d:%02d:00', $targetTime->offset > 0 ? '-' : '+', intdiv($offset, 3600), intdiv($offset % 3600, 60));
        $xmlPayload = '<Time><timeMode>manual</timeMode><localTime>'.$targetTime->format('Y-m-d\TH:i:s').'</localTime><timeZone>'.$deviceTimezone.'</timeZone></Time>';

        try {
            $client = Http::timeout(3)->withoutRedirecting()->withBody($xmlPayload, 'application/xml');
            if (! empty($device->comm_key)) {
                $client = $client->withDigestAuth('admin', $device->comm_key);
            }
            $response = $client->put($url);

            return $response->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    public function fetchLogs(HrBiometricDevice $device, ?string $cursor = null): DeviceLogSyncResult
    {
        $ip = $device->ip_address;
        $port = $device->port ?? self::DEFAULT_PORT;

        if (empty($ip)) {
            return DeviceLogSyncResult::failure('Device IP address is not configured.');
        }

        $url = "http://{$ip}:{$port}/ISAPI/AccessControl/AcsEvent?format=json";
        [$searchId, $position] = $cursor === null
            ? [(string) Str::uuid(), 0]
            : explode(':', $cursor, 2);
        $position = (int) $position;

        $payload = [
            'AcsEventCond' => [
                'searchID' => $searchId,
                'searchResultPosition' => $position,
                'maxResults' => self::PAGE_SIZE,
                'major' => 5, // Access Control
            ],
        ];

        try {
            $client = Http::timeout(5)->withoutRedirecting();
            if (! empty($device->comm_key)) {
                $client = $client->withDigestAuth('admin', $device->comm_key);
            }

            $response = $client->post($url, $payload);
            if (! $response->successful()) {
                return DeviceLogSyncResult::failure("ISAPI event search failed with HTTP {$response->status()}");
            }

            $result = $response->json('AcsEvent');
            $events = $result['InfoList'] ?? [];
            if (! is_array($result) || ! is_array($events)) {
                return DeviceLogSyncResult::failure('ISAPI returned an invalid event search response.');
            }

            $eventCount = (int) ($result['numOfMatches'] ?? count($events));
            $nextPosition = $position + $eventCount;
            $hasMore = ($result['responseStatusStrg'] ?? null) === 'MORE'
                || $nextPosition < (int) ($result['totalMatches'] ?? 0);
            if ($hasMore && $eventCount <= 0) {
                return DeviceLogSyncResult::failure('ISAPI reported more events but returned no search progress.');
            }
            $nextCursor = $hasMore ? $searchId.':'.$nextPosition : null;

            return DeviceLogSyncResult::success($this->parseEvents($events), $nextCursor);
        } catch (\Throwable $e) {
            return DeviceLogSyncResult::failure("ISAPI error: {$e->getMessage()}");
        }
    }

    public function clearLogs(HrBiometricDevice $device): bool
    {
        return false; // Hikvision circular buffer clears automatically
    }

    public function parseIncomingPush(HrBiometricDevice $device, Request $request): DeviceLogSyncResult
    {
        $payload = $request->json()->all();
        if (empty($payload)) {
            return DeviceLogSyncResult::success([]);
        }

        $event = $payload['AccessControllerEvent'] ?? null;
        $events = is_array($payload['events'] ?? null)
            ? $payload['events']
            : [is_array($event) ? $event + ['dateTime' => $payload['dateTime'] ?? null] : $payload];

        return DeviceLogSyncResult::success($this->parseEvents($events));
    }

    /** @return list<RawBiometricPunchData> */
    private function parseEvents(array $events): array
    {
        $punches = [];

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            $pin = $event['employeeNoString'] ?? $event['cardNo'] ?? $event['user_id'] ?? '';
            $time = RawBiometricPunchData::parseTimestamp($event['time'] ?? $event['dateTime'] ?? $event['punch_time'] ?? null);
            if (! is_scalar($pin) || trim((string) $pin) === '' || strlen((string) $pin) > 64
                || $time === null) {
                continue;
            }

            $punches[] = new RawBiometricPunchData(
                biometricUserId: (string) $pin,
                punchTime: $time,
                punchState: BiometricPunchState::Auto,
                verifyMethod: match ($event['currentVerifyMode'] ?? null) {
                    'face' => BiometricVerifyMethod::Face,
                    'fingerprint' => BiometricVerifyMethod::Fingerprint,
                    'card' => BiometricVerifyMethod::Card,
                    default => BiometricVerifyMethod::Unknown,
                },
                cardNumber: is_scalar($event['cardNo'] ?? null) ? (string) $event['cardNo'] : null,
                rawPayload: json_encode($event),
            );
        }

        return $punches;
    }

    public function generatePushResponse(HrBiometricDevice $device, Request $request, DeviceLogSyncResult $syncResult): Response
    {
        return new JsonResponse([
            'statusCode' => 1,
            'statusString' => 'OK',
            'subStatusCode' => 'ok',
            'receivedPunches' => $syncResult->fetchedCount,
        ]);
    }
}
