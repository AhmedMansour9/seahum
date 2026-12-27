<?php

namespace App\Services;

use App\Enums\OrderFollowUpReason;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\OrderFollowUpReminder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as OrderCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Keeps orders waiting for confirmation from being forgotten: reminds staff of each one when it is time to reach out
 * to its customer, judging by the contacts they log on the order.
 */
class OrderFollowUpService
{
    public function __construct(
        private readonly OrderContactService      $orderContactService,
        private readonly StaffNotificationService $staffNotificationService,
    )
    {
    }

    /**
     * @return int How many reminders were sent.
     */
    public function sendDueReminders(): int
    {
        $cairoHour = now(config('order_regions.timezone'))->hour;
        if ($cairoHour < config('order_follow_up.first_hour') || $cairoHour >= config('order_follow_up.last_hour')) {
            return 0;
        }

        $orders = $this->getWaitingOrdersQuery()->oldest('id')->get();
        $contacts = $this->orderContactService->getSummaries(orderIds: $orders->pluck('id')->all());
        $lastReminders = OrderFollowUpReminder::whereIn('order_id', $orders->pluck('id'))->orderBy('id')->pluck('created_at', 'order_id');

        return $orders->filter(function (Order $order) use ($contacts, $lastReminders): bool {
            $contact = $contacts[$order['id']] ?? null;
            $reason = OrderFollowUpReason::afterContact(lastResult: $contact['last_result'] ?? null, missedCalls: $contact['no_answer_count'] ?? 0);
            $waitingSince = $this->toAppTime($contact['last_at'] ?? $order['created_at']);
            if (!$reason || !$this->isDue(reason: $reason, waitingSince: $waitingSince, lastReminderAt: $lastReminders[$order['id']] ?? null)) {
                return false;
            }

            OrderFollowUpReminder::create(['order_id' => $order['id'], 'reason' => $reason]);
            $this->staffNotificationService->notifyFollowUp(order: $order, reason: $reason, waitingSince: $waitingSince);

            return true;
        })->count();
    }

    /**
     * Tells the admins how many of the orders customer service was reminded of in the last day were followed, and which were not.
     *
     * @return int How many orders customer service was reminded of.
     */
    public function notifyDaySummary(): int
    {
        $lastReminders = OrderFollowUpReminder::with('order:id,order_status')
            ->where('created_at', '>', now()->subDay())
            ->where('reason', '!=', OrderFollowUpReason::WrongNumber)
            ->latest('id')
            ->get()
            ->unique('order_id');
        if ($lastReminders->isEmpty()) {
            return 0;
        }

        $contacts = $this->orderContactService->getSummaries(orderIds: $lastReminders->pluck('order_id')->all());
        $forgottenOrderIds = $lastReminders
            ->filter(fn (OrderFollowUpReminder $reminder) => $reminder->order?->order_status === 'pending'
                && (!isset($contacts[$reminder->order_id]) || $this->toAppTime($contacts[$reminder->order_id]['last_at'])->lt($reminder->created_at)))
            ->pluck('order_id')
            ->sort()
            ->values();
        $this->staffNotificationService->notifyFollowUpSummary(followedCount: $lastReminders->count() - $forgottenOrderIds->count(), forgottenOrderIds: $forgottenOrderIds);

        return $lastReminders->count();
    }

    /**
     * Unpaid orders whose customer never answered, not even the last message sent to them days ago.
     *
     * @return OrderCollection<int, Order>
     */
    public function getUnreachableOrders(): OrderCollection
    {
        $lastMessageBefore = now()->subDays(config('order_follow_up.days_after_last_message'));
        $orders = $this->getWaitingOrdersQuery()
            ->where('payment_status', '!=', 'paid')
            ->whereNotIn('id', OrderActivityLog::where('created_at', '>', $lastMessageBefore)->select('order_id'))
            ->get();
        $contacts = $this->orderContactService->getSummaries(orderIds: $orders->pluck('id')->all());

        return $orders->filter(fn (Order $order) => isset($contacts[$order['id']]) && OrderFollowUpReason::isLastMessage(
            lastResult: $contacts[$order['id']]['last_result'],
            missedCalls: $contacts[$order['id']]['no_answer_count'],
        ));
    }

    /**
     * Orders not confirmed yet, except those the customer postponed to a coming day.
     *
     * @return Builder<Order>
     */
    private function getWaitingOrdersQuery(): Builder
    {
        return Order::where(['order_type' => 'default_type', 'order_status' => 'pending'])
            ->where('created_at', '>=', $this->toAppTime(Carbon::parse(config('order_follow_up.starts_on'), config('order_regions.timezone'))))
            ->where(fn (Builder $query) => $query->whereNull('scheduled_for')
                ->orWhereDate('scheduled_for', '<=', now(config('order_regions.timezone'))->toDateString()));
    }

    private function isDue(OrderFollowUpReason $reason, Carbon $waitingSince, ?Carbon $lastReminderAt): bool
    {
        if ($waitingSince->copy()->addHours(config('order_follow_up.hours_until.' . $reason->value))->isFuture()) {
            return false;
        }

        return !$lastReminderAt
            || $lastReminderAt->lt($waitingSince)
            || $lastReminderAt->lte(now()->subHours(config('order_follow_up.repeat_after_hours')));
    }

    private function toAppTime(Carbon|string $time): Carbon
    {
        return Carbon::parse($time)->setTimezone(now()->getTimezone());
    }
}
