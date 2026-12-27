<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use App\Models\OrderActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class ScheduledOrderStatusService
{
    private const ABANDONED_AFTER_DAYS = 14;

    public function __construct(
        private readonly OrderStatusUpdateService $orderStatusUpdateService,
        private readonly EasyOrdersWebhookService $easyOrdersWebhookService,
        private readonly OrderFollowUpService $orderFollowUpService,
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
                if ($this->changeStatus(order: $order, status: 'confirmed')) {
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

    /**
     * Open orders nobody did anything with for two weeks: no change, no call or message logged, and no delivery day since;
     * and orders whose customer never answered the calls and the last message.
     * Paid orders are left for staff, because the customer's money is with us.
     *
     * @return Collection<int, Order>
     */
    public function getAbandonedOrders(): Collection
    {
        $abandonedSince = now()->subDays(self::ABANDONED_AFTER_DAYS);

        return Order::where('order_type', 'default_type')
            ->whereIn('order_status', Order::OPEN_ORDER_STATUSES)
            ->where('payment_status', '!=', 'paid')
            ->where('created_at', '<', $abandonedSince)
            ->where(fn (Builder $query) => $query->whereNull('updated_at')->orWhere('updated_at', '<', $abandonedSince))
            ->where(fn (Builder $query) => $query->whereNull('scheduled_for')->orWhereDate('scheduled_for', '<', $abandonedSince->toDateString()))
            ->whereNotIn('id', OrderActivityLog::where('created_at', '>=', $abandonedSince)->select('order_id'))
            ->get()
            ->merge($this->orderFollowUpService->getUnreachableOrders());
    }

    /**
     * Moves every order returned by getAbandonedOrders() to failed to deliver, without telling the customer, and returns how many were moved.
     */
    public function failAbandonedOrders(): int
    {
        $movedCount = 0;

        foreach ($this->getAbandonedOrders() as $order) {
            try {
                if ($this->changeStatus(order: $order, status: 'failed', notifyCustomer: false)) {
                    $movedCount++;
                    continue;
                }
                Log::warning('Abandoned order was not moved to failed', ['order_id' => $order['id']]);
            } catch (Throwable $exception) {
                Log::warning('Moving an abandoned order to failed broke', ['order_id' => $order['id'], 'error' => $exception->getMessage()]);
            }
        }

        return $movedCount;
    }

    private function changeStatus(Order $order, string $status, bool $notifyCustomer = true): bool
    {
        if ($order['order_source'] === OrderSource::EasyOrders) {
            return $this->easyOrdersWebhookService->updateAdminOrderStatus(orderId: $order['id'], status: $status, adminId: 0, notifyCustomer: $notifyCustomer) !== null;
        }

        return $this->orderStatusUpdateService->updateStatus(orderId: $order['id'], status: $status, notifyCustomer: $notifyCustomer)['status'] === 1;
    }
}
