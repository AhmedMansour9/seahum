<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Enums\OrderSource;
use App\Http\Resources\LuckyWheel\LuckyWheelWonGiftResource;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderStatusHistory;
use App\Utils\OrderManager;
use App\Utils\BusinessDay;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read models for the admin and customer service screens of the delivery man app.
 */
class DeliveryAppStaffService
{
    public function __construct(
        private readonly EasyOrdersOrderEditService       $easyOrdersOrderEditService,
        private readonly DeliveryAppStaffOrderEditService $deliveryAppStaffOrderEditService,
        private readonly OrderContactService              $orderContactService,
        private readonly OrderDeliveryPeriodService       $orderDeliveryPeriodService,
        private readonly CustomerOrderCountService        $customerOrderCountService,
        private readonly OrderExchangeService             $orderExchangeService,
    )
    {
    }

    private const OPEN_ORDER_STATUSES = ['pending', 'confirmed', 'processing', 'out_for_delivery'];

    /**
     * Filter value and count key for orders with no governorate or no area yet.
     */
    public const NO_REGION = 'none';

    /**
     * An order's total with shipping, which EasyOrders orders keep outside order_amount; binds the EasyOrders source.
     */
    private const ORDER_TOTAL_EXPRESSION = 'order_amount + (case when order_source = ? then shipping_cost else 0 end)';

    /**
     * Regions started being set on this day; older orders with no region are not counted or listed as needing one.
     */
    public const REGION_TRACKING_STARTED_AT = '2026-12-14 00:00:00';

    /**
     * The postponed and governorates counters cover every date, so staff never lose sight of the orders still waiting.
     */
    private const ALL_DATES_COUNTER_IGNORED_FILTERS = ['status', 'postponed', 'governorates', 'governorate', 'area', 'packing_warehouse', 'date_type', 'date_from', 'date_to'];

    /**
     * @param array{status?: string|null, search?: string|null, order_source?: string|null, date_type?: string|null, delivery_man_id?: string|int|null, date_from?: string|null, date_to?: string|null} $filters
     */
    public function getOrders(array $filters, int $limit, int $offset): LengthAwarePaginator
    {
        return $this->getOrdersQuery(filters: $filters)
            ->with(['customer:id,f_name,l_name,phone', 'deliveryMan:id,f_name,l_name,phone', 'shippingAddress', 'details'])
            ->when(!empty($filters['postponed']), fn ($query) => $query->orderBy('scheduled_for'))
            ->when(!empty($filters['governorates']), fn ($query) => $query->orderBy('governorate'))
            ->when(!empty($filters['delivery_man_id']), fn ($query) => $query->manuallyRanked())
            ->latest()
            ->orderByDesc('id')
            ->paginate(perPage: $limit, page: $offset);
    }

    /**
     * Number of orders per status for the same filters, ignoring the status filter itself.
     *
     * @param array{search?: string|null, order_source?: string|null, date_type?: string|null, delivery_man_id?: string|int|null, date_from?: string|null, date_to?: string|null} $filters
     * @return Collection<string, int>
     */
    public function getStatusCounts(array $filters): Collection
    {
        return $this->getOrdersQuery(filters: Arr::except($filters, ['status']))
            ->selectRaw('order_status, count(*) as total')
            ->groupBy('order_status')
            ->pluck('total', 'order_status')
            ->map(fn ($total) => (int)$total);
    }

    /**
     * Number of postponed orders for the same search, across all dates and statuses.
     *
     * @param array<string, mixed> $filters
     */
    public function getPostponedCount(array $filters): int
    {
        return $this->getOrdersQuery(filters: [...Arr::except($filters, self::ALL_DATES_COUNTER_IGNORED_FILTERS), 'postponed' => true])
            ->count();
    }

    /**
     * Number of open governorate orders for the same search, across all dates and statuses.
     *
     * @param array<string, mixed> $filters
     */
    public function getGovernoratesCount(array $filters): int
    {
        return $this->getOrdersQuery(filters: [...Arr::except($filters, self::ALL_DATES_COUNTER_IGNORED_FILTERS), 'governorates' => true])
            ->count();
    }

    /**
     * Number of orders per governorate for the same filters (key "none" = no governorate yet) and, while
     * Cairo or Giza is selected, per area of it (key "none" = no area yet).
     *
     * @param array<string, mixed> $filters
     * @return array{governorates: Collection<string, int>, areas: Collection<string, int>, greater_cairo: array<int, string>}
     */
    public function getRegionCounts(array $filters): array
    {
        $filters = Arr::except($filters, ['packing_warehouse']);
        $isGreaterCairoSelected = in_array($filters['governorate'] ?? null, Order::getGreaterCairoGovernorates(), true);

        return [
            'governorates' => $this->countOrdersBy(column: 'governorate', filters: Arr::except($filters, ['governorate', 'area'])),
            'areas' => $isGreaterCairoSelected ? $this->countOrdersBy(column: 'area', filters: Arr::except($filters, ['area'])) : collect(),
            'greater_cairo' => Order::getGreaterCairoGovernorates(),
        ];
    }

    /**
     * Orders to pack in each warehouse for the same search and dates, governorate orders included;
     * empty unless the packing list is open.
     *
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    public function getPackingWarehouseCounts(array $filters): array
    {
        if (($filters['status'] ?? null) !== 'processing') {
            return [];
        }

        $orderFilters = Arr::except($filters, ['postponed', 'governorates', 'governorate', 'area']);

        return collect(config('order_regions.packing_warehouses'))
            ->map(fn (array $governorates, string $packingWarehouse): int => $this->getOrdersQuery(filters: [...$orderFilters, 'packing_warehouse' => $packingWarehouse])->count())
            ->all();
    }

    /**
     * The delivery times to filter by, each with its number of open orders for the same filters: the ready choices,
     * then any other time and the confirmed orders with no time yet.
     *
     * @param array<string, mixed> $filters
     * @return array<int, array{value: string, icon: string, count: int}>
     */
    public function getDeliveryPeriodCounts(array $filters): array
    {
        $choices = array_column($this->orderDeliveryPeriodService->getChoices(), 'icon', 'label');
        $orderFilters = Arr::except($filters, ['delivery_period']);
        $counts = $this->getOrdersQuery(filters: $orderFilters)
            ->whereNotNull('delivery_period')
            ->whereIn('order_status', self::OPEN_ORDER_STATUSES)
            ->selectRaw('delivery_period, count(*) as total')
            ->groupBy('delivery_period')
            ->pluck('total', 'delivery_period');
        $withoutPeriodCount = $this->getOrdersQuery(filters: [...$orderFilters, 'delivery_period' => Order::DELIVERY_PERIOD_NONE])->count();

        return [
            ...collect($choices)->map(fn (string $icon, string $label): array => ['value' => $label, 'icon' => $icon, 'count' => (int)$counts->get($label, 0)])->values(),
            ['value' => Order::DELIVERY_PERIOD_SPECIFIC, 'icon' => '🕒', 'count' => (int)$counts->except(array_keys($choices))->sum()],
            ['value' => Order::DELIVERY_PERIOD_NONE, 'icon' => '❔', 'count' => $withoutPeriodCount],
        ];
    }

    /**
     * Sets the governorate and, for Cairo or Giza, the area; an area outside the governorate is cleared.
     */
    public function updateGovernorate(string|int $orderId, ?string $governorate, ?string $area = null): bool
    {
        return (bool)Order::where(['id' => $orderId, 'order_type' => 'default_type'])
            ->update([
                'governorate' => $governorate,
                'area' => in_array($area, Order::getGovernorateAreas(governorate: $governorate), true) ? $area : null,
            ]);
    }

    /**
     * Puts [$orderedIds] first in the given order, keeps the orders already ranked elsewhere after them
     * and clears the rank of [$removedIds]. Ranks are renumbered 1..n, without touching updated_at: the day lists
     * and totals of delivered orders go by it.
     *
     * @param array<int, int> $orderedIds
     * @param array<int, int> $removedIds
     */
    public function updateManualRanks(array $orderedIds, array $removedIds = []): void
    {
        DB::transaction(function () use ($orderedIds, $removedIds) {
            $keptIds = Order::query()
                ->whereNotNull('manual_rank')
                ->whereNotIn('id', [...$orderedIds, ...$removedIds])
                ->orderBy('manual_rank')
                ->pluck('id')
                ->all();

            Order::query()->whereNotNull('manual_rank')->toBase()->update(['manual_rank' => null]);

            foreach ([...$orderedIds, ...$keptIds] as $index => $orderId) {
                Order::where(['id' => $orderId, 'order_type' => 'default_type'])->toBase()->update(['manual_rank' => $index + 1]);
            }
        });
    }

    public function updateScheduledFor(string|int $orderId, ?string $scheduledFor): bool
    {
        return (bool)Order::where(['id' => $orderId, 'order_type' => 'default_type'])
            ->update(['scheduled_for' => $scheduledFor]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return Builder<Order>
     */
    private function getOrdersQuery(array $filters): Builder
    {
        return Order::query()
            ->where('order_type', 'default_type')
            ->when(!empty($filters['status']), fn ($query) => $query->where('order_status', $filters['status']))
            ->when(!empty($filters['postponed']), fn ($query) => $query->postponed())
            ->when(!empty($filters['governorates']), fn ($query) => $query->governorate()->whereIn('order_status', self::OPEN_ORDER_STATUSES))
            ->when(empty($filters['postponed']) && empty($filters['delivery_man_id']), fn ($query) => $query->withoutPostponed())
            ->when(empty($filters['governorates']) && empty($filters['postponed']) && empty($filters['delivery_man_id']) && empty($filters['search']) && empty($filters['packing_warehouse']), fn ($query) => $query->withoutOpenGovernorateOrders())
            ->when(!empty($filters['packing_warehouse']), fn ($query) => $query->packedIn($filters['packing_warehouse']))
            ->when(!empty($filters['governorate']), fn ($query) => $this->whereColumnOrNone(query: $query, column: 'governorate', value: $filters['governorate']))
            ->when(!empty($filters['area']), fn ($query) => $this->whereColumnOrNone(query: $query, column: 'area', value: $filters['area']))
            ->when(!empty($filters['delivery_period']), fn ($query) => $query->inDeliveryPeriod($filters['delivery_period'])->whereIn('order_status', self::OPEN_ORDER_STATUSES))
            ->when(!empty($filters['order_source']), fn ($query) => $query->where('order_source', $filters['order_source']))
            ->when(!empty($filters['delivery_man_id']), fn ($query) => $query->where('delivery_man_id', $filters['delivery_man_id']))
            ->when(($filters['date_type'] ?? null) === 'today', fn ($query) => $query->whereBetween('updated_at', BusinessDay::todayRange()))
            ->when(!empty($filters['date_from']), fn ($query) => $query->whereDate('updated_at', '>=', $filters['date_from']))
            ->when(!empty($filters['date_to']), fn ($query) => $query->whereDate('updated_at', '<=', $filters['date_to']))
            ->when(!empty($filters['search']), function ($query) use ($filters) {
                $search = $filters['search'];
                $query->where(function ($query) use ($search) {
                    $query->where('id', 'like', "%{$search}%")
                        ->orWhere('external_order_id', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($query) => $query->where('phone', 'like', "%{$search}%"))
                        ->orWhere('shipping_address_data', 'like', "%{$search}%");
                });
            });
    }

    /**
     * @param Builder<Order> $query
     * @return Builder<Order>
     */
    private function whereColumnOrNone(Builder $query, string $column, string $value): Builder
    {
        return $value === self::NO_REGION
            ? $query->whereNull($column)->where('created_at', '>=', self::REGION_TRACKING_STARTED_AT)
            : $query->where($column, $value);
    }

    /**
     * @param array<string, mixed> $filters
     * @return Collection<string, int>
     */
    private function countOrdersBy(string $column, array $filters): Collection
    {
        return $this->getOrdersQuery(filters: $filters)
            ->where(fn (Builder $query) => $query->whereNotNull($column)->orWhere('created_at', '>=', self::REGION_TRACKING_STARTED_AT))
            ->selectRaw($column . ' as region, count(*) as total')
            ->groupBy($column)
            ->get()
            ->mapWithKeys(fn ($row) => [($row->region ?? self::NO_REGION) => (int)$row->total]);
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param  Collection<int, Order>  $orders
     * @return Collection<int, array<string, mixed>>
     */
    public function formatOrderList(Collection $orders): Collection
    {
        $contactSummaries = $this->orderContactService->getSummaries(orderIds: $orders->pluck('id')->all());
        $statusChangedAt = $this->getStatusChangedAt(orderIds: $orders->pluck('id')->all());
        $customerOrderCounts = $this->customerOrderCountService->getCounts(orders: $orders);

        return $orders->map(fn (Order $order): array => [
            ...$this->formatOrderListItem(order: $order),
            'contact' => $contactSummaries[$order['id']] ?? null,
            'status_changed_at' => $statusChangedAt[$order['id']] ?? null,
            'customer_orders_count' => $customerOrderCounts[$order['id']] ?? 1,
        ])->values();
    }

    /**
     * When each order last changed status, from its status history; orders never moved past their first status are left out.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, string>
     */
    private function getStatusChangedAt(array $orderIds): array
    {
        if (empty($orderIds)) {
            return [];
        }

        return OrderStatusHistory::whereIn('order_id', $orderIds)
            ->orderBy('id')
            ->get(['order_id', 'created_at'])
            ->groupBy('order_id')
            ->map(fn (Collection $histories): ?string => $histories->last()['created_at']?->toIso8601String())
            ->filter()
            ->all();
    }

    public function formatOrderListItem(Order $order): array
    {
        return [
            'id' => $order['id'],
            'order_source' => $order['order_source']?->value ?? OrderSource::App->value,
            'external_order_id' => $order['external_order_id'],
            'order_status' => $order['order_status'],
            'payment_status' => $order['payment_status'],
            'payment_method' => $order['payment_method'],
            'order_amount' => (float)$order['order_amount'],
            'shipping_cost' => $order->getChargedShippingCost(),
            'total_amount' => (float)OrderManager::getOrderTotalPriceSummary(order: $order)['totalAmount'],
            'customer' => $this->getCustomerData(order: $order),
            'delivery_man' => $order->deliveryMan ? [
                'id' => $order->deliveryMan['id'],
                'name' => trim($order->deliveryMan['f_name'] . ' ' . $order->deliveryMan['l_name']),
                'phone' => $order->deliveryMan['phone'],
            ] : null,
            'scheduled_for' => $order['scheduled_for']?->format('Y-m-d'),
            'delivery_period' => $order['delivery_period'],
            'governorate' => $order['governorate'],
            'area' => $order['area'],
            'manual_rank' => $order['manual_rank'],
            'is_postponed' => $order['scheduled_for'] !== null && in_array($order['order_status'], self::OPEN_ORDER_STATUSES, true),
            'cancel_reason' => $order['order_status'] === 'canceled' ? $order['cause'] : null,
            'created_at' => $order['created_at'],
            'updated_at' => $order['updated_at'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getOrderDetails(string|int $orderId, string|int|null $deliveryManId = null): ?array
    {
        $order = Order::with(['customer:id,f_name,l_name,phone', 'deliveryMan:id,f_name,l_name,phone', 'shippingAddress', 'details', 'luckyWheelGifts'])
            ->where(['id' => $orderId, 'order_type' => 'default_type'])
            ->when($deliveryManId, fn ($query) => $query->where('delivery_man_id', $deliveryManId))
            ->first();

        if (!$order) {
            return null;
        }

        return array_merge($this->formatOrderList(orders: collect([$order]))->first(), [
            'cancel_reasons' => config('order_contact.cancel_reasons'),
            'delivery_periods' => $this->orderDeliveryPeriodService->getChoices(),
            'delivery_man_actions' => config('order_contact.delivery_man'),
            'delivery_man_notes' => $this->orderContactService->getDeliveryManNotes(orderId: $order['id']),
            'order_note' => $order['order_note'],
            'governorate_options' => config('order_regions.governorates'),
            'greater_cairo_areas' => config('order_regions.greater_cairo'),
            'discount_amount' => (float)$order['discount_amount'] + (float)$order['refer_and_earn_discount'] + ($order['extra_discount_type'] === 'amount' ? (float)$order['extra_discount'] : 0),
            ...$this->getEditState(order: $order),
            ...$this->orderExchangeService->getAppOrderExchangeData(order: $order),
            'whatsapp_message' => getOrderWhatsAppMessage(order: $order),
            'items' => $order->details->map(fn (OrderDetail $detail) => $this->formatOrderItem(detail: $detail))->values(),
            'lucky_wheel_gifts' => LuckyWheelWonGiftResource::collection($order->luckyWheelGifts)->resolve(),
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function getDeliveryMen(): Collection
    {
        return DeliveryMan::where(['seller_id' => 0, 'app_role' => DeliveryManAppRole::DeliveryMan->value])
            ->withCount(['orders as open_orders_count' => fn ($query) => $query->whereIn('order_status', self::OPEN_ORDER_STATUSES)])
            ->orderByDesc('is_online')
            ->orderBy('f_name')
            ->get()
            ->map(fn (DeliveryMan $deliveryMan) => [
                'id' => $deliveryMan['id'],
                'name' => trim($deliveryMan['f_name'] . ' ' . $deliveryMan['l_name']),
                'phone' => $deliveryMan['phone'],
                'image_full_url' => $deliveryMan['image_full_url'],
                'is_active' => (int)$deliveryMan['is_active'],
                'is_online' => (int)$deliveryMan['is_online'],
                'open_orders_count' => (int)$deliveryMan['open_orders_count'],
            ]);
    }

    public function isAssignableDeliveryMan(string|int $deliveryManId): bool
    {
        return DeliveryMan::where([
            'id' => $deliveryManId,
            'seller_id' => 0,
            'is_active' => 1,
            'app_role' => DeliveryManAppRole::DeliveryMan->value,
        ])->exists();
    }

    /**
     * One delivery man's [$day]: orders assigned to him that day, and his delivered orders split into
     * cash he collected (cash on delivery, or no payment method) and prepaid.
     *
     * @return array{assigned_count: int, delivered_count: int, cash_count: int, cash_amount: float, prepaid_count: int, prepaid_amount: float}
     */
    public function getDeliveryManDaySummary(int $deliveryManId, Carbon $day): array
    {
        $byPayment = $this->getDeliveredOrdersQuery(dateFrom: $day, dateTo: $day)
            ->where('delivery_man_id', $deliveryManId)
            ->selectRaw("coalesce(payment_method, '') in ('', 'cash_on_delivery') as is_cash, count(*) as orders_count, sum(" . self::ORDER_TOTAL_EXPRESSION . ') as amount', [OrderSource::EasyOrders->value])
            ->groupByRaw("coalesce(payment_method, '') in ('', 'cash_on_delivery')")
            ->get()
            ->keyBy(fn ($row) => (int)$row->is_cash);
        $cash = $byPayment->get(1);
        $prepaid = $byPayment->get(0);

        return [
            'assigned_count' => $this->countOrdersAssignedOnDay(deliveryManId: $deliveryManId, day: $day),
            'delivered_count' => (int)($cash?->orders_count ?? 0) + (int)($prepaid?->orders_count ?? 0),
            'cash_count' => (int)($cash?->orders_count ?? 0),
            'cash_amount' => (float)($cash?->amount ?? 0),
            'prepaid_count' => (int)($prepaid?->orders_count ?? 0),
            'prepaid_amount' => (float)($prepaid?->amount ?? 0),
        ];
    }

    /**
     * Orders handed to the delivery man on [$day]; older orders that never recorded the assignment time count by the day they were placed.
     */
    private function countOrdersAssignedOnDay(int $deliveryManId, Carbon $day): int
    {
        return Order::where('order_type', 'default_type')
            ->where('delivery_man_id', $deliveryManId)
            ->whereRaw('date(coalesce(deliveryman_assigned_at, created_at)) = ?', [$day->toDateString()])
            ->count();
    }

    /**
     * Orders delivered inside the period: by the day they were marked delivered, or their last update when that was never recorded.
     *
     * @return Builder<Order>
     */
    private function getDeliveredOrdersQuery(Carbon $dateFrom, Carbon $dateTo): Builder
    {
        return Order::where('order_type', 'default_type')
            ->where('order_status', 'delivered')
            ->where(function ($query) use ($dateFrom, $dateTo) {
                $query->whereIn('id', OrderStatusHistory::where('status', 'delivered')->whereDate('created_at', '>=', $dateFrom)->whereDate('created_at', '<=', $dateTo)->select('order_id'))
                    ->orWhere(fn ($query) => $query
                        ->whereNotIn('id', OrderStatusHistory::where('status', 'delivered')->select('order_id'))
                        ->whereDate('updated_at', '>=', $dateFrom)
                        ->whereDate('updated_at', '<=', $dateTo));
            });
    }

    /**
     * Sales are the orders delivered inside the period, with shipping, which EasyOrders orders keep outside order_amount.
     * They split into paid online (payment marked paid) and offline (still unpaid, collected in cash).
     *
     * @return array<string, mixed>
     */
    public function getStats(Carbon $dateFrom, Carbon $dateTo): array
    {
        $orderTotalExpression = self::ORDER_TOTAL_EXPRESSION;
        $periodOrders = Order::where('order_type', 'default_type')->whereDate('updated_at', '>=', $dateFrom)->whereDate('updated_at', '<=', $dateTo);
        $statusCounts = (clone $periodOrders)
            ->selectRaw('order_status, count(*) as total')
            ->groupBy('order_status')
            ->pluck('total', 'order_status');
        $deliveredOrders = $this->getDeliveredOrdersQuery(dateFrom: $dateFrom, dateTo: $dateTo);

        $deliveredByPayment = (clone $deliveredOrders)
            ->selectRaw("payment_status = 'paid' as is_paid, count(*) as orders_count, sum({$orderTotalExpression}) as amount", [OrderSource::EasyOrders->value])
            ->groupByRaw("payment_status = 'paid'")
            ->get()
            ->keyBy(fn ($row) => (int)$row->is_paid);
        $onlinePaid = $deliveredByPayment->get(1);
        $offline = $deliveredByPayment->get(0);
        $deliveredAmount = (float)($onlinePaid?->amount ?? 0) + (float)($offline?->amount ?? 0);

        return [
            'total_orders' => (int)(clone $periodOrders)->count(),
            'total_amount' => $deliveredAmount,
            'delivered_amount' => $deliveredAmount,
            'delivered_orders_count' => (int)($onlinePaid?->orders_count ?? 0) + (int)($offline?->orders_count ?? 0),
            'online_paid_amount' => (float)($onlinePaid?->amount ?? 0),
            'online_paid_orders_count' => (int)($onlinePaid?->orders_count ?? 0),
            'offline_amount' => (float)($offline?->amount ?? 0),
            'offline_orders_count' => (int)($offline?->orders_count ?? 0),
            'easy_orders_count' => (int)(clone $periodOrders)->where('order_source', OrderSource::EasyOrders->value)->count(),
            'status_counts' => collect(getOrderStatusList())->mapWithKeys(fn (string $status) => [$status => (int)($statusCounts[$status] ?? 0)]),
            'open_orders' => (int)Order::where('order_type', 'default_type')->whereIn('order_status', self::OPEN_ORDER_STATUSES)->count(),
            'unassigned_open_orders' => (int)Order::where('order_type', 'default_type')->whereIn('order_status', self::OPEN_ORDER_STATUSES)->whereNull('delivery_man_id')->count(),
            'online_delivery_men' => (int)DeliveryMan::where(['seller_id' => 0, 'is_online' => 1, 'app_role' => DeliveryManAppRole::DeliveryMan->value])->count(),
            'cancel_reasons' => $this->getCancelReasonCounts(periodOrders: clone $periodOrders),
            'delivery_men_cash' => $this->getDeliveryMenCash(deliveredOrders: clone $deliveredOrders),
        ];
    }

    /**
     * What each delivery man delivered, split like the sales: cash he collected (still unpaid) and paid online; most cash first.
     * Orders delivered with no delivery man come as one row with a null id and name, so the rows add up to the sales.
     *
     * @param  Builder<Order>  $deliveredOrders
     * @return array<int, array{id: ?int, name: ?string, image_full_url: mixed, cash_amount: float, cash_orders_count: int, online_amount: float, online_orders_count: int}>
     */
    private function getDeliveryMenCash(Builder $deliveredOrders): array
    {
        $totals = $deliveredOrders
            ->selectRaw("delivery_man_id, payment_status = 'paid' as is_paid, count(*) as orders_count, sum(" . self::ORDER_TOTAL_EXPRESSION . ') as amount', [OrderSource::EasyOrders->value])
            ->groupByRaw("delivery_man_id, payment_status = 'paid'")
            ->toBase()
            ->get();
        $deliveryMen = DeliveryMan::whereIn('id', $totals->pluck('delivery_man_id')->filter())->get()->keyBy('id');

        return $totals->groupBy(fn ($row) => $deliveryMen->has($row->delivery_man_id) ? $row->delivery_man_id : 0)
            ->map(function (Collection $rows, int $deliveryManId) use ($deliveryMen): array {
                $deliveryMan = $deliveryMen->get($deliveryManId);
                [$online, $cash] = $rows->partition(fn ($row) => (int)$row->is_paid === 1);

                return [
                    'id' => $deliveryMan?->id,
                    'name' => $deliveryMan ? trim($deliveryMan['f_name'] . ' ' . $deliveryMan['l_name']) : null,
                    'image_full_url' => $deliveryMan?->image_full_url,
                    'cash_amount' => (float)$cash->sum('amount'),
                    'cash_orders_count' => (int)$cash->sum('orders_count'),
                    'online_amount' => (float)$online->sum('amount'),
                    'online_orders_count' => (int)$online->sum('orders_count'),
                ];
            })
            ->sortByDesc('cash_amount')
            ->values()
            ->all();
    }

    /**
     * Canceled orders of the period per reason, most common first; reason null counts the ones canceled without one.
     *
     * @param  Builder<Order>  $periodOrders
     * @return array<int, array{reason: ?string, count: int}>
     */
    private function getCancelReasonCounts(Builder $periodOrders): array
    {
        return $periodOrders->where('order_status', 'canceled')
            ->get(['cause'])
            ->countBy(fn (Order $order): string => trim((string)$order['cause']))
            ->sortDesc()
            ->map(fn (int $count, string $reason): array => ['reason' => $reason === '' ? null : $reason, 'count' => $count])
            ->values()
            ->all();
    }

    public function setCancelReason(string|int $orderId, string $reason): void
    {
        Order::where(['id' => $orderId, 'order_type' => 'default_type'])->update(['cause' => $reason]);
    }

    /**
     * EasyOrders orders use the simple line editor, app orders use the catalog editor of the admin panel.
     *
     * @return array{is_editable: bool, edit_type: string|null, edit_blocked_reason: string|null}
     */
    private function getEditState(Order $order): array
    {
        if ($order['order_source'] === OrderSource::EasyOrders) {
            $isEditable = $this->easyOrdersOrderEditService->isEditable(order: $order);

            return [
                'is_editable' => $isEditable,
                'edit_type' => $isEditable ? 'easy_orders' : null,
                'edit_blocked_reason' => $isEditable ? null : translate('This_order_can_no_longer_be_edited'),
            ];
        }

        $editableState = $this->deliveryAppStaffOrderEditService->getEditableState(order: $order);

        return [
            'is_editable' => $editableState['status'],
            'edit_type' => $editableState['status'] ? 'catalog' : null,
            'edit_blocked_reason' => $editableState['status'] ? null : $editableState['message'],
        ];
    }

    /**
     * @return array{name: string|null, phone: string|null, address: string|null, city: string|null, latitude: float|null, longitude: float|null, location_link: string|null}
     */
    private function getCustomerData(Order $order): array
    {
        $shippingAddress = $order['shipping_address_data'];
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }
        $shippingAddress = $shippingAddress ?: $order->shippingAddress;

        $customerName = $order->customer ? trim($order->customer['f_name'] . ' ' . $order->customer['l_name']) : null;

        return [
            'name' => $shippingAddress?->contact_person_name ?? $customerName,
            'phone' => $shippingAddress?->phone ?? $order->customer?->phone,
            'address' => getShippingAddressLine($shippingAddress) ?: null,
            'city' => $shippingAddress?->city ?? null,
            'latitude' => $this->getCoordinate(value: $shippingAddress?->latitude ?? null),
            'longitude' => $this->getCoordinate(value: $shippingAddress?->longitude ?? null),
            'location_link' => filled($shippingAddress?->location_link ?? null) ? trim($shippingAddress->location_link) : null,
        ];
    }

    private function getCoordinate(mixed $value): ?float
    {
        return is_numeric($value) && (float)$value != 0.0 ? (float)$value : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatOrderItem(OrderDetail $detail): array
    {
        $productDetails = is_array($detail['product_details']) ? $detail['product_details'] : (json_decode($detail['product_details'] ?? '', true) ?? []);

        return [
            'id' => $detail['id'],
            'product_id' => $detail['product_id'],
            'name' => $detail->getInvoiceProductName() ?? $productDetails['name'] ?? null,
            'sku' => $productDetails['sku'] ?? $productDetails['code'] ?? null,
            'thumbnail_full_url' => $detail['product_id'] ? $detail?->productAllStatus?->thumbnail_full_url : null,
            'variant' => $detail['variant'],
            'qty' => (int)$detail['qty'],
            'price' => (float)$detail['price'],
            'discount' => (float)$detail['discount'],
            'delivery_status' => $detail['delivery_status'],
        ];
    }
}
