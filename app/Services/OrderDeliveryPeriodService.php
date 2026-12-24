<?php

namespace App\Services;

use App\Models\Order;

/**
 * The time of day agreed with the customer for the delivery, picked when the order is confirmed and changeable later.
 */
class OrderDeliveryPeriodService
{
    /** Staff pick a ready choice or a specific hour, sent as "الساعة 3:30 م". */
    public const VALIDATION_RULE = 'nullable|string|max:50';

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
     * Confirming without picking a period keeps the one the order already has.
     */
    public function saveOnConfirmation(string|int $orderId, string $status, ?string $deliveryPeriod): void
    {
        if ($status === 'confirmed' && filled($deliveryPeriod)) {
            $this->update(orderId: $orderId, deliveryPeriod: $deliveryPeriod);
        }
    }
}
