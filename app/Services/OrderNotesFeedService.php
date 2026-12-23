<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Utils\BusinessDay;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything written on orders in one list, newest first: the customer's own note, notes of delivery men and staff,
 * and the reasons orders were postponed or canceled.
 */
class OrderNotesFeedService
{
    public const TYPES = ['customer', 'delivery_man', 'staff', 'change'];

    /** Orders being prepared or on their way: the only ones whose notes the admin and the warehouse supervisor follow. */
    private const ACTIVE_ORDER_STATUSES = ['confirmed', 'processing', 'out_for_delivery'];

    private const OPEN_ORDER_STATUSES = ['pending', 'confirmed', 'processing', 'out_for_delivery'];

    private const CHANGE_RESULTS = ['postponed', 'cancel_requested'];

    /**
     * @param  array{type?: ?string, search?: ?string}  $filters
     * @param  DeliveryMan  $viewer  app account the list is limited to
     * @return array{notes: LengthAwarePaginator, type_counts: array<string, int>}
     */
    public function getNotes(array $filters, int $limit, int $page, DeliveryMan $viewer): array
    {
        $counts = $this->getNotesQuery(search: $filters['search'] ?? null, viewer: $viewer)
            ->groupBy('type')
            ->selectRaw('type, count(*) as notes_count')
            ->pluck('notes_count', 'type');
        $typeCounts = collect(self::TYPES)->mapWithKeys(fn (string $type): array => [$type => (int)($counts[$type] ?? 0)])->all();

        $type = $filters['type'] ?? null;
        $rows = $this->getNotesQuery(search: $filters['search'] ?? null, viewer: $viewer)
            ->when($type, fn (QueryBuilder $query) => $query->where('type', $type))
            ->orderByDesc('created_at')
            ->orderByDesc('source_id')
            ->orderBy('type')
            ->forPage($page, $limit)
            ->get();

        return [
            'notes' => new Paginator(
                items: $this->formatNotes(rows: $rows),
                total: $type ? $typeCounts[$type] : array_sum($typeCounts),
                perPage: $limit,
                currentPage: $page,
            ),
            'type_counts' => $typeCounts,
        ];
    }

    private function getNotesQuery(?string $search, DeliveryMan $viewer): QueryBuilder
    {
        $customerNotes = $this->getVisibleOrders(viewer: $viewer)
            ->whereRaw("TRIM(COALESCE(orders.order_note, '')) <> ''")
            ->toBase()
            ->selectRaw("'customer' as type, orders.id as source_id, orders.id as order_id, orders.order_note as note, null as result, null as actor_name, orders.created_at as created_at");

        // A reason is logged right after the contact result it explains, so the row before it tells what happened.
        $changeResults = "'".implode("','", self::CHANGE_RESULTS)."'";
        $loggedNotes = OrderActivityLog::query()
            ->from('order_activity_logs as logs')
            ->leftJoin('order_activity_logs as contacts', fn ($join) => $join
                ->whereRaw('contacts.id = logs.id - 1')
                ->on('contacts.order_id', '=', 'logs.order_id')
                ->where('contacts.field', OrderContactService::CONTACT_FIELD))
            ->whereIn('logs.field', [OrderContactService::DELIVERY_MAN_NOTE_FIELD, OrderContactService::CONTACT_NOTE_FIELD, 'cause'])
            ->whereRaw("TRIM(COALESCE(logs.new_value, '')) <> ''")
            ->whereIn('logs.order_id', $this->getVisibleOrders(viewer: $viewer)->select('orders.id'))
            ->toBase()
            ->selectRaw("case when logs.field = ? then 'delivery_man' when logs.field = 'cause' or contacts.new_value in ($changeResults) then 'change' else 'staff' end as type, logs.id as source_id, logs.order_id as order_id, logs.new_value as note, case when logs.field = 'cause' then null else contacts.new_value end as result, logs.actor_name as actor_name, logs.created_at as created_at", [OrderContactService::DELIVERY_MAN_NOTE_FIELD]);

        $search = trim((string)$search, " \t\n\r\0\x0B#");

        return DB::query()
            ->fromSub($customerNotes->unionAll($loggedNotes), 'order_notes')
            ->when($search !== '', fn (QueryBuilder $query) => $query->where(fn (QueryBuilder $query) => $query
                ->whereRaw('INSTR(note, ?) > 0', [$search])
                ->when(ctype_digit($search), fn (QueryBuilder $query) => $query->orWhere('order_id', $search))));
    }

    /**
     * @return Builder<Order>
     */
    private function getVisibleOrders(DeliveryMan $viewer): Builder
    {
        $role = $viewer['app_role'] ?? DeliveryManAppRole::DeliveryMan;

        return Order::query()
            ->where('orders.order_type', 'default_type')
            ->when($role === DeliveryManAppRole::DeliveryMan, fn (Builder $query) => $this->limitToTodayOfDeliveryMan(query: $query, deliveryManId: $viewer['id']))
            ->when(in_array($role, [DeliveryManAppRole::Admin, DeliveryManAppRole::WarehouseSupervisor], true), fn (Builder $query) => $query->whereIn('orders.order_status', self::ACTIVE_ORDER_STATUSES));
    }

    /**
     * His orders of today: those still to deliver unless postponed to a later day, and those he received or finished today.
     *
     * @param  Builder<Order>  $query
     */
    private function limitToTodayOfDeliveryMan(Builder $query, int $deliveryManId): void
    {
        $today = BusinessDay::todayRange();

        $query->where('orders.delivery_man_id', $deliveryManId)
            ->where(fn (Builder $query) => $query
                ->whereBetween('orders.updated_at', $today)
                ->orWhereBetween('orders.deliveryman_assigned_at', $today)
                ->orWhere(fn (Builder $query) => $query
                    ->whereIn('orders.order_status', self::OPEN_ORDER_STATUSES)
                    ->where(fn (Builder $query) => $query
                        ->whereNull('orders.scheduled_for')
                        ->orWhereDate('orders.scheduled_for', '<=', Carbon::now(config('order_regions.timezone'))->toDateString()))));
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return Collection<int, array{id: string, type: string, change: ?string, note: string, by: ?string, at: ?string, order_id: int, order_status: ?string, customer_name: ?string, delivery_man_name: ?string}>
     */
    private function formatNotes(Collection $rows): Collection
    {
        $orders = Order::with(['customer:id,f_name,l_name', 'deliveryMan:id,f_name,l_name', 'shippingAddress'])
            ->whereIn('id', $rows->pluck('order_id')->unique())
            ->get()
            ->keyBy('id');

        return $rows->map(function (object $row) use ($orders): array {
            $order = $orders[$row->order_id] ?? null;
            $customerName = $order ? $this->getCustomerName(order: $order) : null;

            return [
                'id' => $row->type.'-'.$row->source_id,
                'type' => $row->type,
                'change' => $row->type === 'change' ? $this->getChange(row: $row, order: $order) : null,
                'note' => trim($row->note),
                'by' => $row->type === 'customer' ? $customerName : $row->actor_name,
                'at' => $row->created_at ? Carbon::parse($row->created_at)->toIso8601String() : null,
                'order_id' => (int)$row->order_id,
                'order_status' => $order?->order_status,
                'customer_name' => $customerName,
                'delivery_man_name' => $order?->deliveryMan ? trim($order->deliveryMan['f_name'].' '.$order->deliveryMan['l_name']) : null,
            ];
        });
    }

    /**
     * Whether the reason postponed or canceled the order. Old app versions save both the same way, so a reason on an
     * order that is not canceled stays undecided.
     */
    private function getChange(object $row, ?Order $order): ?string
    {
        if ($row->result === 'postponed') {
            return 'postponed';
        }

        return $row->result === 'cancel_requested' || $order?->order_status === 'canceled' ? 'canceled' : null;
    }

    private function getCustomerName(Order $order): ?string
    {
        $shippingAddress = $order['shipping_address_data'];
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }
        $shippingAddress = $shippingAddress ?: $order->shippingAddress;
        $accountName = $order->customer ? trim($order->customer['f_name'].' '.$order->customer['l_name']) : null;

        return ($shippingAddress?->contact_person_name ?? null) ?: ($accountName ?: null);
    }
}
