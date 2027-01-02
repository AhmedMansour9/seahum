<?php

namespace App\Services;

/**
 * Puts delivery stops in a short order by straight-line distance; StreetRouteService improves it by streets and traffic.
 */
class DeliveryRoutePlanner
{
    private const EARTH_RADIUS_METERS = 6371000.0;
    private const MAX_IMPROVEMENT_ROUNDS = 20;
    private const MIN_IMPROVEMENT_METERS = 1.0;

    /**
     * The stops arranged by hand keep their order, each other stop goes where it adds the least distance,
     * and stops with no point and no place come last.
     *
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points by stop id
     * @param array<int, int> $arrangedIds
     * @param array{0: float, 1: float}|null $start
     * @return array<int, int> all stop ids in order
     */
    public function plan(array $stopIds, array $points, array $arrangedIds = [], ?array $start = null): array
    {
        $freeIds = array_values(array_diff($stopIds, $arrangedIds));
        $locatedIds = array_values(array_filter($freeIds, fn (int $stopId): bool => isset($points[$stopId])));
        $unlocatedIds = array_values(array_diff($freeIds, $locatedIds));

        $route = empty($arrangedIds)
            ? $this->getShortRoute(stopIds: $locatedIds, points: $points, start: $start)
            : $this->insertStops(route: array_values($arrangedIds), stopIds: $locatedIds, points: $points, start: $start);

        return [...$route, ...$unlocatedIds];
    }

    /**
     * @param array{0: float, 1: float} $from
     * @param array{0: float, 1: float} $to
     */
    public static function getDistanceInMeters(array $from, array $to): float
    {
        $latitudeDelta = deg2rad($to[0] - $from[0]);
        $longitudeDelta = deg2rad($to[1] - $from[1]);
        $haversine = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($from[0])) * cos(deg2rad($to[0])) * sin($longitudeDelta / 2) ** 2;

        return self::EARTH_RADIUS_METERS * 2 * asin(min(1.0, sqrt($haversine)));
    }

    /**
     * With no start the day may begin at any stop, so the first stop of each route is tried.
     *
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{0: float, 1: float}|null $start
     * @return array<int, int>
     */
    private function getShortRoute(array $stopIds, array $points, ?array $start): array
    {
        if (count($stopIds) < 2) {
            return $stopIds;
        }
        if ($start !== null) {
            return $this->untangle(route: $this->getNearestNextRoute(stopIds: $stopIds, points: $points, start: $start), points: $points, start: $start);
        }

        $routes = array_map(fn (int $firstId): array => $this->getNearestNextRoute(stopIds: $stopIds, points: $points, start: $points[$firstId]), $stopIds);
        usort($routes, fn (array $first, array $second): int => $this->getLength(route: $first, points: $points) <=> $this->getLength(route: $second, points: $points));

        return $this->untangle(route: $routes[0], points: $points, start: null);
    }

    /**
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{0: float, 1: float} $start
     * @return array<int, int>
     */
    private function getNearestNextRoute(array $stopIds, array $points, array $start): array
    {
        $route = [];
        $position = $start;
        while (!empty($stopIds)) {
            usort($stopIds, fn (int $first, int $second): int => self::getDistanceInMeters(from: $position, to: $points[$first]) <=> self::getDistanceInMeters(from: $position, to: $points[$second]));
            $nextId = array_shift($stopIds);
            $route[] = $nextId;
            $position = $points[$nextId];
        }

        return $route;
    }

    /**
     * Turns around any part of the route that is shorter the other way (2-opt).
     *
     * @param array<int, int> $route
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{0: float, 1: float}|null $start
     * @return array<int, int>
     */
    private function untangle(array $route, array $points, ?array $start): array
    {
        $count = count($route);
        for ($round = 0; $round < self::MAX_IMPROVEMENT_ROUNDS; $round++) {
            $isImproved = false;
            for ($from = 0; $from < $count - 1; $from++) {
                for ($to = $from + 1; $to < $count; $to++) {
                    $before = $from > 0 ? $points[$route[$from - 1]] : $start;
                    $after = $to < $count - 1 ? $points[$route[$to + 1]] : null;
                    $currentLength = $this->getLegLength(from: $before, to: $points[$route[$from]]) + $this->getLegLength(from: $points[$route[$to]], to: $after);
                    $turnedLength = $this->getLegLength(from: $before, to: $points[$route[$to]]) + $this->getLegLength(from: $points[$route[$from]], to: $after);
                    if ($turnedLength < $currentLength - self::MIN_IMPROVEMENT_METERS) {
                        array_splice($route, $from, $to - $from + 1, array_reverse(array_slice($route, $from, $to - $from + 1)));
                        $isImproved = true;
                    }
                }
            }
            if (!$isImproved) {
                break;
            }
        }

        return $route;
    }

    /**
     * @param array<int, int> $route
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{0: float, 1: float}|null $start
     * @return array<int, int>
     */
    private function insertStops(array $route, array $stopIds, array $points, ?array $start): array
    {
        foreach ($stopIds as $stopId) {
            $bestPlace = count($route);
            $leastAddedLength = INF;
            for ($place = count($route); $place >= 0; $place--) {
                $before = $this->getLastPoint(stopIds: array_slice($route, 0, $place), points: $points) ?? $start;
                $after = $this->getLastPoint(stopIds: array_reverse(array_slice($route, $place)), points: $points);
                $addedLength = $this->getLegLength(from: $before, to: $points[$stopId])
                    + $this->getLegLength(from: $points[$stopId], to: $after)
                    - $this->getLegLength(from: $before, to: $after);
                if ($addedLength < $leastAddedLength - self::MIN_IMPROVEMENT_METERS) {
                    $leastAddedLength = $addedLength;
                    $bestPlace = $place;
                }
            }
            array_splice($route, $bestPlace, 0, [$stopId]);
        }

        return $route;
    }

    /**
     * @param array<int, int> $stopIds
     * @param array<int, array{0: float, 1: float}> $points
     * @return array{0: float, 1: float}|null
     */
    private function getLastPoint(array $stopIds, array $points): ?array
    {
        foreach (array_reverse($stopIds) as $stopId) {
            if (isset($points[$stopId])) {
                return $points[$stopId];
            }
        }

        return null;
    }

    /**
     * @param array{0: float, 1: float}|null $from
     * @param array{0: float, 1: float}|null $to
     */
    private function getLegLength(?array $from, ?array $to): float
    {
        return $from !== null && $to !== null ? self::getDistanceInMeters(from: $from, to: $to) : 0.0;
    }

    /**
     * @param array<int, int> $route
     * @param array<int, array{0: float, 1: float}> $points
     */
    private function getLength(array $route, array $points): float
    {
        $length = 0.0;
        for ($index = 1; $index < count($route); $index++) {
            $length += self::getDistanceInMeters(from: $points[$route[$index - 1]], to: $points[$route[$index]]);
        }

        return $length;
    }
}
