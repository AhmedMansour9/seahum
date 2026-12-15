<?php

namespace App\Services;

use App\Models\DeliveryManLocation;
use App\Utils\BusinessDay;
use Carbon\Carbon;

/**
 * All-day location tracking of delivery men: stores the points their app reports while they are online,
 * and reads back one delivery man's path, distance travelled and current location for the business day.
 * This is separate from the per-order live tracking in `delivery_histories`.
 */
class DeliveryManLocationService
{
    /**
     * How many days of points to keep before the scheduled purge removes them.
     */
    public const RETENTION_DAYS = 7;

    /**
     * Earth radius in metres, for the Haversine distance.
     */
    private const EARTH_RADIUS_METERS = 6371000.0;

    /**
     * Consecutive points closer than this are treated as GPS jitter and add nothing to the distance.
     */
    private const MIN_MOVE_METERS = 15.0;

    /**
     * Points reported with accuracy worse than this (in metres) are dropped as unreliable.
     */
    private const MAX_ACCURACY_METERS = 100.0;

    /**
     * Store a batch of points the delivery man's app collected while online.
     *
     * @param  array<int, array{latitude: float, longitude: float, accuracy: ?float, recorded_at: Carbon}>  $points
     * @return int Number of points stored.
     */
    public function recordPoints(int $deliveryManId, array $points): int
    {
        if (empty($points)) {
            return 0;
        }

        $now = now();
        $rows = [];
        foreach ($points as $point) {
            $rows[] = [
                'delivery_man_id' => $deliveryManId,
                'latitude' => $point['latitude'],
                'longitude' => $point['longitude'],
                'accuracy' => $point['accuracy'] ?? null,
                'recorded_at' => $point['recorded_at'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DeliveryManLocation::query()->insert($rows);

        return count($rows);
    }

    /**
     * One delivery man's track for today (business day): ordered path, distance travelled and last known point.
     *
     * @return array{
     *     distance_km: float,
     *     points_count: int,
     *     last_location: ?array{latitude: float, longitude: float, accuracy: ?float, recorded_at: string},
     *     path: array<int, array{latitude: float, longitude: float, recorded_at: string}>
     * }
     */
    public function getTodayTrack(int $deliveryManId): array
    {
        [$startOfDay, $endOfDay] = BusinessDay::todayRange();

        $points = DeliveryManLocation::query()
            ->where('delivery_man_id', $deliveryManId)
            ->whereBetween('recorded_at', [$startOfDay, $endOfDay])
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get(['latitude', 'longitude', 'accuracy', 'recorded_at']);

        $path = [];
        foreach ($points as $point) {
            $path[] = [
                'latitude' => (float) $point->latitude,
                'longitude' => (float) $point->longitude,
                'recorded_at' => $this->toBusinessTime($point->recorded_at),
            ];
        }

        $last = $points->last();

        return [
            'distance_km' => round($this->distanceInMeters($points->all()) / 1000, 2),
            'points_count' => $points->count(),
            'last_location' => $last ? [
                'latitude' => (float) $last->latitude,
                'longitude' => (float) $last->longitude,
                'accuracy' => $last->accuracy !== null ? (float) $last->accuracy : null,
                'recorded_at' => $this->toBusinessTime($last->recorded_at),
            ] : null,
            'path' => $path,
        ];
    }

    /**
     * Delete points older than the retention window. Returns how many rows were removed.
     */
    public function purgeOld(int $days = self::RETENTION_DAYS): int
    {
        return DeliveryManLocation::query()
            ->where('recorded_at', '<', now()->subDays($days))
            ->delete();
    }

    /**
     * Total distance of an ordered list of points, in metres, ignoring GPS jitter and unreliable points.
     *
     * @param  array<int, DeliveryManLocation>  $points
     */
    /**
     * A stored time as the clock reads in the business timezone (Cairo); the app timezone is a different one.
     */
    private function toBusinessTime(Carbon $time): string
    {
        return $time->copy()->setTimezone(config('order_regions.timezone'))->toDateTimeString();
    }

    private function distanceInMeters(array $points): float
    {
        $total = 0.0;
        $previous = null;

        foreach ($points as $point) {
            if ($point->accuracy !== null && $point->accuracy > self::MAX_ACCURACY_METERS) {
                continue;
            }

            if ($previous !== null) {
                $segment = $this->haversineMeters(
                    (float) $previous->latitude,
                    (float) $previous->longitude,
                    (float) $point->latitude,
                    (float) $point->longitude,
                );

                if ($segment >= self::MIN_MOVE_METERS) {
                    $total += $segment;
                }
            }

            $previous = $point;
        }

        return $total;
    }

    /**
     * Great-circle distance between two coordinates, in metres.
     */
    private function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $latFrom = deg2rad($lat1);
        $latTo = deg2rad($lat2);
        $latDelta = deg2rad($lat2 - $lat1);
        $lonDelta = deg2rad($lon2 - $lon1);

        $a = sin($latDelta / 2) ** 2
            + cos($latFrom) * cos($latTo) * sin($lonDelta / 2) ** 2;

        return self::EARTH_RADIUS_METERS * 2 * asin(min(1.0, sqrt($a)));
    }
}
