<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * The time of day agreed with the customer for the delivery, picked when the order is confirmed or packed and changeable later.
 */
class OrderDeliveryPeriodService
{
    /** Staff pick a ready choice or a specific hour, sent as "الساعة 3:30 م". */
    public const VALIDATION_RULE = 'nullable|string|max:50';

    private const HOUR_PATTERN = '/(\d{1,2})(?::(\d{2}))?\s*([صم](?!\p{L}))?/u';
    private const MORNING_MARK = 'ص';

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
     * When the period ends on the given day, null when it names no hour. An hour with no morning mark is an afternoon or evening one,
     * "10 to 11 am" starts in the morning too, "after 8" lasts until midnight, and so does "8 to 12".
     */
    public function getEndTime(?string $deliveryPeriod, Carbon $day): ?Carbon
    {
        if (!preg_match_all(self::HOUR_PATTERN, (string)$deliveryPeriod, $hours, PREG_SET_ORDER)) {
            return null;
        }
        if (str_starts_with(trim($deliveryPeriod), 'بعد')) {
            return $day->copy()->startOfDay()->addDay();
        }

        $startHour = $hours[0];
        $endHour = end($hours);
        $startTime = $this->getTimeOnDay(hour: $startHour + [3 => $endHour[3] ?? ''], day: $day);
        $endTime = $this->getTimeOnDay(hour: $endHour, day: $day);
        if ($endTime->hour === 12 && $startTime->hour > 12) {
            return $endTime->addHours(12);
        }
        $endsAfterMidnight = $endTime->hour < 12 && $startTime->gt($endTime);

        return $endsAfterMidnight ? $endTime->addDay() : $endTime;
    }

    /**
     * @param array{0: string, 1: string, 2?: string, 3?: string} $hour
     */
    private function getTimeOnDay(array $hour, Carbon $day): Carbon
    {
        $isMorning = ($hour[3] ?? '') === self::MORNING_MARK;

        return $day->copy()->setTime(hour: (int)$hour[1] % 12 + ($isMorning ? 0 : 12), minute: (int)($hour[2] ?? 0));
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
