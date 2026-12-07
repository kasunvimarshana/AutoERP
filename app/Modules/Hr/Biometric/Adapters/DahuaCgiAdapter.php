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
use Modules\Hr\Biometric\Contracts\BiometricDeviceAdapterInterface;
use Modules\Hr\DTOs\DeviceHealthResult;
use Modules\Hr\DTOs\DeviceLogSyncResult;
use Modules\Hr\DTOs\RawBiometricPunchData;
use Modules\Hr\Enums\BiometricPunchState;
use Modules\Hr\Enums\BiometricVerifyMethod;
use Modules\Hr\Models\HrBiometricDevice;
use Symfony\Component\HttpFoundation\Response;

final class DahuaCgiAdapter implements BiometricDeviceAdapterInterface
{
    private const DEFAULT_PORT = 80;

    private const PAGE_SIZE = 256;

    public function ping(HrBiometricDevice $device): DeviceHealthResult
    {
        $ip = $device->ip_address;
        $port = $device->port ?? self::DEFAULT_PORT;

        if (empty($ip)) {
            return DeviceHealthResult::failure('Device IP address is not configured.');
        }

        $url = "http://{$ip}:{$port}/cgi-bin/magicBox.cgi?action=getSystemInfo";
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
                    firmwareVersion: 'Dahua-CGI',
                    deviceTime: CarbonImmutable::now()->toIso8601String(),
                );
            }

            return DeviceHealthResult::failure("Dahua CGI returned HTTP {$response->status()}");
        } catch (\Throwable $e) {
            return DeviceHealthResult::failure("Cannot reach Dahua device: {$e->getMessage()}");
        }
    }

    public function syncTime(HrBiometricDevice $device, CarbonImmutable $targetTime): bool
    {
        $ip = $device->ip_address;
        $port = $device->port ?? self::DEFAULT_PORT;

        if (empty($ip)) {
            return false;
        }

        $formattedTime = urlencode($targetTime->format('Y-m-d H:i:s'));
        $url = "http://{$ip}:{$port}/cgi-bin/global.cgi?action=setCurrentTime&time={$formattedTime}";

        try {
            $client = Http::timeout(3)->withoutRedirecting();
            if (! empty($device->comm_key)) {
                $client = $client->withDigestAuth('admin', $device->comm_key);
            }
            $response = $client->get($url);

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

        $url = "http://{$ip}:{$port}/cgi-bin/recordFinder.cgi";
        [$from, $until] = $cursor === null ? [0, CarbonImmutable::now()->timestamp] : array_map('intval', explode(':', $cursor, 2));

        try {
            $client = Http::timeout(5)->withoutRedirecting();
            if (! empty($device->comm_key)) {
                $client = $client->withDigestAuth('admin', $device->comm_key);
            }

            $response = $client->get($url, [
                'action' => 'find',
                'name' => 'AccessControlCardRec',
                'count' => self::PAGE_SIZE,
                'StartTime' => $from,
                'EndTime' => $until,
            ]);
            if (! $response->successful()) {
                return DeviceLogSyncResult::failure("Dahua recordFinder failed with HTTP {$response->status()}");
            }

            $body = $response->body();
            $rows = $this->parseDahuaRows($body);
            preg_match('/^totalCount\s*=\s*(\d+)\s*$/mi', $body, $total);
            preg_match('/^found\s*=\s*(\d+)\s*$/mi', $body, $found);
            $returned = (int) ($found[1] ?? count($rows));
            if ($returned === 0 && $found === [] && $total === []) {
                return DeviceLogSyncResult::failure('Dahua returned an invalid record search response.');
            }

            $last = (int) (end($rows)['CreateTime'] ?? 0);
            $hasMore = isset($total[1]) ? (int) $total[1] > $returned : $returned >= self::PAGE_SIZE;
            if ($hasMore && ($last <= $from || $last > $until)) {
                return DeviceLogSyncResult::failure('Dahua record search stopped advancing.');
            }
            $nextCursor = $hasMore ? $last.':'.$until : null;

            return DeviceLogSyncResult::success($this->parseDahuaPunches($rows), $nextCursor);
        } catch (\Throwable $e) {
            return DeviceLogSyncResult::failure("Dahua fetch error: {$e->getMessage()}");
        }
    }

    public function clearLogs(HrBiometricDevice $device): bool
    {
        return false;
    }

    public function parseIncomingPush(HrBiometricDevice $device, Request $request): DeviceLogSyncResult
    {
        return DeviceLogSyncResult::success([]);
    }

    public function generatePushResponse(HrBiometricDevice $device, Request $request, DeviceLogSyncResult $syncResult): Response
    {
        return new JsonResponse(['status' => 'OK']);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function parseDahuaRows(string $body): array
    {
        $lines = explode("\n", $body);
        $records = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if (preg_match('/^records\[(\d+)\]\.(\w+)=(.*)$/i', $line, $matches)) {
                $idx = (int) $matches[1];
                $key = $matches[2];
                $val = trim($matches[3]);
                $records[$idx][$key] = $val;
            }
        }

        ksort($records);

        return $records;
    }

    /** @return list<RawBiometricPunchData> */
    private function parseDahuaPunches(array $records): array
    {
        $punches = [];
        foreach ($records as $item) {
            $pin = ($item['UserID'] ?? '') !== '' ? $item['UserID'] : ($item['CardNo'] ?? '');
            $createTime = $item['CreateTime'] ?? '';

            if (($item['Status'] ?? '1') !== '1' || $pin === '' || strlen($pin) > 64 || ! ctype_digit($createTime) || (int) $createTime <= 0) {
                continue;
            }

            try {
                $punchTime = CarbonImmutable::createFromTimestampUTC((int) $createTime)->toIso8601String();
            } catch (\Throwable) {
                continue;
            }

            $punches[] = new RawBiometricPunchData(
                biometricUserId: $pin,
                punchTime: $punchTime,
                punchState: match (strtolower($item['Type'] ?? '')) {
                    'entry' => BiometricPunchState::CheckIn,
                    'exit' => BiometricPunchState::CheckOut,
                    default => BiometricPunchState::Auto,
                },
                verifyMethod: match ($item['Method'] ?? '') {
                    '0' => BiometricVerifyMethod::Password,
                    '1', '2', '3' => BiometricVerifyMethod::Card,
                    '6' => BiometricVerifyMethod::Fingerprint,
                    '15' => BiometricVerifyMethod::Face,
                    default => BiometricVerifyMethod::Unknown,
                },
                cardNumber: $item['CardNo'] ?? null,
                rawPayload: json_encode(array_intersect_key($item, array_flip(['RecNo', 'CreateTime', 'CardNo', 'UserID', 'Type', 'Status', 'Method']))),
            );
        }

        return $punches;
    }
}
