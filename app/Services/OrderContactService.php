<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Models\OrderActivityLog;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Keeps track of staff reaching out to customers (WhatsApp, calls and what the customer said) in the order activity log,
 * and reads that log back as the order timeline of the delivery app.
 */
class OrderContactService
{
    public const CONTACT_FIELD = 'customer_contact';

    public const CONTACT_NOTE_FIELD = 'customer_contact_note';

    public const DELIVERY_MAN_NOTE_FIELD = 'delivery_man_note';

    private const TIMELINE_LIMIT = 150;

    public function __construct(private readonly OrderActivityLogService $orderActivityLogService)
    {
    }

    public function record(int $orderId, string $result, ?string $note = null): void
    {
        try {
            $actor = $this->orderActivityLogService->resolveActor();
            $now = now();
            $rows = [['order_id' => $orderId, 'field' => self::CONTACT_FIELD, 'old_value' => null, 'new_value' => $result, 'created_at' => $now] + $actor];
            if (filled($note)) {
                $rows[] = ['order_id' => $orderId, 'field' => self::CONTACT_NOTE_FIELD, 'old_value' => null, 'new_value' => $note, 'created_at' => $now] + $actor;
            }
            OrderActivityLog::query()->insert($rows);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * Unlike record(), a note that could not be saved fails loudly: nothing else keeps what the delivery man wrote.
     */
    public function addDeliveryManNote(int $orderId, string $note): void
    {
        OrderActivityLog::query()->insert([
            'order_id' => $orderId,
            'field' => self::DELIVERY_MAN_NOTE_FIELD,
            'old_value' => null,
            'new_value' => $note,
            'created_at' => now(),
        ] + $this->orderActivityLogService->resolveActor());
    }

    /**
     * Notes delivery men wrote on the order, newest first.
     *
     * @return array<int, array{note: string, by: ?string, at: string}>
     */
    public function getDeliveryManNotes(int $orderId): array
    {
        return OrderActivityLog::query()
            ->where(['order_id' => $orderId, 'field' => self::DELIVERY_MAN_NOTE_FIELD])
            ->latest('id')
            ->get(['new_value', 'actor_name', 'created_at'])
            ->map(fn (OrderActivityLog $log): array => [
                'note' => $log['new_value'],
                'by' => $log['actor_name'],
                'at' => $log['created_at']->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The latest contact of each order and how many times the customer did not answer.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array{last_result: string, last_at: string, last_by: ?string, no_answer_count: int}>
     */
    public function getSummaries(array $orderIds): array
    {
        if (empty($orderIds)) {
            return [];
        }

        return OrderActivityLog::query()
            ->where('field', self::CONTACT_FIELD)
            ->whereIn('order_id', $orderIds)
            ->orderBy('id')
            ->get(['order_id', 'new_value', 'actor_name', 'created_at'])
            ->groupBy('order_id')
            ->map(function (Collection $contacts): array {
                $lastContact = $contacts->last();

                return [
                    'last_result' => $lastContact['new_value'],
                    'last_at' => $lastContact['created_at']->toIso8601String(),
                    'last_by' => $lastContact['actor_name'],
                    'no_answer_count' => $contacts->where('new_value', 'no_answer')->count(),
                ];
            })
            ->all();
    }

    /**
     * Every logged change and contact of the order, newest first, with the staff role of whoever did it.
     *
     * @return array<int, array{field: string, old_value: ?string, new_value: ?string, actor_name: ?string, actor_type: string, actor_role: ?string, created_at: string}>
     */
    public function getTimeline(int $orderId): array
    {
        $logs = OrderActivityLog::query()
            ->where('order_id', $orderId)
            ->whereNotIn('field', ['order_item'])
            ->latest('id')
            ->limit(self::TIMELINE_LIMIT)
            ->get();

        $deliveryManIds = $logs->where('actor_type', 'delivery_man')->pluck('actor_id')
            ->merge($logs->where('field', 'delivery_man_id')->flatMap(fn (OrderActivityLog $log) => [$log['old_value'], $log['new_value']]))
            ->filter()
            ->unique();
        $deliveryMen = DeliveryMan::whereIn('id', $deliveryManIds)->get(['id', 'f_name', 'l_name', 'app_role'])->keyBy('id');
        $deliveryManName = fn (?string $id): ?string => $id === null ? null : (trim(($deliveryMen[$id]['f_name'] ?? '').' '.($deliveryMen[$id]['l_name'] ?? '')) ?: '#'.$id);

        return $logs->map(fn (OrderActivityLog $log): array => [
            'field' => $log['field'],
            'old_value' => $log['field'] === 'delivery_man_id' ? $deliveryManName($log['old_value']) : $log['old_value'],
            'new_value' => $log['field'] === 'delivery_man_id' ? $deliveryManName($log['new_value']) : $log['new_value'],
            'actor_name' => $log['actor_name'],
            'actor_type' => $log['actor_type'],
            'actor_role' => $log['actor_type'] === 'delivery_man' ? ($deliveryMen[$log['actor_id']]['app_role'] ?? DeliveryManAppRole::DeliveryMan)->value : null,
            'created_at' => $log['created_at']->toIso8601String(),
        ])->values()->all();
    }
}
