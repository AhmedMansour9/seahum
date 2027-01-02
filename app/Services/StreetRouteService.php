<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Orders delivery stops by driving time in the current traffic, with Google's Routes API.
 * Each request is billed, so an answer is used again while it still fits and a daily limit keeps the requests inside the free ones.
 */
class StreetRouteService
{
    private const ENDPOINT = 'https://routes.googleapis.com/directions/v2:computeRoutes';
    private const FIELDS = 'routes.optimizedIntermediateWaypointIndex,routes.legs.distanceMeters,routes.legs.duration,routes.legs.polyline.encodedPolyline';

    /** The last stop is the destination, and Google takes 25 stops before it. */
    private const MAX_STOPS = 26;
    private const TIMEOUT_SECONDS = 5;
    private const CONNECT_TIMEOUT_SECONDS = 2;
    private const TRAFFIC_MAX_AGE_MINUTES = 30;
    private const PAUSE_AFTER_FAILURE_MINUTES = 5;
    private const PAUSE_CACHE_KEY = 'street-route-paused';
    private const LIMITER_KEY = 'street-route-requests';
    private const SECONDS_IN_DAY = 86400;

    /**
     * @param array<int, int> $stopIds in their straight-line order, whose last stop stays the last
     * @param array<int, array{0: float, 1: float}> $points by stop id
     * @param array{0: float, 1: float}|null $start
     * @param bool $keepsOrder measures the stops as they are, for the ones arranged by hand
     * @param int|null $arrangedStopId the arranged stop the others start from, as another one gives them another route
     * @param bool $isCurrentStart whether the start is where he is now; a guessed start is replaced once that is known
     * @param bool $requestsUnknown false answers only from what is already known, without waiting for Google
     * @return array{stop_ids: array<int, int>, legs: array<int, array{meters: int, seconds: int, path: string|null}>}|null
     *     legs by the stop they lead to, null when the streets are not known
     */
    public function getRoute(int $deliveryManId, array $stopIds, array $points, ?array $start, bool $keepsOrder, ?int $arrangedStopId = null, bool $isCurrentStart = true, bool $requestsUnknown = true): ?array
    {
        $stopIds = array_slice($stopIds, 0, self::MAX_STOPS);
        if (!config('services.google_routes.is_enabled') || count($stopIds) + ($start !== null ? 1 : 0) < 2) {
            return null;
        }

        $cacheKey = "street-route:{$deliveryManId}:" . ($keepsOrder ? 'arranged' : 'suggested') . ($arrangedStopId ? ":{$arrangedStopId}" : '') . ($isCurrentStart ? '' : ':guessed-start');
        $knownRoute = $this->getRemainingRoute(route: Cache::get($cacheKey), stopIds: $stopIds, points: $points, keepsOrder: $keepsOrder);
        if ($knownRoute || !$requestsUnknown) {
            return $knownRoute;
        }

        $route = $this->requestRoute(stopIds: $stopIds, points: $points, start: $start, keepsOrder: $keepsOrder);
        if ($route) {
            Cache::put($cacheKey, [...$route, 'points' => $points], now()->addMinutes(self::TRAFFIC_MAX_AGE_MINUTES));
        }

        return $route;
    }

    /**
     * Delivering the stops in order leaves the end of the same route, which needs no new request.
     *
     * @param array<string, mixed>|null $route
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points
     * @return array{stop_ids: array<int, int>, legs: array<int, array{meters: int, seconds: int, path: string|null}>}|null
     */
    private function getRemainingRoute(?array $route, array $stopIds, array $points, bool $keepsOrder): ?array
    {
        if (!$route) {
            return null;
        }
        $remainingIds = array_slice($route['stop_ids'], -count($stopIds));
        $hasSameStops = $keepsOrder ? $remainingIds === $stopIds : count($remainingIds) === count($stopIds) && !array_diff($stopIds, $remainingIds);
        foreach ($stopIds as $stopId) {
            $hasSameStops = $hasSameStops && ($route['points'][$stopId] ?? null) === $points[$stopId];
        }

        return $hasSameStops ? ['stop_ids' => $remainingIds, 'legs' => array_intersect_key($route['legs'], array_flip($remainingIds))] : null;
    }

    /**
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{0: float, 1: float}|null $start
     * @return array{stop_ids: array<int, int>, legs: array<int, array{meters: int, seconds: int, path: string|null}>}|null
     */
    private function requestRoute(array $stopIds, array $points, ?array $start, bool $keepsOrder): ?array
    {
        $apiKey = getWebConfig(name: 'map_api_key_server');
        if (empty($apiKey) || Cache::has(self::PAUSE_CACHE_KEY) || RateLimiter::tooManyAttempts(self::LIMITER_KEY, config('services.google_routes.daily_limit'))) {
            return null;
        }
        RateLimiter::hit(self::LIMITER_KEY, self::SECONDS_IN_DAY);

        $firstId = $start === null ? array_shift($stopIds) : null;
        $lastId = array_pop($stopIds);
        $isOptimized = !$keepsOrder && count($stopIds) > 1;

        try {
            $response = Http::withHeaders(['X-Goog-Api-Key' => $apiKey, 'X-Goog-FieldMask' => self::FIELDS])
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(self::TIMEOUT_SECONDS)
                ->post(self::ENDPOINT, [
                    'origin' => $this->formatWaypoint(point: $start ?? $points[$firstId]),
                    'destination' => $this->formatWaypoint(point: $points[$lastId]),
                    'intermediates' => array_map(fn (int $stopId): array => $this->formatWaypoint(point: $points[$stopId]), $stopIds),
                    'travelMode' => 'DRIVE',
                    'routingPreference' => 'TRAFFIC_AWARE',
                    'optimizeWaypointOrder' => $isOptimized,
                ]);
        } catch (ConnectionException) {
            return $this->pauseRequests(reason: 'no answer');
        }

        $legs = $response->json('routes.0.legs') ?? [];
        $order = $isOptimized ? ($response->json('routes.0.optimizedIntermediateWaypointIndex') ?? []) : array_keys($stopIds);
        if (!$response->successful() || count($legs) !== count($stopIds) + 1 || count($order) !== count($stopIds) || array_diff(array_keys($stopIds), $order)) {
            return $this->pauseRequests(reason: 'status ' . $response->status());
        }

        $orderedIds = [...array_map(fn (int $index): int => $stopIds[$index], $order), $lastId];

        return [
            'stop_ids' => $firstId === null ? $orderedIds : [$firstId, ...$orderedIds],
            'legs' => array_combine($orderedIds, array_map(fn (array $leg): array => [
                'meters' => (int)($leg['distanceMeters'] ?? 0),
                'seconds' => (int)($leg['duration'] ?? 0),
                'path' => $leg['polyline']['encodedPolyline'] ?? null,
            ], $legs)),
        ];
    }

    private function pauseRequests(string $reason): null
    {
        Log::warning("Street route is not available: {$reason}");
        Cache::put(self::PAUSE_CACHE_KEY, true, now()->addMinutes(self::PAUSE_AFTER_FAILURE_MINUTES));

        return null;
    }

    /**
     * @param array{0: float, 1: float} $point
     * @return array<string, mixed>
     */
    private function formatWaypoint(array $point): array
    {
        return ['location' => ['latLng' => ['latitude' => $point[0], 'longitude' => $point[1]]]];
    }
}
