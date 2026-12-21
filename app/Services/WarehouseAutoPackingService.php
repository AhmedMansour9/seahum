<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves confirmed orders to packaging (processing) once their branch has everything they need.
 */
class WarehouseAutoPackingService
{
    public function __construct(
        private readonly WarehouseOrderService    $warehouseOrderService,
        private readonly OrderStatusUpdateService $orderStatusUpdateService,
        private readonly EasyOrdersWebhookService $easyOrdersWebhookService,
    )
    {
    }

    public function isEnabled(): bool
    {
        return (bool)config('warehouse.auto_packing');
    }

    /**
     * Returns how many orders were moved; one order failing is logged and does not keep the others from moving.
     */
    public function packConfirmedOrdersInStock(): int
    {
        $movedCount = 0;

        foreach ($this->warehouseOrderService->getConfirmedOrderIdsInStock() as $orderId) {
            $order = Order::find($orderId);
            if ($order?->order_status !== 'confirmed') {
                continue;
            }
            try {
                if ($this->moveToPackaging(order: $order)) {
                    $movedCount++;
                    continue;
                }
                Log::warning('Order in stock was not moved to packaging', ['order_id' => $orderId]);
            } catch (Throwable $exception) {
                Log::warning('Moving an order in stock to packaging failed', ['order_id' => $orderId, 'error' => $exception->getMessage()]);
            }
        }

        return $movedCount;
    }

    private function moveToPackaging(Order $order): bool
    {
        if ($order['order_source'] === OrderSource::EasyOrders) {
            return $this->easyOrdersWebhookService->updateAdminOrderStatus(orderId: $order['id'], status: 'processing', adminId: 0) !== null;
        }

        return $this->orderStatusUpdateService->updateStatus(orderId: $order['id'], status: 'processing')['status'] === 1;
    }
}
