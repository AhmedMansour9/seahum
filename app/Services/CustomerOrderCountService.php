<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Collection;

/**
 * How many times the customer of an order has bought from the store, whatever the source: the orders share
 * the same account or the same phone number.
 */
class CustomerOrderCountService
{
    /** Pending orders may be repeats sent by mistake; the others were never bought. */
    private const NOT_COUNTED_STATUSES = ['pending', 'canceled', 'failed', 'returned'];

    public function __construct(private readonly EasyOrdersCustomerLinkService $easyOrdersCustomerLinkService)
    {
    }

    /**
     * The order itself always counts, so 1 is a new customer.
     *
     * @param Collection<int, Order> $orders
     * @return array<int, int> order id => number of orders
     */
    public function getCounts(Collection $orders): array
    {
        $keysByOrder = $orders->mapWithKeys(fn (Order $order): array => [
            $order['id'] => $this->getCustomerKeys(isGuest: $order['is_guest'], customerId: $order['customer_id'], phone: $this->getPhone(order: $order)),
        ]);
        $orderIdsByKey = $this->getCountedOrderIdsByKey(orders: $orders);

        return $keysByOrder->map(fn (array $keys, int $orderId): int => collect($keys)
            ->flatMap(fn (string $key): array => $orderIdsByKey[$key] ?? [])
            ->push($orderId)
            ->unique()
            ->count())->all();
    }

    /**
     * One query for the whole page of orders.
     *
     * @param Collection<int, Order> $orders
     * @return array<string, array<int, int>> customer key => ids of the orders bought
     */
    private function getCountedOrderIdsByKey(Collection $orders): array
    {
        $phones = $orders->flatMap(fn (Order $order): array => $this->easyOrdersCustomerLinkService->getPhoneVariants(phone: $this->getPhone(order: $order)))->uniqueStrict()->values();
        $customerIds = $orders->filter(fn (Order $order): bool => !$order['is_guest'] && $order['customer_id'])->pluck('customer_id')->unique()->values();
        if ($phones->isEmpty() && $customerIds->isEmpty()) {
            return [];
        }

        $orderIdsByKey = [];
        Order::where('order_type', 'default_type')
            ->whereNotIn('order_status', self::NOT_COUNTED_STATUSES)
            ->where(fn ($query) => $query->whereIn('shipping_address_data->phone', $phones)
                ->orWhere(fn ($query) => $query->where('is_guest', 0)->whereIn('customer_id', $customerIds)))
            ->toBase()
            ->get(['id', 'is_guest', 'customer_id', 'shipping_address_data->phone as phone'])
            ->each(function (object $order) use (&$orderIdsByKey): void {
                foreach ($this->getCustomerKeys(isGuest: $order->is_guest, customerId: $order->customer_id, phone: $order->phone) as $key) {
                    $orderIdsByKey[$key][] = (int)$order->id;
                }
            });

        return $orderIdsByKey;
    }

    /**
     * @return array<int, string>
     */
    private function getCustomerKeys(mixed $isGuest, int|string|null $customerId, ?string $phone): array
    {
        $phoneVariants = $this->easyOrdersCustomerLinkService->getPhoneVariants(phone: $phone);

        return array_values(array_filter([
            !$isGuest && $customerId ? 'customer:' . $customerId : null,
            $phoneVariants ? 'phone:' . $phoneVariants[0] : null,
        ]));
    }

    private function getPhone(Order $order): ?string
    {
        $shippingAddress = $order['shipping_address_data'];
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }

        return $shippingAddress?->phone ?? $order->customer?->phone;
    }
}
