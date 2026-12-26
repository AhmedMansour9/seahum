<?php

namespace App\Services;

use App\Contracts\Repositories\OrderRepositoryInterface;
use App\Events\OrderStatusEvent;
use App\Models\Order;
use App\Models\OrderActivityLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class DeliveryManAssignmentService
{
    private const NOT_SENT_OUT_STATUSES = ['pending', 'confirmed', 'processing'];
    private const HOURS_OUT_WITHOUT_DELIVERY_MAN = 1;

    public function __construct(
        private readonly OrderRepositoryInterface      $orderRepo,
        private readonly DeliveryAppOrderStatusService $deliveryAppOrderStatusService,
    )
    {
    }

    public function unassignDeliveryMan(string|int $orderId): void
    {
        $this->orderRepo->update(id: $orderId, data: [
            'delivery_man_id' => null,
            'delivery_type' => null,
            'deliveryman_assigned_at' => null,
            'manual_rank' => null,
        ]);
    }

    /**
     * Assign a delivery man chosen by an admin to an order, notify the delivery man (and the vendor for vendor orders)
     * and send the order out for delivery.
     */
    public function assignDeliveryMan(string|int $orderId, string|int $deliveryManId, int $assignedById = 0, string $assignedByType = 'admin'): Order
    {
        $order = $this->orderRepo->getFirstWhere(params: ['id' => $orderId]);
        $data = [
            'delivery_man_id' => $deliveryManId,
            'delivery_type' => 'self_delivery',
            'delivery_service_name' => null,
            'third_party_delivery_tracking_id' => null,
        ];

        if ($order['delivery_man_id'] != $deliveryManId) {
            $data['deliveryman_assigned_at'] = Carbon::now();
            $data['manual_rank'] = null;
        }

        $this->orderRepo->update(id: $orderId, data: $data);

        $order = $this->orderRepo->getFirstWhere(params: ['id' => $orderId], relations: ['seller.shop', 'deliveryMan']);

        event(new OrderStatusEvent(key: 'new_order_assigned_message', type: 'delivery_man', order: $order));

        if ($order['seller_is'] == 'seller') {
            event(new OrderStatusEvent(key: 'delivery_man_assign_by_admin_message', type: 'seller', order: $order));
        }

        $this->sendOutForDelivery(order: $order, assignedById: $assignedById, assignedByType: $assignedByType);

        return $order;
    }

    /**
     * An order out for delivery that nobody took for an hour goes back to packing; the customer is not told.
     *
     * @return int How many orders went back.
     */
    public function returnOrdersWithoutDeliveryManToPacking(): int
    {
        return Order::where(['order_type' => 'default_type', 'order_status' => 'out_for_delivery'])
            ->whereNull('delivery_man_id')
            ->where(fn (Builder $query) => $query->whereNull('delivery_type')->orWhere('delivery_type', '!=', 'third_party_delivery'))
            ->get()
            ->filter(fn (Order $order) => $this->getWithoutDeliveryManSince(order: $order)->lte(now()->subHours(self::HOURS_OUT_WITHOUT_DELIVERY_MAN)))
            ->filter(fn (Order $order) => (bool)$this->deliveryAppOrderStatusService->changeStatus(
                order: $order,
                status: 'processing',
                deliveryManId: 0,
                notifyCustomer: false,
                userType: 'admin',
            )['status'])
            ->count();
    }

    /**
     * An order postponed to a later day waits for its day, and a finished order keeps its status.
     */
    private function sendOutForDelivery(Order $order, int $assignedById, string $assignedByType): void
    {
        $isPostponed = $order['scheduled_for']?->format('Y-m-d') > now(config('order_regions.timezone'))->toDateString();
        if ($isPostponed || !in_array($order['order_status'], self::NOT_SENT_OUT_STATUSES, true)) {
            return;
        }

        $this->deliveryAppOrderStatusService->changeStatus(
            order: $order,
            status: 'out_for_delivery',
            deliveryManId: $assignedById,
            userType: $assignedByType,
        );
    }

    /**
     * When the order went out or lost its delivery man, whichever is later.
     */
    private function getWithoutDeliveryManSince(Order $order): Carbon
    {
        $lastChange = OrderActivityLog::where('order_id', $order['id'])
            ->where(fn (Builder $query) => $query
                ->where(['field' => 'order_status', 'new_value' => 'out_for_delivery'])
                ->orWhere(fn (Builder $query) => $query->where('field', 'delivery_man_id')->whereNull('new_value')))
            ->latest('id')
            ->first();

        return $lastChange?->created_at ?? $order['updated_at'];
    }
}
