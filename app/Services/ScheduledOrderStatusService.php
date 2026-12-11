<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScheduledOrderStatusService
{
    public function __construct(
        private readonly OrderStatusUpdateService $orderStatusUpdateService,
        private readonly EasyOrdersWebhookService $easyOrdersWebhookService,
    ) {
    }

    /**
     * Open orders postponed to today, except those already confirmed; run at the start of the Cairo day.
     *
     * @return Collection<int, Order>
     */
    public function getOrdersToStartToday(): Collection
    {
        return Order::postponedToToday()
            ->where('order_type', 'default_type')
            ->where('order_status', '!=', 'confirmed')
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
