<?php

declare(strict_types=1);

/**
 * AutoERP Enterprise System
 *
 * @author Kasun Vimarshana <kasunvmail@gmail.com>
 *
 * Phone: +94713525253
 */

namespace Modules\Hr\Services\Capture;

use Modules\Hr\Models\HrAttendanceGeofence;
use Symfony\Component\HttpFoundation\IpUtils;

final class GeofenceVerificationService
{
    private const EARTH_RADIUS_METERS = 6371000.0;

    /**
     * Calculate Haversine distance in meters between two GPS coordinates.
     */
    public function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $latDistance = deg2rad($lat2 - $lat1);
        $lonDistance = deg2rad($lon2 - $lon1);

        $a = sin($latDistance / 2) * sin($latDistance / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($lonDistance / 2) * sin($lonDistance / 2);

        $a = min(1.0, max(0.0, $a));
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return self::EARTH_RADIUS_METERS * $c;
    }

    /**
     * Check if coordinates fall within geofence radius (with optional device accuracy tolerance).
     */
    public function isWithinGeofence(
        HrAttendanceGeofence $geofence,
        float $latitude,
        float $longitude,
        int $accuracyMeters = 0,
    ): bool {
        $distance = $this->calculateDistance(
            (float) $geofence->latitude,
            (float) $geofence->longitude,
            $latitude,
            $longitude,
        );

        $allowedRadius = (int) $geofence->radius_meters + max(0, min($accuracyMeters, 50));

        return $distance <= $allowedRadius;
    }

    /**
     * Check if client IP address is whitelisted in geofence rules.
     */
    public function isIpWhitelisted(HrAttendanceGeofence $geofence, ?string $clientIp): bool
    {
        $allowedEntries = array_filter(
            array_map('trim', explode(',', (string) $geofence->ip_whitelist)),
            static fn (string $entry): bool => $entry !== '',
        );

        if (empty($allowedEntries)) {
            return true;
        }

        return $clientIp !== null && IpUtils::checkIp($clientIp, $allowedEntries);
    }
}
