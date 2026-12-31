<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Models\Order;

/**
 * What a delivery man may do with an order assigned to him: postpone it, cancel it or write a note on it.
 */
class DeliveryManOrderActionService
{
    private const FINISHED_ORDER_STATUSES = ['delivered', 'canceled', 'returned', 'failed'];

    public function __construct(
        private readonly DeliveryAppOrderStatusService $deliveryAppOrderStatusService,
        private readonly DeliveryAppStaffService       $deliveryAppStaffService,
        private readonly OrderContactService           $orderContactService,
    )
    {
    }

    /**
     * Staff accounts are not limited; they postpone and cancel from their own screens.
     */
    public function isAllowed(string $action, DeliveryMan $account): bool
    {
        return $account->app_role !== DeliveryManAppRole::DeliveryMan || in_array($action, config('order_contact.delivery_man.actions'), true);
    }

    public function findAssignedOrder(int $orderId, int $deliveryManId): ?Order
    {
        return Order::where(['id' => $orderId, 'delivery_man_id' => $deliveryManId, 'order_type' => 'default_type'])->first();
    }

    public function isFinished(Order $order): bool
    {
        return in_array($order['order_status'], self::FINISHED_ORDER_STATUSES, true);
    }

    /**
     * An order already on its way goes back to confirmed, so the warehouse waits for its goods to come back;
     * it stays with the same delivery man and is not reported to the customer as a new confirmation.
     *
     * @return array{status: int, message: string}
     */
    public function postpone(Order $order, string $scheduledFor, string $reason): array
    {
        // Read first: changing the status leaves the app in another language.
        $message = translate('order_postponed');
        if ($order['order_status'] === 'out_for_delivery') {
            $result = $this->deliveryAppOrderStatusService->changeStatus(
                order: $order,
                status: 'confirmed',
                deliveryManId: $order['delivery_man_id'],
                notifyCustomer: false,
            );
            if (!$result['status']) {
                return $result;
            }
        }

        Order::where('id', $order['id'])->update(['scheduled_for' => $scheduledFor, 'is_pause' => 0]);
        $this->orderContactService->record(orderId: $order['id'], result: 'postponed', note: $reason);

        return ['status' => 1, 'message' => $message];
    }

    /**
     * @return array{status: int, message: string}
     */
    public function cancel(Order $order, string $reason, ?string $details): array
    {
        $message = translate('order_canceled');
        $result = $this->deliveryAppOrderStatusService->changeStatus(
            order: $order,
            status: 'canceled',
            deliveryManId: $order['delivery_man_id'],
            cancelReason: $reason,
        );
        if (!$result['status']) {
            return $result;
        }

        $this->orderContactService->record(orderId: $order['id'], result: 'cancel_requested', note: $details);

        return ['status' => 1, 'message' => $message];
    }
}
