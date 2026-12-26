<?php

namespace App\Services;

use App\Models\LateDeliveryAlert;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Follows the orders out with a delivery man and tells the admins about the late ones: once for each, then in a summary of the day.
 */
class LateDeliveryService
{
    public function __construct(
        private readonly OrderDeliveryPeriodService $orderDeliveryPeriodService,
        private readonly StaffNotificationService   $staffNotificationService,
    )
    {
    }

    /**
     * @return int How many orders the admins were told about now.
     */
    public function notifyNewLateOrders(): int
    {
        $ordersOut = $this->getOrdersOut();
        $deliveryTimes = $this->getDeliveryTimes(ordersOut: $ordersOut);
        $lateSince = now()->subMinutes(config('late_delivery.alert_after_minutes'));

        $newLateOrders = $ordersOut
            ->map(fn (array $orderOut) => $orderOut + [
                'due_at' => $this->getDueAt(
                    deliveryPeriod: $orderOut['delivery_period'],
                    sentOutAt: $orderOut['sent_out_at'],
                    firstDeliveryAt: $deliveryTimes->get($orderOut['delivery_man_id'], collect())->first(fn (Carbon $deliveredAt) => $deliveredAt->gte($orderOut['sent_out_at'])),
                ),
            ])
            ->filter(fn (array $orderOut) => $orderOut['due_at']->lte($lateSince))
            ->map(fn (array $orderOut) => LateDeliveryAlert::firstOrCreate(
                ['order_id' => $orderOut['order_id'], 'sent_out_at' => $orderOut['sent_out_at']],
                ['delivery_man_id' => $orderOut['delivery_man_id'], 'due_at' => $orderOut['due_at']],
            ))
            ->filter(fn (LateDeliveryAlert $lateOrder) => $lateOrder->wasRecentlyCreated)
            ->sortBy('due_at')
            ->values();
        if ($newLateOrders->isNotEmpty()) {
            $this->staffNotificationService->notifyLateOrders(lateOrders: $newLateOrders);
        }

        return $newLateOrders->count();
    }

    /**
     * @return int How many orders were late since the summary of the day before.
     */
    public function notifyDaySummary(): int
    {
        $lateOrders = $this->getLateOrdersOfLastDay();
        if ($lateOrders->isNotEmpty()) {
            $this->staffNotificationService->notifyLateOrdersSummary(lateOrders: $lateOrders);
        }

        return $lateOrders->count();
    }

    /**
     * The end of the period agreed with the customer on the day the order went out. With no period, delivery men take their orders
     * hours before they set off, so the time counts from the first order delivered after this one was taken.
     */
    public function getDueAt(?string $deliveryPeriod, Carbon $sentOutAt, ?Carbon $firstDeliveryAt = null): Carbon
    {
        $periodEnd = $this->orderDeliveryPeriodService
            ->getEndTime(deliveryPeriod: $deliveryPeriod, day: $sentOutAt->copy()->setTimezone(config('order_regions.timezone')))
            ?->setTimezone($sentOutAt->getTimezone());
        if ($periodEnd?->gt($sentOutAt)) {
            return $periodEnd;
        }

        return $firstDeliveryAt
            ? $firstDeliveryAt->copy()->addHours(config('late_delivery.hours_after_first_delivery'))
            : $sentOutAt->copy()->addHours(config('late_delivery.hours_without_any_delivery'));
    }

    /**
     * @return Collection<int, array{order_id: int, delivery_man_id: int, delivery_period: ?string, sent_out_at: Carbon}>
     */
    private function getOrdersOut(): Collection
    {
        $orders = Order::where(['order_type' => 'default_type', 'order_status' => 'out_for_delivery'])
            ->whereNotNull('delivery_man_id')
            ->get(['id', 'delivery_man_id', 'delivery_period', 'deliveryman_assigned_at', 'updated_at']);
        $sentOutTimes = OrderStatusHistory::whereIn('order_id', $orders->pluck('id'))
            ->where('status', 'out_for_delivery')
            ->orderBy('id')
            ->pluck('created_at', 'order_id');

        return $orders->toBase()->map(fn (Order $order) => [
            'order_id' => $order['id'],
            'delivery_man_id' => $order['delivery_man_id'],
            'delivery_period' => $order['delivery_period'],
            'sent_out_at' => Carbon::parse($sentOutTimes[$order['id']] ?? $order['deliveryman_assigned_at'] ?? $order['updated_at']),
        ]);
    }

    /**
     * @param Collection<int, array{delivery_man_id: int, sent_out_at: Carbon}> $ordersOut
     * @return Collection<int, Collection<int, Carbon>> Delivery man id => when he delivered, oldest first.
     */
    private function getDeliveryTimes(Collection $ordersOut): Collection
    {
        if ($ordersOut->isEmpty()) {
            return collect();
        }

        return OrderStatusHistory::join('orders', 'orders.id', '=', 'order_status_histories.order_id')
            ->whereIn('orders.delivery_man_id', $ordersOut->pluck('delivery_man_id')->unique())
            ->where('order_status_histories.status', 'delivered')
            ->where('order_status_histories.created_at', '>=', $ordersOut->min('sent_out_at'))
            ->orderBy('order_status_histories.created_at')
            ->get(['orders.delivery_man_id', 'order_status_histories.created_at'])
            ->toBase()
            ->groupBy('delivery_man_id')
            ->map(fn (Collection $deliveries) => $deliveries->map(fn (OrderStatusHistory $delivery) => Carbon::parse($delivery->created_at)));
    }

    /**
     * An order late twice in the day, after it went out again, counts once.
     *
     * @return Collection<int, LateDeliveryAlert>
     */
    private function getLateOrdersOfLastDay(): Collection
    {
        return LateDeliveryAlert::with(['order:id,order_status', 'deliveryMan:id,f_name,l_name'])
            ->where('created_at', '>', now()->subDay())
            ->latest('id')
            ->get()
            ->unique('order_id')
            ->values();
    }
}
