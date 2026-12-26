<?php

namespace App\Services;

use App\Enums\DeliveryZone;
use App\Models\CartShipping;
use App\Models\ShippingAddress;
use App\Models\ShippingMethod;
use App\Models\ShippingType;
use App\Utils\CartManager;
use App\Utils\Helpers;
use App\Utils\OrderManager;
use Illuminate\Support\Collection;

/**
 * Two delivery prices: Cairo, Giza and the towns next to them, and every other governorate.
 * Each price is an admin shipping method marked with its zone, so it is edited in the shipping methods page.
 * Works only while both methods are switched on; otherwise delivery is priced as before.
 */
class DeliveryZoneService
{
    public function __construct(private readonly OrderGovernorateDetector $governorateDetector)
    {
    }

    public function isEnabled(): bool
    {
        return $this->getZoneMethods()->count() === count(DeliveryZone::cases());
    }

    /**
     * Zone of a delivery address, or null when neither its text nor its map location tells.
     */
    public function detect(object|array|null $address): ?DeliveryZone
    {
        if (empty($address)) {
            return null;
        }

        $latitude = data_get($address, 'latitude');
        $longitude = data_get($address, 'longitude');
        $hasLocation = isDeliveryLocationInEgypt(latitude: $latitude, longitude: $longitude);
        $isLocatedInGreaterCairo = $hasLocation && $this->isInsideGreaterCairo(latitude: (float)$latitude, longitude: (float)$longitude);

        $governorate = $this->governorateDetector->detect(shippingAddress: $address);
        if ($governorate !== null) {
            $isNextToCairo = $this->governorateDetector->isNextToCairo(shippingAddress: $address)
                || ($isLocatedInGreaterCairo && in_array($governorate, config('order_regions.governorates_reaching_greater_cairo'), true));

            return $isNextToCairo ? DeliveryZone::GreaterCairo : DeliveryZone::Governorates;
        }

        if ($this->governorateDetector->isGreaterCairoCity(city: data_get($address, 'city'))) {
            return DeliveryZone::GreaterCairo;
        }

        if ($hasLocation) {
            return $isLocatedInGreaterCairo ? DeliveryZone::GreaterCairo : DeliveryZone::Governorates;
        }

        return $this->governorateDetector->namesGreaterCairo(text: data_get($address, 'address')) ? DeliveryZone::GreaterCairo : null;
    }

    /**
     * The method of the customer's latest delivery address first, since the first one is chosen by default.
     *
     * @param Collection<int, ShippingMethod> $shippingMethods
     * @return Collection<int, ShippingMethod>
     */
    public function sortForCustomer(Collection $shippingMethods): Collection
    {
        if (!$this->isEnabled()) {
            return $shippingMethods;
        }

        $customerZone = $this->detect(address: $this->getLatestCustomerAddress()) ?? DeliveryZone::GreaterCairo;

        return $this->sortByZone(shippingMethods: $shippingMethods, firstZone: $customerZone);
    }

    /**
     * Shipping methods as the customer app must see them, Cairo and Giza always first. It adds up the total from these costs by itself and
     * ignores a method change while the free delivery offer is on, so a delivery the offer covers is sent as costing 0.
     *
     * @param Collection<int, ShippingMethod> $shippingMethods
     * @return Collection<int, ShippingMethod>
     */
    public function getMethodsForApp(Collection $shippingMethods): Collection
    {
        if (!$this->isEnabled()) {
            return $shippingMethods;
        }

        $checkedGroupIds = collect(CartManager::get_cart_group_ids(type: 'checked'));
        $isGreaterCairoFree = $checkedGroupIds->isNotEmpty() && $checkedGroupIds->every($this->isGreaterCairoDeliveryFree(...));

        return $this->sortByZone(shippingMethods: $shippingMethods, firstZone: DeliveryZone::GreaterCairo)->each(function (ShippingMethod $method) use ($isGreaterCairoFree) {
            if ($isGreaterCairoFree && $method->delivery_zone === DeliveryZone::GreaterCairo) {
                $method->cost = 0;
            }
        });
    }

    /**
     * Chosen shipping cost of a cart group as the customer app must see it.
     *
     * @see getMethodsForApp()
     */
    public function getChosenCostForApp(CartShipping $cartShipping): float
    {
        $isFree = $this->isEnabled()
            && $this->getZoneOfMethod(shippingMethodId: $cartShipping['shipping_method_id']) === DeliveryZone::GreaterCairo
            && $this->isGreaterCairoDeliveryFree(cartGroupId: $cartShipping['cart_group_id']);

        return $isFree ? 0 : (float)$cartShipping['shipping_cost'];
    }

    /**
     * The offer is already taken off the costs sent to the app, so it is reported to the app as off.
     *
     * @param array<string, mixed> $freeDelivery
     * @return array<string, mixed>
     *
     * @see getMethodsForApp()
     */
    public function getFreeDeliveryForApp(array $freeDelivery): array
    {
        return $this->isEnabled()
            ? [...$freeDelivery, 'status' => 0, 'percentage' => 0, 'amount_need' => 0, 'shipping_cost_saved' => 0]
            : $freeDelivery;
    }

    /**
     * The free delivery offer is for Cairo and Giza only.
     */
    public function isFreeDeliveryExcluded(int|string|null $shippingMethodId): bool
    {
        return $this->getZoneOfMethod(shippingMethodId: $shippingMethodId) === DeliveryZone::Governorates && $this->isEnabled();
    }

    public function isGreaterCairoCart(string $cartGroupId): bool
    {
        $shippingMethodId = CartShipping::where('cart_group_id', $cartGroupId)->value('shipping_method_id');

        return $this->getZoneOfMethod(shippingMethodId: $shippingMethodId) === DeliveryZone::GreaterCairo && $this->isEnabled();
    }

    public function isFreeDeliveryExcludedForCart(string $cartGroupId): bool
    {
        return $this->isFreeDeliveryExcluded(shippingMethodId: CartShipping::where('cart_group_id', $cartGroupId)->value('shipping_method_id'));
    }

    /**
     * Gives the checked cart the delivery price of the address.
     *
     * @return bool whether the price changed
     */
    public function applyAddressToCart(object|array|null $address): bool
    {
        $zone = $this->isEnabled() ? $this->detect(address: $address) : null;
        if ($zone === null) {
            return false;
        }

        $zoneMethod = $this->getZoneMethods()->firstWhere('delivery_zone', $zone);
        $mismatchedShippings = $this->getMismatchedCartShippings(zone: $zone);
        $mismatchedShippings->each(fn (CartShipping $cartShipping) => $cartShipping->update([
            'shipping_method_id' => $zoneMethod->id,
            'shipping_cost' => $zoneMethod->cost,
        ]));

        return $mismatchedShippings->isNotEmpty();
    }

    /**
     * Message for a customer whose chosen delivery price is not the one of the address, or null when the order can be placed.
     * An address that tells no zone is accepted with the customer's own choice.
     */
    public function getMismatchMessage(object|array|null $address): ?string
    {
        $zone = $this->isEnabled() ? $this->detect(address: $address) : null;
        if ($zone === null || $this->getMismatchedCartShippings(zone: $zone)->isEmpty()) {
            return null;
        }

        return translate($zone === DeliveryZone::GreaterCairo
            ? 'your_address_is_in_cairo_or_giza_please_choose_their_delivery_option'
            : 'your_address_is_outside_cairo_and_giza_please_choose_the_governorates_delivery_option');
    }

    /**
     * @param Collection<int, ShippingMethod> $shippingMethods
     * @return Collection<int, ShippingMethod>
     */
    private function sortByZone(Collection $shippingMethods, DeliveryZone $firstZone): Collection
    {
        return $shippingMethods->sortBy(fn (ShippingMethod $method) => $method->delivery_zone === $firstZone ? 0 : 1)->values();
    }

    private function isGreaterCairoDeliveryFree(string $cartGroupId): bool
    {
        $freeDelivery = OrderManager::getFreeDeliveryOrderAmountArray(cart_group_id: $cartGroupId, isForGreaterCairo: true);

        return $freeDelivery['status'] == 1 && $freeDelivery['percentage'] == 100;
    }

    /**
     * @return Collection<int, CartShipping> checked cart groups whose method belongs to the other zone
     */
    private function getMismatchedCartShippings(DeliveryZone $zone): Collection
    {
        $otherZoneMethodIds = $this->getZoneMethods()->where('delivery_zone', '!==', $zone)->pluck('id');

        return CartShipping::whereIn('cart_group_id', CartManager::get_cart_group_ids(type: 'checked'))
            ->whereIn('shipping_method_id', $otherZoneMethodIds)
            ->get();
    }

    private function getZoneOfMethod(int|string|null $shippingMethodId): ?DeliveryZone
    {
        return $shippingMethodId ? ShippingMethod::find($shippingMethodId)?->delivery_zone : null;
    }

    /**
     * @return Collection<int, ShippingMethod> at most one active method per zone; empty when shipping is not priced per order
     */
    private function getZoneMethods(): Collection
    {
        if ((ShippingType::where('seller_id', 0)->value('shipping_type') ?? 'order_wise') !== 'order_wise') {
            return collect();
        }

        return ShippingMethod::where(['creator_type' => 'admin', 'status' => 1])
            ->whereNotNull('delivery_zone')
            ->orderBy('id')
            ->get()
            ->unique('delivery_zone')
            ->values();
    }

    public function getGreaterCairoPrice(): float
    {
        return (float)$this->getZoneMethods()->firstWhere('delivery_zone', DeliveryZone::GreaterCairo)?->cost;
    }

    private function getLatestCustomerAddress(): ?ShippingAddress
    {
        $customer = Helpers::getCustomerInformation(request());
        $isGuest = $customer == 'offline';

        return ShippingAddress::where([
            'customer_id' => $isGuest ? (session('guest_id') ?? request('guest_id') ?? 0) : $customer['id'],
            'is_guest' => $isGuest ? 1 : 0,
        ])->latest('id')->first();
    }

    /**
     * Ray casting over the outline in config/order_regions.php.
     */
    private function isInsideGreaterCairo(float $latitude, float $longitude): bool
    {
        $outline = config('order_regions.greater_cairo_outline');
        $isInside = false;
        $previousPoint = end($outline);
        foreach ($outline as $point) {
            [$pointLatitude, $pointLongitude] = $point;
            [$previousLatitude, $previousLongitude] = $previousPoint;
            if (($pointLatitude > $latitude) !== ($previousLatitude > $latitude)
                && $longitude < ($previousLongitude - $pointLongitude) * ($latitude - $pointLatitude) / ($previousLatitude - $pointLatitude) + $pointLongitude) {
                $isInside = !$isInside;
            }
            $previousPoint = $point;
        }

        return $isInside;
    }
}
