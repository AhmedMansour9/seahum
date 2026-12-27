<?php

namespace App\Services;

use App\Enums\DeliveryZone;
use App\Enums\OrderSource;
use App\Models\AppPromotionCustomer;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the list of customers to tell about the customer app: their last delivered order went to Cairo or Giza, they never
 * ordered from the app, have it on no phone we know of, have no open order, and their last order did not fail.
 */
class AppPromotionCustomerListService
{
    private const OPEN_STATUSES = ['pending', 'confirmed', 'processing', 'out_for_delivery'];

    private const UNSUCCESSFUL_STATUSES = ['canceled', 'failed', 'returned'];

    private const ARABIC_DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9'];

    public function __construct(private readonly DeliveryZoneService $deliveryZoneService)
    {
    }

    /**
     * Customers already handled stay with their result; the others follow their orders.
     *
     * @return int customers still waiting for the message
     */
    public function refresh(): int
    {
        $ordersByPhone = $this->getOrdersByPhone();
        $appPhones = $this->getPhonesWithTheApp();
        $handledPhones = AppPromotionCustomer::whereNotNull('status')->pluck('phone')->flip();

        $customers = $ordersByPhone
            ->reject(fn (Collection $orders, int|string $phone): bool => isset($handledPhones[$phone]) || isset($appPhones[$phone]) || !preg_match('/^1[0125]\d{8}$/', (string)$phone))
            ->filter($this->shouldBeTold(...))
            ->map($this->toCustomer(...))
            ->values();

        DB::transaction(function () use ($customers, $ordersByPhone): void {
            AppPromotionCustomer::whereNull('status')->whereNotIn('phone', $customers->pluck('phone'))->delete();
            $customers->chunk(500)->each(fn (Collection $chunk) => AppPromotionCustomer::upsert($chunk->all(), ['phone'], ['name', 'last_delivered_at', 'delivered_orders_count']));
            $this->linkAppOrders(ordersByPhone: $ordersByPhone);
        });

        return $customers->count();
    }

    /**
     * An app order belongs to the phone of its account too, which may differ from the phone of its delivery address.
     *
     * @return Collection<int|string, Collection<int, object>> orders of each phone, oldest first
     */
    private function getOrdersByPhone(): Collection
    {
        $accountPhones = User::toBase()->pluck('phone', 'id');

        return DB::table('orders')
            ->where('order_type', 'default_type')
            ->orderBy('id')
            ->get(['id', 'customer_id', 'is_guest', 'order_status', 'order_source', 'shipping_address_data', 'created_at'])
            ->each(fn (object $order) => $order->address = json_decode((string)$order->shipping_address_data))
            ->reduce(function (Collection $ordersByPhone, object $order) use ($accountPhones): Collection {
                $isAccountAppOrder = $this->isFromApp(order: $order) && !$order->is_guest;
                $phones = [$order->address?->phone ?? null, $isAccountAppOrder ? $accountPhones->get($order->customer_id) : null];
                foreach (array_unique(array_filter(array_map($this->normalizePhone(...), $phones))) as $phone) {
                    $ordersByPhone->getOrPut($phone, fn (): Collection => collect())->push($order);
                }

                return $ordersByPhone;
            }, collect());
    }

    /**
     * @return Collection<int|string, int>
     */
    private function getPhonesWithTheApp(): Collection
    {
        return User::toBase()->whereNotNull('cm_firebase_token')->whereNotIn('cm_firebase_token', ['', '@'])->pluck('phone')
            ->map($this->normalizePhone(...))->filter()->flip();
    }

    /**
     * @param Collection<int, object> $orders
     */
    private function shouldBeTold(Collection $orders): bool
    {
        $lastDelivered = $orders->last(fn (object $order): bool => $order->order_status === 'delivered');

        return $lastDelivered
            && !in_array($orders->last()->order_status, self::UNSUCCESSFUL_STATUSES, true)
            && !$orders->contains(fn (object $order): bool => $this->isFromApp(order: $order) || in_array($order->order_status, self::OPEN_STATUSES, true))
            && $this->deliveryZoneService->detect(address: $lastDelivered->address) === DeliveryZone::GreaterCairo;
    }

    /**
     * @param Collection<int, object> $orders
     * @return array{phone: string, name: ?string, last_delivered_at: string, delivered_orders_count: int}
     */
    private function toCustomer(Collection $orders, int|string $phone): array
    {
        $deliveredOrders = $orders->where('order_status', 'delivered');
        $lastDelivered = $deliveredOrders->last();

        return [
            'phone' => (string)$phone,
            'name' => mb_substr(trim((string)($lastDelivered->address->contact_person_name ?? '')), 0, 255) ?: null,
            'last_delivered_at' => $lastDelivered->created_at,
            'delivered_orders_count' => $deliveredOrders->count(),
        ];
    }

    /**
     * @param Collection<int|string, Collection<int, object>> $ordersByPhone
     */
    private function linkAppOrders(Collection $ordersByPhone): void
    {
        AppPromotionCustomer::whereNotNull('messaged_at')->each(function (AppPromotionCustomer $customer) use ($ordersByPhone): void {
            $appOrder = $ordersByPhone->get($customer->phone)?->first(fn (object $order): bool => $this->isFromApp(order: $order)
                && !in_array($order->order_status, self::UNSUCCESSFUL_STATUSES, true)
                && $customer->messaged_at->lte($order->created_at));
            $customer->update(['app_order_id' => $appOrder?->id]);
        });
    }

    private function isFromApp(object $order): bool
    {
        return $order->order_source === OrderSource::App->value;
    }

    private function normalizePhone(int|string|null $phone): string
    {
        return substr(preg_replace('/\D/', '', strtr((string)$phone, self::ARABIC_DIGITS)), -10);
    }
}
