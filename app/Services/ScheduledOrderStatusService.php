<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScheduledOrderStatusService
{
    /**
     * Open statuses a postponed order may be left in; on its date it is brought back to confirmed.
     */
    private const STATUSES_TO_CONFIRM = ['pending', 'processing', 'out_for_delivery'];

    public function __construct(
        private readonly OrderStatusUpdateService $orderStatusUpdateService,
        private readonly EasyOrdersWebhookService $easyOrdersWebhookService,
    ) {
    }

    /**
     * Orders postponed to today that are still open and not confirmed yet; run at the start of the Cairo day.
     *
     * @return Collection<int, Order>
     */
    public function getOrdersToStartToday(): Collection
    {
        return Order::where('order_type', 'default_type')
            ->whereDate('scheduled_for', now(config('order_regions.timezone'))->toDateString())
            ->whereIn('order_status', self::STATUSES_TO_CONFIRM)
            ->get();
    }

    /**
     * Moves every order returned by getOrdersToStartToday() to confirmed and returns how many were moved.
     * One order failing is logged and does not keep the others from being confirmed.
     */
    public function startOrdersDueToday(): int
    {
        $movedCount = 0;

        foreach ($this->getOrdersToStartToday() as $order) {
            try {
                if ($this->confirmOrder(order: $order)) {
                    $movedCount++;
                    continue;
                }
                Log::warning('Postponed order was not confirmed', ['order_id' => $order['id']]);
            } catch (Throwable $exception) {
                Log::warning('Postponed order confirmation failed', ['order_id' => $order['id'], 'error' => $exception->getMessage()]);
            }
        }

        return $movedCount;
    }

    private function confirmOrder(Order $order): bool
    {
        if ($order['order_source'] === OrderSource::EasyOrders) {
            return $this->easyOrdersWebhookService->updateAdminOrderStatus(orderId: $order['id'], status: 'confirmed', adminId: 0) !== null;
        }

        return $this->orderStatusUpdateService->updateStatus(orderId: $order['id'], status: 'confirmed')['status'] === 1;
    }
}
