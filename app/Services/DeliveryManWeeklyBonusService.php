<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * Weekly competition of the delivery men: one point per delivered order, minus one per canceled, returned or failed order.
 * The week runs Saturday to Friday in the business timezone; only delivery men with enough finished orders can win.
 */
class DeliveryManWeeklyBonusService
{
    public const DEFAULT_BONUS_AMOUNT = 500;

    public const DEFAULT_MINIMUM_FINISHED_ORDERS = 30;

    public const BONUS_AMOUNT_SETTING = 'delivery_man_weekly_bonus_amount';

    public const MINIMUM_ORDERS_SETTING = 'delivery_man_weekly_bonus_minimum_orders';

    public const DELIVERED_STATUS = 'delivered';

    public const UNSUCCESSFUL_STATUSES = ['canceled', 'returned', 'failed'];

    /**
     * @return array<string, mixed>
     */
    public function getLeaderboardPayload(): array
    {
        [$weekStart, $weekEnd] = $this->getWeekRange(moment: Carbon::now(config('order_regions.timezone')));
        [$lastWeekStart, $lastWeekEnd] = [$weekStart->copy()->subWeek(), $weekEnd->copy()->subWeek()];
        $standings = $this->getStandings(weekStart: $weekStart, weekEnd: $weekEnd);
        $lastWeekWinner = $this->getStandings(weekStart: $lastWeekStart, weekEnd: $lastWeekEnd)->first(fn (array $row) => $row['is_qualified']);

        return [
            'bonus_amount' => $this->getBonusAmount(),
            'minimum_orders' => $this->getMinimumFinishedOrders(),
            'week_start' => $weekStart->toDateString(),
            'week_end' => $weekEnd->toDateString(),
            'days_left' => (int)Carbon::now(config('order_regions.timezone'))->startOfDay()->diffInDays($weekEnd->copy()->startOfDay()) + 1,
            'leader' => $standings->first(fn (array $row) => $row['is_qualified']),
            'standings' => $standings->values(),
            'last_week' => [
                'week_start' => $lastWeekStart->toDateString(),
                'week_end' => $lastWeekEnd->toDateString(),
                'winner' => $lastWeekWinner,
            ],
        ];
    }

    /**
     * Prize of the week's winner, set by the admin in the delivery man settings.
     */
    public function getBonusAmount(): float
    {
        return (float)(getWebConfig(name: self::BONUS_AMOUNT_SETTING) ?? self::DEFAULT_BONUS_AMOUNT);
    }

    /**
     * Delivered plus unsuccessful orders a delivery man needs in the week to compete, set by the admin.
     */
    public function getMinimumFinishedOrders(): int
    {
        return (int)(getWebConfig(name: self::MINIMUM_ORDERS_SETTING) ?? self::DEFAULT_MINIMUM_FINISHED_ORDERS);
    }

    /**
     * Saturday 00:00 to Friday 23:59:59 of the week containing the given moment, in the moment's timezone.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    public function getWeekRange(Carbon $moment): array
    {
        $weekStart = $moment->copy()->startOfWeek(Carbon::SATURDAY);

        return [$weekStart, $weekStart->copy()->addDays(6)->endOfDay()];
    }

    /**
     * Qualified delivery men first, each group ordered by points, then delivered orders, then lower cancellation rate.
     *
     * @return Collection<int, array{rank: int|null, delivery_man_id: int, name: string, delivered_count: int, unsuccessful_count: int, finished_count: int, points: int, cancellation_rate: float, is_qualified: bool}>
     */
    public function getStandings(Carbon $weekStart, Carbon $weekEnd): Collection
    {
        $finishedCounts = $this->getFinishedOrderCounts(
            rangeStart: $weekStart->copy()->setTimezone(config('app.timezone')),
            rangeEnd: $weekEnd->copy()->setTimezone(config('app.timezone')),
        );

        $minimumFinishedOrders = $this->getMinimumFinishedOrders();
        $standings = DeliveryMan::where(['seller_id' => 0, 'app_role' => DeliveryManAppRole::DeliveryMan->value])
            ->where(fn ($query) => $query->where('is_active', 1)->orWhereIn('id', $finishedCounts->keys()))
            ->get(['id', 'f_name', 'l_name'])
            ->map(function (DeliveryMan $deliveryMan) use ($finishedCounts, $minimumFinishedOrders) {
                $counts = $finishedCounts->get($deliveryMan['id'], []);
                $deliveredCount = (int)($counts[self::DELIVERED_STATUS] ?? 0);
                $unsuccessfulCount = (int)collect(self::UNSUCCESSFUL_STATUSES)->sum(fn (string $status) => $counts[$status] ?? 0);
                $finishedCount = $deliveredCount + $unsuccessfulCount;

                return [
                    'rank' => null,
                    'delivery_man_id' => (int)$deliveryMan['id'],
                    'name' => trim($deliveryMan['f_name'] . ' ' . $deliveryMan['l_name']),
                    'delivered_count' => $deliveredCount,
                    'unsuccessful_count' => $unsuccessfulCount,
                    'finished_count' => $finishedCount,
                    'points' => $deliveredCount - $unsuccessfulCount,
                    'cancellation_rate' => $finishedCount > 0 ? round($unsuccessfulCount * 100 / $finishedCount, 1) : 0.0,
                    'is_qualified' => $finishedCount >= $minimumFinishedOrders,
                ];
            })
            ->sort(fn (array $first, array $second) => [$second['is_qualified'], $second['points'], $second['delivered_count'], $first['cancellation_rate'], $first['name']]
                <=> [$first['is_qualified'], $first['points'], $first['delivered_count'], $second['cancellation_rate'], $second['name']])
            ->values();

        $rank = 0;

        return $standings->map(function (array $row) use (&$rank) {
            $row['rank'] = $row['is_qualified'] ? ++$rank : null;

            return $row;
        });
    }

    /**
     * Orders of each delivery man that reached a final status inside the range. The status history decides when an order
     * finished; orders without a history row for their status fall back to their last update.
     *
     * @return Collection<int, array<string, int>>
     */
    private function getFinishedOrderCounts(Carbon $rangeStart, Carbon $rangeEnd): Collection
    {
        $finalStatuses = [self::DELIVERED_STATUS, ...self::UNSUCCESSFUL_STATUSES];

        return Order::where('order_type', 'default_type')
            ->whereNotNull('delivery_man_id')
            ->whereIn('order_status', $finalStatuses)
            ->where(function ($query) use ($rangeStart, $rangeEnd) {
                $query->whereExists(fn ($history) => $history->from('order_status_histories')
                    ->whereColumn('order_status_histories.order_id', 'orders.id')
                    ->whereColumn('order_status_histories.status', 'orders.order_status')
                    ->whereBetween('order_status_histories.created_at', [$rangeStart, $rangeEnd]))
                    ->orWhere(fn ($query) => $query
                        ->whereNotExists(fn ($history) => $history->from('order_status_histories')
                            ->whereColumn('order_status_histories.order_id', 'orders.id')
                            ->whereColumn('order_status_histories.status', 'orders.order_status'))
                        ->whereBetween('orders.updated_at', [$rangeStart, $rangeEnd]));
            })
            ->selectRaw('delivery_man_id, order_status, count(*) as total')
            ->groupBy('delivery_man_id', 'order_status')
            ->get()
            ->groupBy('delivery_man_id')
            ->map(fn (Collection $rows) => $rows->pluck('total', 'order_status')->map(fn ($total) => (int)$total)->all());
    }
}
