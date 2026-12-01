<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Models\Order;
use App\Models\OrderFreeGift;
use Illuminate\Http\Request;
use Throwable;

/**
 * Packs a free gift with a customer's first order placed on the website from a phone, guests included.
 */
class MobileFirstOrderGiftService
{
    public const SOURCE = 'mobile_first_order';

    /** Orders that never went out do not use up the first-order gift. */
    private const NOT_COUNTED_STATUSES = ['canceled', 'failed'];

    public function __construct(private readonly EasyOrdersCustomerLinkService $easyOrdersCustomerLinkService)
    {
    }

    public function isEnabled(): bool
    {
        return (bool)config('mobile_first_order_gift.enabled') && filled($this->getGiftName());
    }

    public function getGiftName(): string
    {
        return (string)config('mobile_first_order_gift.gift_name');
    }

    public function isPhoneVisitor(Request $request): bool
    {
        return (bool)preg_match('/Android|iPhone|iPod|Mobile|Opera Mini|IEMobile/i', (string)$request->userAgent());
    }

    /**
     * @param array<int, int|string> $orderIds orders just placed together (one per vendor)
     */
    public function attachToFirstPhoneOrder(array $orderIds, Request $request): ?OrderFreeGift
    {
        if (!$this->isEnabled() || empty($orderIds) || !$this->isPhoneVisitor(request: $request)) {
            return null;
        }

        try {
            $order = Order::with('customer')->whereIn('id', $orderIds)->orderBy('id')->first();
            if (!$order || $order['order_source'] !== OrderSource::Website || $this->hasEarlierOrder(order: $order)) {
                return null;
            }

            return OrderFreeGift::firstOrCreate(
                ['order_id' => $order['id'], 'source' => self::SOURCE],
                ['name' => $this->getGiftName()],
            );
        } catch (Throwable $exception) {
            // The order is already placed; a missing gift row must not fail checkout.
            report($exception);

            return null;
        }
    }

    /**
     * A logged-in customer who already ordered sees no gift offer.
     */
    public function hasCustomerOrdered(int $customerId): bool
    {
        return $this->countedOrders()->where('customer_id', $customerId)->exists();
    }

    private function hasEarlierOrder(Order $order): bool
    {
        $earlierOrders = $this->countedOrders()->where('id', '<', $order['id']);

        if (!$order['is_guest'] && $order['customer_id'] && (clone $earlierOrders)->where('customer_id', $order['customer_id'])->exists()) {
            return true;
        }

        $phoneVariants = $this->easyOrdersCustomerLinkService->getPhoneVariants(phone: getOrderCustomerPhone(order: $order));
        if (empty($phoneVariants)) {
            return false;
        }

        $customerIdWithThisPhone = $this->easyOrdersCustomerLinkService->findCustomerIdByPhone(phone: $phoneVariants[1]);

        return (clone $earlierOrders)
            ->where(function ($query) use ($phoneVariants, $customerIdWithThisPhone) {
                $query->whereIn('shipping_address_data->phone', $phoneVariants)
                    ->when($customerIdWithThisPhone, fn ($query) => $query->orWhere('customer_id', $customerIdWithThisPhone));
            })
            ->exists();
    }

    private function countedOrders()
    {
        return Order::where('order_type', 'default_type')->whereNotIn('order_status', self::NOT_COUNTED_STATUSES);
    }
}
