<?php

namespace App\Services;

use App\Models\DeliveryManLocation;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * One delivery man's day as a timeline: what he delivered, then the stops left in the order to visit them.
 * The order is only a suggestion until someone arranges the stops by hand; that arrangement is the orders' manual rank.
 */
class DeliveryManRouteService
{
    private const START_LOCATION_MAX_AGE_MINUTES = 60;
    private const LIST_ORDER_MAX_AGE_MINUTES = 30;

    public function __construct(
        private readonly DeliveryAppStaffService $deliveryAppStaffService,
        private readonly OrderMapLocationService $orderMapLocationService,
        private readonly DeliveryRoutePlanner    $deliveryRoutePlanner,
        private readonly StreetRouteService      $streetRouteService,
    )
    {
    }

    /**
     * @param bool $ignoreArrangement suggests the whole route again without changing the saved arrangement
     * @param bool $hidesStart leaves out the way to the first stop, which begins where the delivery man is
     * @return array{
     *     is_arranged: bool,
     *     starts_from_current_location: bool,
     *     missing_location_count: int,
     *     remaining_distance_km: float,
     *     remaining_minutes: int|null,
     *     uses_streets: bool,
     *     completed: array<int, array<string, mixed>>,
     *     stops: array<int, array<string, mixed>>
     * }
     */
    public function getRoute(int $deliveryManId, bool $ignoreArrangement = false, bool $hidesStart = false): array
    {
        [
            'orders' => $orders,
            'locations' => $locations,
            'points' => $points,
            'start' => $start,
            'is_current_start' => $isCurrentStart,
            'stop_ids' => $stopIds,
            'street_route' => $streetRoute,
        ] = $this->planStops(deliveryManId: $deliveryManId, ignoreArrangement: $ignoreArrangement, requestsStreets: true);
        $stops = $this->formatStops(
            orders: collect($stopIds)->map(fn (int $orderId): Order => $orders->get($orderId)),
            locations: $locations,
            start: $start,
            legs: $streetRoute['legs'] ?? [],
        );
        if ($hidesStart && $isCurrentStart && $stops) {
            $stops[0]['path_from_previous'] = null;
        }

        return [
            'is_arranged' => $orders->whereNotNull('manual_rank')->isNotEmpty(),
            'starts_from_current_location' => $isCurrentStart,
            'missing_location_count' => count($orders) - count($points),
            'remaining_distance_km' => round(array_sum(array_column($stops, 'distance_from_previous_km')), 1),
            'remaining_minutes' => $streetRoute ? array_sum(array_column($stops, 'minutes_from_previous')) : null,
            'uses_streets' => $streetRoute !== null,
            'completed' => $this->getCompletedStops(deliveryManId: $deliveryManId),
            'stops' => $stops,
        ];
    }

    /**
     * The stops left in the order to visit them, for sorting his orders in a list. Streets are used only when already known,
     * so a list never waits for Google, and the next pages keep the order of the first one.
     *
     * @return array<int, int>
     */
    public function getStopIds(int $deliveryManId, bool $isFirstPage = true): array
    {
        $cacheKey = "route-list-order:{$deliveryManId}";
        $stopIds = $isFirstPage ? null : Cache::get($cacheKey);
        if ($stopIds === null) {
            $stopIds = $this->planStops(deliveryManId: $deliveryManId, ignoreArrangement: false, requestsStreets: false)['stop_ids'];
            Cache::put($cacheKey, $stopIds, now()->addMinutes(self::LIST_ORDER_MAX_AGE_MINUTES));
        }

        return $stopIds;
    }

    /**
     * @return array{
     *     orders: Collection<int, Order>,
     *     locations: array<int, array{status: string, latitude: float|null, longitude: float|null, has_conflict: bool}>,
     *     points: array<int, array{0: float, 1: float}>,
     *     start: array{0: float, 1: float}|null,
     *     is_current_start: bool,
     *     stop_ids: array<int, int>,
     *     street_route: array{suggested_ids: array<int, int>, legs: array<int, array{meters: int, seconds: int, path: string|null}>}|null
     * }
     */
    private function planStops(int $deliveryManId, bool $ignoreArrangement, bool $requestsStreets): array
    {
        $orders = Order::with(['customer:id,f_name,l_name,phone', 'deliveryMan:id,f_name,l_name,phone', 'shippingAddress', 'details'])
            ->where(['delivery_man_id' => $deliveryManId, 'order_type' => 'default_type'])
            ->whereIn('order_status', Order::OPEN_ORDER_STATUSES)
            ->withoutPostponed()
            ->manuallyRanked()
            ->orderBy('id')
            ->get()
            ->keyBy('id');
        $locations = $this->orderMapLocationService->getLocations(orders: $orders);
        $points = collect($locations)
            ->filter(fn (array $location): bool => $location['status'] === OrderMapLocationService::READY)
            ->map(fn (array $location): array => [$location['latitude'], $location['longitude']])
            ->all();
        $arrangedIds = $ignoreArrangement ? [] : $orders->whereNotNull('manual_rank')->keys()->all();
        $currentPoint = $this->getCurrentPoint(deliveryManId: $deliveryManId);
        $start = $currentPoint ?? $this->getLastDeliveredPoint(deliveryManId: $deliveryManId) ?? config('order_regions.route_start');

        $stopIds = $this->deliveryRoutePlanner->plan(
            stopIds: $orders->keys()->all(),
            points: $points,
            arrangedIds: $arrangedIds,
            start: $start,
        );
        $streetRoute = $this->getStreetRoute(deliveryManId: $deliveryManId, stopIds: $stopIds, arrangedIds: $arrangedIds, points: $points, start: $start, isCurrentStart: $currentPoint !== null, requestsStreets: $requestsStreets);
        if ($streetRoute) {
            $suggestedIds = $streetRoute['suggested_ids'];
            $stopIds = [...$arrangedIds, ...$suggestedIds, ...array_diff($stopIds, $arrangedIds, $suggestedIds)];
        }

        return [
            'orders' => $orders,
            'locations' => $locations,
            'points' => $points,
            'start' => $start,
            'is_current_start' => $currentPoint !== null,
            'stop_ids' => $stopIds,
            'street_route' => $streetRoute,
        ];
    }

    /**
     * The arranged stops are measured as they are, and the others are ordered by streets from the last of them.
     *
     * @param array<int, int> $stopIds
     * @param array<int, int> $arrangedIds
     * @param array<int, array{0: float, 1: float}> $points
     * @param array{0: float, 1: float}|null $start
     * @return array{suggested_ids: array<int, int>, legs: array<int, array{meters: int, seconds: int, path: string|null}>}|null
     *     null unless the streets are known for the whole route
     */
    private function getStreetRoute(int $deliveryManId, array $stopIds, array $arrangedIds, array $points, ?array $start, bool $isCurrentStart, bool $requestsStreets): ?array
    {
        $locatedIds = array_values(array_filter($stopIds, fn (int $stopId): bool => isset($points[$stopId])));
        $arrangedIds = array_values(array_intersect($locatedIds, $arrangedIds));
        $suggestedIds = array_values(array_diff($locatedIds, $arrangedIds));
        $legs = [];

        // A single stop with nowhere to come from has no way to measure.
        if (count($arrangedIds) > ($start === null ? 1 : 0)) {
            $arrangedRoute = $this->streetRouteService->getRoute(deliveryManId: $deliveryManId, stopIds: $arrangedIds, points: $points, start: $start, keepsOrder: true, isCurrentStart: $isCurrentStart, requestsUnknown: $requestsStreets);
            if (!$arrangedRoute) {
                return null;
            }
            $legs = $arrangedRoute['legs'];
        }

        if (!empty($suggestedIds)) {
            $suggestedRoute = $this->streetRouteService->getRoute(
                deliveryManId: $deliveryManId,
                stopIds: $suggestedIds,
                points: $points,
                start: $this->deliveryRoutePlanner->getLastPoint(stopIds: $arrangedIds, points: $points) ?? $start,
                keepsOrder: false,
                arrangedStopId: end($arrangedIds) ?: null,
                isCurrentStart: $isCurrentStart,
                requestsUnknown: $requestsStreets,
            );
            if (!$suggestedRoute) {
                return null;
            }
            $suggestedIds = $suggestedRoute['stop_ids'];
            $legs += $suggestedRoute['legs'];
        }

        return $legs ? ['suggested_ids' => $suggestedIds, 'legs' => $legs] : null;
    }

    /**
     * Saves the stops in the given order; his open orders left out go back to the suggested order, all of them for an empty list.
     *
     * @param array<int, int> $orderIds
     * @return bool false when one of the orders is no longer an open order of this delivery man
     */
    public function arrangeStops(int $deliveryManId, array $orderIds): bool
    {
        $openOrderIds = Order::where(['delivery_man_id' => $deliveryManId, 'order_type' => 'default_type'])
            ->whereIn('order_status', Order::OPEN_ORDER_STATUSES)
            ->pluck('id')
            ->all();
        if (array_diff($orderIds, $openOrderIds)) {
            return false;
        }

        $this->deliveryAppStaffService->updateManualRanks(
            orderedIds: $orderIds,
            removedIds: array_values(array_diff($openOrderIds, $orderIds)),
        );

        return true;
    }

    /**
     * @param Collection<int, Order> $orders
     * @param array<int, array{status: string, latitude: float|null, longitude: float|null, has_conflict: bool}> $locations
     * @param array{0: float, 1: float}|null $start
     * @param array<int, array{meters: int, seconds: int, path: string|null}> $legs by order id; a stop without one is measured in a straight line
     * @return array<int, array<string, mixed>>
     */
    private function formatStops(Collection $orders, array $locations, ?array $start, array $legs): array
    {
        $previousPoint = $start;

        return $orders->values()->map(function (Order $order, int $index) use ($locations, $legs, &$previousPoint): array {
            $item = $this->deliveryAppStaffService->formatOrderListItem(order: $order);
            $location = $locations[$order['id']];
            $point = $location['status'] === OrderMapLocationService::READY ? [$location['latitude'], $location['longitude']] : null;
            $leg = $legs[$order['id']] ?? null;
            $distance = $leg['meters'] ?? ($point && $previousPoint ? DeliveryRoutePlanner::getDistanceInMeters(from: $previousPoint, to: $point) : null);
            $previousPoint = $point ?? $previousPoint;

            return [
                'position' => $index + 1,
                'order_id' => $order['id'],
                'order_status' => $item['order_status'],
                'is_paused' => (bool)$order['is_pause'],
                'customer' => $item['customer'],
                'total_amount' => $item['total_amount'],
                'amount_to_collect' => $item['payment_status'] === 'paid' ? (float)$order['edit_due_amount'] : $item['total_amount'],
                'delivery_period' => $item['delivery_period'],
                'order_note' => $item['order_note'],
                'is_arranged' => $order['manual_rank'] !== null,
                'location_status' => $location['status'],
                'latitude' => $location['latitude'],
                'longitude' => $location['longitude'],
                'has_location_conflict' => $location['has_conflict'],
                'distance_from_previous_km' => $distance !== null ? round($distance / 1000, 1) : null,
                'minutes_from_previous' => $leg ? (int)ceil($leg['seconds'] / 60) : null,
                'path_from_previous' => $leg['path'] ?? null,
            ];
        })->all();
    }

    /**
     * Counted by the same day as the delivery man's day summary.
     *
     * @return array<int, array{order_id: int, customer_name: string|null, latitude: float|null, longitude: float|null, delivered_at: string|null}>
     */
    private function getCompletedStops(int $deliveryManId): array
    {
        $today = now(config('order_regions.timezone'))->startOfDay();
        $orders = Order::with(['customer:id,f_name,l_name,phone', 'deliveryMan:id,f_name,l_name,phone', 'shippingAddress', 'details'])
            ->where(['delivery_man_id' => $deliveryManId, 'order_type' => 'default_type'])
            ->deliveredBetween(dateFrom: $today, dateTo: $today)
            ->get();
        $deliveredTimes = OrderStatusHistory::whereIn('order_id', $orders->pluck('id'))
            ->where('status', 'delivered')
            ->orderBy('id')
            ->pluck('created_at', 'order_id');
        $locations = $this->orderMapLocationService->getLocations(orders: $orders);

        return $orders
            ->sortBy(fn (Order $order): int => ($deliveredTimes->get($order['id']) ?? $order['updated_at'])->getTimestamp())
            ->map(function (Order $order) use ($deliveredTimes, $locations): array {
                $customer = $this->deliveryAppStaffService->formatOrderListItem(order: $order)['customer'];

                return [
                    'order_id' => $order['id'],
                    'customer_name' => $customer['name'],
                    'latitude' => $locations[$order['id']]['latitude'],
                    'longitude' => $locations[$order['id']]['longitude'],
                    'delivered_at' => $this->toBusinessTime(time: $deliveredTimes->get($order['id']) ?? $order['updated_at']),
                ];
            })
            ->values()
            ->all();
    }

    private function toBusinessTime(Carbon $time): string
    {
        return $time->copy()->setTimezone(config('order_regions.timezone'))->toDateTimeString();
    }

    /**
     * @return array{0: float, 1: float}|null null when his phone sent no recent location
     */
    private function getCurrentPoint(int $deliveryManId): ?array
    {
        $location = DeliveryManLocation::where('delivery_man_id', $deliveryManId)
            ->where('recorded_at', '>=', now()->subMinutes(self::START_LOCATION_MAX_AGE_MINUTES))
            ->latest('recorded_at')
            ->first();

        return $location ? [$location->latitude, $location->longitude] : null;
    }

    /**
     * @return array{0: float, 1: float}|null where he delivered last today
     */
    private function getLastDeliveredPoint(int $deliveryManId): ?array
    {
        $stop = collect($this->getCompletedStops(deliveryManId: $deliveryManId))->whereNotNull('latitude')->last();

        return $stop ? [$stop['latitude'], $stop['longitude']] : null;
    }
}
