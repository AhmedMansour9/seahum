<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;

/**
 * Order status changes made from the delivery app, by staff or by the order's own delivery man:
 * EasyOrders orders and store orders each follow their own status flow.
 */
class DeliveryAppOrderStatusService
{
    public function __construct(
        private readonly OrderStatusUpdateService $orderStatusUpdateService,
        private readonly EasyOrdersWebhookService $easyOrdersWebhookService,
        private readonly WarehouseOrderService    $warehouseOrderService,
        private readonly DeliveryAppStaffService  $deliveryAppStaffService,
    )
    {
    }

    /**
     * @return array{status: int, message: string}
     */
    public function changeStatus(Order $order, string $status, int $deliveryManId, ?string $cancelReason = null, bool $notifyCustomer = true, string $userType = 'delivery_man'): array
    {
        if ($order['order_source'] === OrderSource::EasyOrders) {
            $dispatchBlockingMessage = $this->warehouseOrderService->getDispatchBlockingMessage(order: $order, newStatus: $status);
            if ($dispatchBlockingMessage) {
                return ['status' => 0, 'message' => $dispatchBlockingMessage];
            }

            $this->easyOrdersWebhookService->updateAdminOrderStatus(
                orderId: $order['id'],
                status: $status,
                adminId: $deliveryManId,
                userType: $userType,
                notifyCustomer: $notifyCustomer,
            );
            $result = ['status' => 1, 'message' => translate('status_change_successfully')];
        } elseif ($order['order_status'] === $status) {
            $result = ['status' => 1, 'message' => translate('status_change_successfully')];
        } else {
            $result = $this->orderStatusUpdateService->updateStatus(
                orderId: $order['id'],
                status: $status,
                userId: $deliveryManId,
                userType: $userType,
                notifyCustomer: $notifyCustomer,
            );
        }

        if ($result['status'] && $status === 'canceled' && filled($cancelReason)) {
            $this->deliveryAppStaffService->setCancelReason(orderId: $order['id'], reason: $cancelReason);
        }

        return $result;
    }
}
