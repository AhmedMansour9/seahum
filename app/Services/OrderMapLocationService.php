<?php

namespace App\Services;

use App\Enums\MapLinkStatus;
use App\Models\MapLinkLocation;
use App\Models\Order;
use Illuminate\Support\Collection;
use Illuminate\Support\Sleep;

/**
 * Where an order is delivered on the map: the point saved with the address, or else the one its location link opens.
 * Links are looked up ahead of time by the scheduler, never while a screen waits, except a link staff just gave an order.
 */
class OrderMapLocationService
{
    public const READY = 'ready';
    public const PENDING = 'pending';
    public const MISSING = 'missing';

    private const MAX_ATTEMPTS = 5;
    private const MINUTES_BEFORE_RETRY = 10;
    private const CONFLICT_METERS = 1000;

    public function __construct(private readonly MapLinkResolver $mapLinkResolver)
    {
    }

    /**
     * @param Collection<int, Order> $orders
     * @return array<int, array{status: string, latitude: float|null, longitude: float|null, has_conflict: bool}> by order id
     */
    public function getLocations(Collection $orders): array
    {
        $links = $orders->mapWithKeys(fn (Order $order): array => [$order['id'] => $this->getLink(order: $order)])->filter();
        $linkLocations = $this->getLinkLocations(links: $links);

        return $orders->mapWithKeys(function (Order $order) use ($links, $linkLocations): array {
            $link = $links->get($order['id']);

            return [$order['id'] => $this->getLocation(
                address: $this->getAddress(order: $order),
                hasLink: $link !== null,
                linkLocation: $link !== null ? $linkLocations->get(MapLinkLocation::hashLink($link)) : null,
            )];
        })->all();
    }

    /**
     * Looks up the links of open orders that were not looked up yet, newest orders first.
     *
     * @return int how many links gave a location
     */
    public function resolveOpenOrderLinks(int $limit, int $pauseMilliseconds = 0): int
    {
        $links = Order::query()
            ->where('order_type', 'default_type')
            ->whereIn('order_status', Order::OPEN_ORDER_STATUSES)
            ->where('shipping_address_data', 'like', '%location_link%')
            ->orderByDesc('id')
            ->get(['id', 'shipping_address_data'])
            ->map(fn (Order $order): ?string => $this->getLink(order: $order))
            ->filter()
            ->unique();
        $linkLocations = $this->getLinkLocations(links: $links);

        return $links
            ->filter(fn (string $link): bool => $this->needsLookup(linkLocation: $linkLocations->get(MapLinkLocation::hashLink($link))))
            ->take($limit)
            ->values()
            ->filter(function (string $link, int $index) use ($pauseMilliseconds): bool {
                if ($index > 0 && $pauseMilliseconds > 0) {
                    Sleep::for($pauseMilliseconds)->milliseconds();
                }

                return $this->lookUp(link: $link)->status === MapLinkStatus::Found;
            })
            ->count();
    }

    /**
     * Gives the order the link in place of its old location. A link that opens no location is refused;
     * one that could not be looked up now is kept for the scheduler.
     *
     * @return bool false when the link opens no location
     */
    public function saveLink(Order $order, string $link): bool
    {
        if ($this->lookUp(link: $link)->status === MapLinkStatus::NoLocation) {
            return false;
        }

        $order->update(['shipping_address_data' => [
            ...json_decode(json_encode($this->getAddress(order: $order->loadMissing('shippingAddress'))), true) ?? [],
            'location_link' => $link,
            'latitude' => null,
            'longitude' => null,
        ]]);

        return true;
    }

    private function lookUp(string $link): MapLinkLocation
    {
        $linkLocation = MapLinkLocation::firstOrNew(['link_hash' => MapLinkLocation::hashLink($link)]);
        $linkLocation->fill([
            ...$this->mapLinkResolver->resolve(link: $link),
            'attempts' => $linkLocation->attempts + 1,
            'checked_at' => now(),
        ])->save();

        return $linkLocation;
    }

    private function needsLookup(?MapLinkLocation $linkLocation): bool
    {
        return $linkLocation === null
            || ($this->willBeRetried(linkLocation: $linkLocation)
                && $linkLocation->checked_at->lte(now()->subMinutes(self::MINUTES_BEFORE_RETRY * $linkLocation->attempts)));
    }

    private function willBeRetried(MapLinkLocation $linkLocation): bool
    {
        return $linkLocation->status === MapLinkStatus::Failed && $linkLocation->attempts < self::MAX_ATTEMPTS;
    }

    /**
     * @return array{status: string, latitude: float|null, longitude: float|null, has_conflict: bool}
     */
    private function getLocation(object|null $address, bool $hasLink, ?MapLinkLocation $linkLocation): array
    {
        $linkPoint = $linkLocation?->status === MapLinkStatus::Found ? [$linkLocation->latitude, $linkLocation->longitude] : null;
        $latitude = $address?->latitude ?? null;
        $longitude = $address?->longitude ?? null;
        $savedPoint = isDeliveryLocationInEgypt(latitude: $latitude, longitude: $longitude) ? [(float)$latitude, (float)$longitude] : null;
        $point = $savedPoint ?? $linkPoint;

        return [
            'status' => match (true) {
                $point !== null => self::READY,
                $hasLink && ($linkLocation === null || $this->willBeRetried(linkLocation: $linkLocation)) => self::PENDING,
                default => self::MISSING,
            },
            'latitude' => $point[0] ?? null,
            'longitude' => $point[1] ?? null,
            'has_conflict' => $savedPoint && $linkPoint && DeliveryRoutePlanner::getDistanceInMeters(from: $savedPoint, to: $linkPoint) > self::CONFLICT_METERS,
        ];
    }

    /**
     * @param Collection<int, string> $links
     * @return Collection<string, MapLinkLocation> by link hash
     */
    private function getLinkLocations(Collection $links): Collection
    {
        return $links->isEmpty()
            ? collect()
            : MapLinkLocation::whereIn('link_hash', $links->map(MapLinkLocation::hashLink(...))->unique()->values())->get()->keyBy('link_hash');
    }

    private function getLink(Order $order): ?string
    {
        $link = trim((string)($this->getAddress(order: $order)?->location_link ?? ''));

        return $link !== '' ? $link : null;
    }

    private function getAddress(Order $order): ?object
    {
        $address = $order['shipping_address_data'];
        if (is_string($address)) {
            $address = json_decode($address);
        }

        return $address ? (object)$address : ($order->relationLoaded('shippingAddress') ? $order->shippingAddress : null);
    }
}
