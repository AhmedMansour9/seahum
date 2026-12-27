<?php

namespace App\Services;

use App\Enums\DeliveryZone;
use App\Enums\OrderSource;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Utils\OrderManager;
use Carbon\CarbonImmutable;

/**
 * Free delivery for orders placed from the customer app between two dates, whatever their amount.
 * Cairo and Giza only, so it works while the two delivery prices are switched on. The website keeps its own offer.
 */
class AppFreeDeliveryOfferService
{
    public const SETTING = 'app_free_delivery_offer';

    public function __construct(private readonly DeliveryZoneService $deliveryZoneService)
    {
    }

    /**
     * @return array{status: int, start_date: ?string, end_date: ?string}
     */
    public function getSettings(): array
    {
        $settings = getWebConfig(name: self::SETTING);

        return [
            'status' => (int)($settings['status'] ?? 0),
            'start_date' => $settings['start_date'] ?? null,
            'end_date' => $settings['end_date'] ?? null,
        ];
    }

    /**
     * Whether the offer runs now; both dates are included.
     */
    public function isRunning(): bool
    {
        $settings = $this->getSettings();

        return $settings['status'] === 1 && $settings['start_date'] && $settings['end_date']
            && now()->between(
                CarbonImmutable::parse($settings['start_date'])->startOfDay(),
                CarbonImmutable::parse($settings['end_date'])->endOfDay(),
            );
    }

    /**
     * Whether the offer pays the delivery of a cart of the current request.
     *
     * @param bool $isForGreaterCairo as if the Cairo and Giza delivery were chosen
     */
    public function coversCart(string $cartGroupId, bool $isForGreaterCairo = false): bool
    {
        return OrderManager::getCustomerOrderSource() === OrderSource::App
            && $this->isRunning()
            && ($isForGreaterCairo ? $this->deliveryZoneService->isEnabled() : $this->deliveryZoneService->isGreaterCairoCart(cartGroupId: $cartGroupId));
    }

    /**
     * What a customer who did not order from the app would save on the delivery of their next order by using it; 0 when the offer is not for them.
     */
    public function getSavingToPromote(Order $order): float
    {
        if ($order['order_source'] === OrderSource::App || !$this->isRunning() || !$this->deliveryZoneService->isEnabled()) {
            return 0;
        }
        $shippingAddress = $order['shipping_address_data'];
        $zone = $this->deliveryZoneService->detect(address: is_string($shippingAddress) ? json_decode($shippingAddress) : $shippingAddress);

        return $zone === DeliveryZone::GreaterCairo ? $this->deliveryZoneService->getGreaterCairoPrice() : 0;
    }

    /**
     * An order that got this offer keeps it when staff edit it, even after the offer ends. It is recognized by
     * having free delivery with an amount the regular offer does not reach.
     */
    public function coversPlacedOrder(Order $order): bool
    {
        if ($order['order_source'] !== OrderSource::App || !$order['is_shipping_free']
            || $this->deliveryZoneService->isFreeDeliveryExcluded(shippingMethodId: $order['shipping_method_id'])) {
            return false;
        }
        $regularOfferAmount = getWebConfig(name: 'free_delivery_status') ? (float)getWebConfig(name: 'free_delivery_over_amount') : 0;
        $productsAmount = OrderDetail::where('order_id', $order['id'])->get()->sum(fn (OrderDetail $detail) => $detail['price'] * $detail['qty'] - $detail['discount']);

        return $regularOfferAmount <= 0 || $productsAmount < $regularOfferAmount;
    }
}
