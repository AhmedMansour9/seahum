<?php

namespace App\Services;

use App\Models\Order;

/**
 * The time of day agreed with the customer for the delivery, picked when the order is confirmed or packed and changeable later.
 */
class OrderDeliveryPeriodService
{
    /** Staff pick a ready choice or a specific hour, sent as "الساعة 3:30 م". */
    public const VALIDATION_RULE = 'nullable|string|max:50';

    private const STATUSES_ASKING_FOR_PERIOD = ['confirmed', 'processing'];

    /**
     * @return array<int, array{label: string, icon: string}>
     */
    public function getChoices(): array
    {
        return collect(config('order_contact.delivery_periods'))
            ->map(fn (string $icon, string $label): array => ['label' => $label, 'icon' => $icon])
            ->values()
            ->all();
    }

    public function update(string|int $orderId, ?string $deliveryPeriod): void
    {
        Order::where('id', $orderId)->update(['delivery_period' => filled($deliveryPeriod) ? trim($deliveryPeriod) : null]);
    }

    /**
     * Confirming or packing without picking a period keeps the one the order already has.
     */
    public function saveOnStatusChange(string|int $orderId, string $status, ?string $deliveryPeriod): void
    {
        if (in_array($status, self::STATUSES_ASKING_FOR_PERIOD, true) && filled($deliveryPeriod)) {
            $this->update(orderId: $orderId, deliveryPeriod: $deliveryPeriod);
        }
    }
}
