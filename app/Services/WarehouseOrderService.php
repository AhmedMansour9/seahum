<?php

namespace App\Services;

use App\Enums\OrderSource;
use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Enums\Warehouse\WarehouseMovementType;
use App\Enums\Warehouse\WarehouseUnit;
use App\Models\DeliveryMan;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\OrderExchange;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseOrderDispatch;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Links orders to the main warehouse: goods leave it when an order goes out for delivery
 * (or is delivered straight away), and come back only when staff confirm the return
 * of an order that was canceled, returned, failed or went back to waiting (a postponed delivery).
 */
class WarehouseOrderService
{
    public const DISPATCH_STATUSES = ['out_for_delivery', 'delivered'];
    public const RETURN_STATUSES = ['canceled', 'returned', 'failed'];
    public const AWAITING_DISPATCH_STATUSES = ['confirmed', 'processing'];
    public const GOODS_BACK_STATUSES = [...self::RETURN_STATUSES, 'pending', ...self::AWAITING_DISPATCH_STATUSES];

    public function __construct(
        private readonly WarehouseStockService            $warehouseStockService,
        private readonly WarehouseProductComponentService $warehouseProductComponentService,
        private readonly WarehouseEasyOrdersLinkService   $warehouseEasyOrdersLinkService,
    )
    {
    }

    /**
     * Staff may only send an order out for delivery once a delivery man (or a third party courier) has it,
     * because the goods leave that delivery man's branch.
     */
    public function getDispatchBlockingMessage(Order $order, string $newStatus): ?string
    {
        $hasCourier = !empty($order['delivery_man_id']) || $order['delivery_type'] === 'third_party_delivery';
        if ($newStatus === 'out_for_delivery' && $order['order_status'] !== 'out_for_delivery' && !$hasCourier) {
            return translate('assign_a_delivery_man_before_sending_the_order_out_for_delivery');
        }

        return null;
    }

    /**
     * Called for every order status update (see OrderQueryBuilder), once the surrounding transaction commits.
     * A warehouse problem is reported but never blocks the order status change itself.
     *
     * @param iterable<object{id: int, order_status: string}> $ordersBefore
     */
    public function followOrderStatusChanges(iterable $ordersBefore, string $newStatus): void
    {
        $changedOrderIds = collect($ordersBefore)
            ->filter(fn (object $order) => $order->order_status !== $newStatus)
            ->pluck('id')
            ->all();
        if (empty($changedOrderIds) || !in_array($newStatus, [...self::DISPATCH_STATUSES, ...self::GOODS_BACK_STATUSES], true)) {
            return;
        }

        DB::afterCommit(function () use ($changedOrderIds, $newStatus) {
            foreach ($changedOrderIds as $orderId) {
                try {
                    $this->syncOrderStatus(orderId: (int)$orderId, status: $newStatus);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        });
    }

    public function syncOrderStatus(int $orderId, string $status): void
    {
        if (in_array($status, self::DISPATCH_STATUSES, true)) {
            $this->dispatchOrder(orderId: $orderId, status: $status);
            $this->reconcileDispatchedOrder(orderId: $orderId);
        } elseif (in_array($status, self::GOODS_BACK_STATUSES, true)) {
            $this->markReturnPending(orderId: $orderId);
        }
    }

    /**
     * The branch of the delivery man assigned to the order, else the main warehouse.
     */
    public function getOrderWarehouse(int $orderId): ?Warehouse
    {
        $deliveryManWarehouseId = DeliveryMan::whereKey(Order::where('id', $orderId)->select('delivery_man_id'))->value('warehouse_id');

        return ($deliveryManWarehouseId ? Warehouse::find($deliveryManWarehouseId) : null)
            ?? $this->warehouseStockService->getMainWarehouse();
    }

    public function dispatchOrder(int $orderId, string $status): void
    {
        $warehouse = $this->getOrderWarehouse(orderId: $orderId);
        if (!$warehouse) {
            return;
        }

        DB::transaction(function () use ($orderId, $status, $warehouse) {
            $dispatch = WarehouseOrderDispatch::where('order_id', $orderId)->lockForUpdate()->first();

            if ($dispatch?->status === WarehouseDispatchStatus::Dispatched) {
                return;
            }
            if ($dispatch?->status === WarehouseDispatchStatus::ReturnPending) {
                $dispatch->update(['status' => WarehouseDispatchStatus::Dispatched]);
                return;
            }
            if (!$dispatch && $status === 'delivered' && $this->isPlacedBeforeWarehouseTracking(orderId: $orderId)) {
                return;
            }

            foreach ($this->getOrderedQuantities(orderId: $orderId) as $productId => $quantity) {
                $this->warehouseStockService->applyMovement(
                    warehouseId: $warehouse->id,
                    productId: $productId,
                    type: WarehouseMovementType::OrderOut,
                    quantityChange: -$quantity,
                    orderId: $orderId,
                );
            }

            WarehouseOrderDispatch::updateOrCreate(
                ['order_id' => $orderId],
                ['warehouse_id' => $warehouse->id, 'status' => WarehouseDispatchStatus::Dispatched, 'resolved_by' => null, 'resolved_at' => null],
            );
        }, attempts: 3);
    }

    /**
     * Called after the lines of an order were edited, once the surrounding transaction commits.
     * An order already out of the warehouse takes out what was added and puts back what was removed straight away.
     */
    public function followOrderLineChanges(int $orderId): void
    {
        $adminId = auth('admin')->id();
        DB::afterCommit(function () use ($orderId, $adminId) {
            try {
                $this->reconcileDispatchedOrder(orderId: $orderId, adminId: $adminId);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * Brings what a dispatched order has out of the warehouse in line with its current lines.
     */
    public function reconcileDispatchedOrder(int $orderId, ?int $adminId = null): void
    {
        DB::transaction(function () use ($orderId, $adminId) {
            $dispatch = WarehouseOrderDispatch::where('order_id', $orderId)->lockForUpdate()->first();
            if ($dispatch?->status !== WarehouseDispatchStatus::Dispatched) {
                return;
            }

            $neededQuantities = $this->getOrderedQuantities(orderId: $orderId);
            foreach (OrderExchange::where('order_id', $orderId)->whereNotNull('returned_quantities')->pluck('returned_quantities') as $exchangedQuantities) {
                foreach ($exchangedQuantities as $productId => $quantity) {
                    $neededQuantities[$productId] = max(($neededQuantities[$productId] ?? 0) - $quantity, 0);
                }
            }
            $quantitiesOut = $this->getQuantitiesStillOut(dispatch: $dispatch);
            foreach (array_unique([...array_keys($neededQuantities), ...array_keys($quantitiesOut)]) as $productId) {
                $missingQuantity = round(($neededQuantities[$productId] ?? 0) - ($quantitiesOut[$productId] ?? 0), 3);
                if ($missingQuantity == 0) {
                    continue;
                }
                $this->warehouseStockService->applyMovement(
                    warehouseId: $dispatch->warehouse_id,
                    productId: (int)$productId,
                    type: $missingQuantity > 0 ? WarehouseMovementType::OrderOut : WarehouseMovementType::OrderReturn,
                    quantityChange: -$missingQuantity,
                    orderId: $orderId,
                    adminId: $adminId,
                );
            }
        });
    }

    public function markReturnPending(int $orderId): void
    {
        WarehouseOrderDispatch::where(['order_id' => $orderId, 'status' => WarehouseDispatchStatus::Dispatched])
            ->update(['status' => WarehouseDispatchStatus::ReturnPending]);
    }

    /**
     * Puts back into the warehouse what came back of this order: everything still out, or the returned quantities given.
     * What did not come back stays out of the warehouse, as lost.
     *
     * @param array<int, float>|null $returnedQuantities Product id => quantity that came back; null when everything came back.
     */
    public function confirmReturn(WarehouseOrderDispatch $dispatch, ?int $adminId, ?array $returnedQuantities = null): bool
    {
        return DB::transaction(function () use ($dispatch, $adminId, $returnedQuantities) {
            $dispatch = WarehouseOrderDispatch::lockForUpdate()->find($dispatch->id);
            if ($dispatch?->status !== WarehouseDispatchStatus::ReturnPending) {
                return false;
            }

            foreach ($this->getQuantitiesStillOut(dispatch: $dispatch) as $productId => $quantityOut) {
                $returnedQuantity = $returnedQuantities === null
                    ? $quantityOut
                    : round(min(max((float)($returnedQuantities[$productId] ?? 0), 0), $quantityOut), 3);
                if ($returnedQuantity <= 0) {
                    continue;
                }
                $this->warehouseStockService->applyMovement(
                    warehouseId: $dispatch->warehouse_id,
                    productId: $productId,
                    type: WarehouseMovementType::OrderReturn,
                    quantityChange: $returnedQuantity,
                    orderId: $dispatch->order_id,
                    adminId: $adminId,
                    note: $returnedQuantity < $quantityOut ? translate('partly_returned') . ': ' . WarehouseStock::formatQuantity($returnedQuantity) . ' / ' . WarehouseStock::formatQuantity($quantityOut) : null,
                );
            }

            $dispatch->update(['status' => WarehouseDispatchStatus::Returned, 'resolved_by' => $adminId, 'resolved_at' => now()]);
            return true;
        });
    }

    /**
     * The goods did not come back (spoiled or lost): the warehouse keeps them as taken out.
     */
    public function markNotReturned(WarehouseOrderDispatch $dispatch, ?int $adminId): bool
    {
        return (bool)WarehouseOrderDispatch::where(['id' => $dispatch->id, 'status' => WarehouseDispatchStatus::ReturnPending])
            ->update(['status' => WarehouseDispatchStatus::NotReturned, 'resolved_by' => $adminId, 'resolved_at' => now()]);
    }

    public function countPendingReturns(): int
    {
        return WarehouseOrderDispatch::where('status', WarehouseDispatchStatus::ReturnPending)->count() + OrderExchange::awaitingReturn()->count();
    }

    /**
     * @return Collection<int, array{dispatch: WarehouseOrderDispatch, items: Collection<int, array{product_id: int, product: ?Product, quantity: float}>}>
     */
    public function getPendingReturns(): Collection
    {
        $dispatches = WarehouseOrderDispatch::with(['order:id,order_status,customer_id,is_guest,updated_at', 'warehouse:id,name'])
            ->where('status', WarehouseDispatchStatus::ReturnPending)
            ->orderBy('updated_at')
            ->get();

        $products = $this->getProducts(productIds: WarehouseStockMovement::whereIn('order_id', $dispatches->pluck('order_id'))->pluck('product_id')->unique()->all());

        return $dispatches->map(fn (WarehouseOrderDispatch $dispatch) => [
            'dispatch' => $dispatch,
            'items' => collect($this->getQuantitiesStillOut(dispatch: $dispatch))
                ->map(fn (float $quantity, int $productId) => ['product_id' => $productId, 'product' => $products->get($productId), 'quantity' => $quantity])
                ->values(),
        ]);
    }

    /**
     * What the confirmed orders of this warehouse need, compared with its stock: the shortage is bought from the market.
     * An order belongs to the branch of its delivery man; orders without one (or whose delivery man has no branch) to the main warehouse.
     *
     * @return Collection<int, array{product: ?Product, product_id: int, needed: float, in_stock: float, shortage: float, order_ids: array<int>}>
     */
    public function getShortages(Warehouse $warehouse): Collection
    {
        $orderedLines = $this->getWarehouseLines(orderIds: $this->getAwaitingOrderIds(warehouse: $warehouse));

        return $this->compareWithStock(orderedLines: $orderedLines, stockQuantities: $this->getStockQuantities(warehouse: $warehouse, orderedLines: $orderedLines));
    }

    /**
     * The shortages with the governorate orders waiting for staff apart: they are sent by hand, so they get only what the other orders leave.
     * Governorate orders the customer has not confirmed yet can be counted too; `unconfirmed_shortage` is the part of a shortage that is only for them.
     *
     * @return array{greater_cairo: Collection, governorates: Collection}
     */
    public function getShortagesByRegion(Warehouse $warehouse, bool $withUnconfirmedGovernorateOrders = false): array
    {
        $isGovernorateLine = fn (Collection $orderIds) => fn (array $line) => $orderIds->has($line['order_id']);
        $confirmedGovernorateOrderIds = $this->getGovernorateOrderIds(warehouse: $warehouse, status: 'confirmed');
        $unconfirmedOrderIds = $withUnconfirmedGovernorateOrders ? $this->getGovernorateOrderIds(warehouse: $warehouse, status: 'pending') : collect();

        $orderedLines = $this->getWarehouseLines(orderIds: $this->getAwaitingOrderIds(warehouse: $warehouse)->concat($unconfirmedOrderIds->keys()));
        $stockQuantities = $this->getStockQuantities(warehouse: $warehouse, orderedLines: $orderedLines);
        [$governorateLines, $otherLines] = $orderedLines->partition($isGovernorateLine($confirmedGovernorateOrderIds->union($unconfirmedOrderIds)));
        $otherQuantities = $otherLines->groupBy('product_id')->map(fn (Collection $lines) => (float)$lines->sum('qty'));
        $leftQuantities = $stockQuantities->map(fn (float $quantity, int $productId) => round(max($quantity - ($otherQuantities[$productId] ?? 0), 0), 3));
        $confirmedShortages = $this->compareWithStock(
            orderedLines: $governorateLines->filter($isGovernorateLine($confirmedGovernorateOrderIds)),
            stockQuantities: $leftQuantities,
        )->pluck('shortage', 'product_id');

        return [
            'greater_cairo' => $this->compareWithStock(orderedLines: $otherLines, stockQuantities: $stockQuantities),
            'governorates' => $this->compareWithStock(orderedLines: $governorateLines, stockQuantities: $leftQuantities)
                ->map(fn (array $item) => [...$item, 'unconfirmed_shortage' => round($item['shortage'] - ($confirmedShortages[$item['product_id']] ?? 0), 3)]),
        ];
    }

    /**
     * @return Collection<int, int> Keyed by order id.
     */
    private function getGovernorateOrderIds(Warehouse $warehouse, string $status): Collection
    {
        return Order::whereIn('id', $this->getAwaitingOrderIds(warehouse: $warehouse, statuses: [$status]))
            ->whereIn('governorate', config('order_regions.governorates'))
            ->pluck('id')
            ->flip();
    }

    /**
     * @return Collection<int, array{order_id: int, product_id: int, qty: float}> What the open orders of this warehouse take out of it; offers count as their components.
     */
    private function getWarehouseLines(iterable $orderIds): Collection
    {
        $orderedLines = $this->getProductLines(orderIds: $orderIds);
        $componentsByProduct = $this->warehouseProductComponentService->getComponentsByProduct(productIds: $orderedLines->pluck('product_id')->unique()->all());

        return $orderedLines->flatMap(function (array $line) use ($componentsByProduct) {
            $warehouseQuantities = $this->warehouseProductComponentService->expandToWarehouseQuantities(
                orderedQuantities: [$line['product_id'] => $line['qty']],
                componentsByProduct: $componentsByProduct,
            );
            return collect($warehouseQuantities)->map(fn (float $quantity, int $productId) => ['order_id' => $line['order_id'], 'product_id' => $productId, 'qty' => $quantity])->values();
        });
    }

    /**
     * @return Collection<int, float> Product id => quantity in the warehouse.
     */
    private function getStockQuantities(Warehouse $warehouse, Collection $orderedLines): Collection
    {
        return $warehouse->stocks()
            ->whereIn('product_id', $orderedLines->pluck('product_id')->unique())
            ->pluck('quantity', 'product_id')
            ->map(fn ($quantity) => (float)$quantity);
    }

    /**
     * @return Collection<int, array{product: ?Product, product_id: int, needed: float, in_stock: float, shortage: float, order_ids: array<int>}>
     */
    private function compareWithStock(Collection $orderedLines, Collection $stockQuantities): Collection
    {
        $orderedLines = $orderedLines->groupBy('product_id');
        $products = $this->getProducts(productIds: $orderedLines->keys()->all());

        return $orderedLines
            ->map(function (Collection $lines, int $productId) use ($products, $stockQuantities) {
                $needed = round((float)$lines->sum('qty'), 3);
                $inStock = $stockQuantities[$productId] ?? 0.0;
                return [
                    'product' => $products->get($productId),
                    'product_id' => $productId,
                    'needed' => $needed,
                    'in_stock' => $inStock,
                    'shortage' => round(max($needed - max($inStock, 0), 0), 3),
                    'order_ids' => $lines->pluck('order_id')->unique()->sort()->values()->all(),
                ];
            })
            ->sortByDesc('shortage')
            ->values();
    }

    /**
     * The confirmed orders of this warehouse one by one, with what to pack for each: offers count as their components.
     *
     * @return Collection<int, array{order: Order, items: Collection<int, array{product_id: int, product: ?Product, quantity: float}>}>
     */
    public function getPackingList(Warehouse $warehouse): Collection
    {
        $orders = Order::with('deliveryMan:id,f_name,l_name')
            ->whereIn('id', $this->getAwaitingOrderIds(warehouse: $warehouse))
            ->orderBy('id')
            ->get(['id', 'order_status', 'delivery_man_id', 'created_at']);
        $linesByOrder = $this->getProductLines(orderIds: $orders->pluck('id'))->groupBy('order_id');
        $componentsByProduct = $this->warehouseProductComponentService->getComponentsByProduct(
            productIds: $linesByOrder->flatten(1)->pluck('product_id')->unique()->all(),
        );
        $packingQuantities = $linesByOrder->map(fn (Collection $lines) => $this->warehouseProductComponentService->expandToWarehouseQuantities(
            orderedQuantities: $lines->groupBy('product_id')->map(fn (Collection $productLines) => round((float)$productLines->sum('qty'), 3))->all(),
            componentsByProduct: $componentsByProduct,
        ));
        $products = $this->getProducts(productIds: $packingQuantities->flatMap(fn (array $quantities) => array_keys($quantities))->unique()->all());

        return $orders->map(fn (Order $order) => [
            'order' => $order,
            'items' => collect($packingQuantities->get($order->id, []))
                ->filter(fn (float $quantity) => $quantity > 0)
                ->map(fn (float $quantity, int $productId) => ['product_id' => $productId, 'product' => $products->get($productId), 'quantity' => $quantity])
                ->values(),
        ]);
    }

    /**
     * What staff should know before packing an order by hand: the goods its warehouse cannot give it,
     * because they are not there or are held by the other orders being packed.
     *
     * @return Collection<int, array{product_id: int, name: string, unit: string, unit_label: string, needed: float, available: float}>
     */
    public function getMissingGoods(Order $order): Collection
    {
        $warehouse = $this->getOrderWarehouse(orderId: $order->id);
        $hasGoodsOut = WarehouseOrderDispatch::where('order_id', $order->id)
            ->whereIn('status', [WarehouseDispatchStatus::Dispatched, WarehouseDispatchStatus::ReturnPending])
            ->exists();
        if (!$warehouse || $hasGoodsOut) {
            return collect();
        }

        $otherPackingOrderIds = Order::whereIn('id', $this->getAwaitingOrderIds(warehouse: $warehouse))
            ->where('order_status', 'processing')
            ->whereKeyNot($order->id)
            ->pluck('id');
        $heldQuantities = $this->getWarehouseLines(orderIds: $otherPackingOrderIds)
            ->groupBy('product_id')
            ->map(fn (Collection $lines) => (float)$lines->sum('qty'));
        $orderLines = $this->getWarehouseLines(orderIds: [$order->id]);
        $availableQuantities = $this->getStockQuantities(warehouse: $warehouse, orderedLines: $orderLines)
            ->map(fn (float $quantity, int $productId) => round(max($quantity - ($heldQuantities[$productId] ?? 0), 0), 3));

        return $this->compareWithStock(orderedLines: $orderLines, stockQuantities: $availableQuantities)
            ->where('shortage', '>', 0)
            ->map(function (array $item) {
                $unit = WarehouseUnit::ofProduct($item['product']);
                return [
                    'product_id' => $item['product_id'],
                    'name' => $item['product']?->localized_name ?? $item['product']?->name ?? translate('deleted_product') . ' #' . $item['product_id'],
                    'unit' => $unit->value,
                    'unit_label' => $unit->label(),
                    'needed' => $item['needed'],
                    'available' => $item['in_stock'],
                ];
            })
            ->values();
    }

    /**
     * Confirmed orders the warehouse can pack right now, highest total first (the older one when equal): every line is a known product (EasyOrders items linked)
     * and the order's branch still has enough of each, after what the orders already being packed there hold.
     * An order postponed to a later day waits for its day; orders outside Cairo and Giza wait for staff,
     * who gather several of them before packing.
     *
     * @return array<int, int> Order ids.
     */
    public function getConfirmedOrderIdsInStock(): array
    {
        $mainWarehouseId = $this->warehouseStockService->getMainWarehouse()?->id;
        $awaitingOrders = Order::whereIn('order_status', self::AWAITING_DISPATCH_STATUSES)
            ->whereNotIn('id', WarehouseOrderDispatch::whereIn('status', [WarehouseDispatchStatus::Dispatched, WarehouseDispatchStatus::ReturnPending])->select('order_id'))
            ->orderBy('id')
            ->get(['id', 'order_status', 'delivery_man_id', 'scheduled_for', 'governorate', 'order_source', 'order_amount', 'shipping_cost']);
        if (!$mainWarehouseId || !$awaitingOrders->contains('order_status', 'confirmed')) {
            return [];
        }

        $orderLines = OrderDetail::without('storage')->whereIn('order_id', $awaitingOrders->pluck('id'))->get(['order_id', 'product_id', 'qty', 'product_details', 'variant']);
        $productLinesByOrder = $this->warehouseEasyOrdersLinkService->toProductLines(orderLines: $orderLines)->groupBy('order_id');
        $orderLineCounts = $orderLines->countBy('order_id');
        $componentsByProduct = $this->warehouseProductComponentService->getComponentsByProduct(
            productIds: $productLinesByOrder->flatten(1)->pluck('product_id')->unique()->all(),
        );
        $neededQuantitiesByOrder = $productLinesByOrder->map(fn (Collection $lines) => array_filter(
            $this->warehouseProductComponentService->expandToWarehouseQuantities(
                orderedQuantities: $lines->groupBy('product_id')->map(fn (Collection $productLines) => round((float)$productLines->sum('qty'), 3))->all(),
                componentsByProduct: $componentsByProduct,
            ),
            fn (float $quantity) => $quantity > 0,
        ));

        $warehouseIdByDeliveryMan = DeliveryMan::whereIn('id', $awaitingOrders->pluck('delivery_man_id')->filter()->unique())->pluck('warehouse_id', 'id');
        $getOrderWarehouseId = fn (Order $order) => (int)($warehouseIdByDeliveryMan[$order->delivery_man_id] ?? $mainWarehouseId);
        $remainingQuantities = WarehouseStock::whereIn('warehouse_id', $awaitingOrders->map($getOrderWarehouseId)->unique())
            ->get(['warehouse_id', 'product_id', 'quantity'])
            ->mapWithKeys(fn (WarehouseStock $stock) => [$stock->warehouse_id . '-' . $stock->product_id => (float)$stock->quantity])
            ->all();

        $takeOutOfRemaining = function (int $warehouseId, array $neededQuantities) use (&$remainingQuantities): void {
            foreach ($neededQuantities as $productId => $quantity) {
                $stockKey = $warehouseId . '-' . $productId;
                $remainingQuantities[$stockKey] = round(($remainingQuantities[$stockKey] ?? 0) - $quantity, 3);
            }
        };
        foreach ($awaitingOrders->where('order_status', 'processing') as $packingOrder) {
            $takeOutOfRemaining($getOrderWarehouseId($packingOrder), $neededQuantitiesByOrder->get($packingOrder->id, []));
        }

        $today = now(config('order_regions.timezone'))->toDateString();
        // EasyOrders orders keep their shipping outside order_amount.
        $getOrderTotal = fn (Order $order) => (float)$order->order_amount + ($order->order_source === OrderSource::EasyOrders ? (float)$order->shipping_cost : 0);
        $orderIdsInStock = [];
        foreach ($awaitingOrders->where('order_status', 'confirmed')->sortByDesc($getOrderTotal) as $confirmedOrder) {
            $neededQuantities = $neededQuantitiesByOrder->get($confirmedOrder->id, []);
            $hasEveryLineKnown = $productLinesByOrder->get($confirmedOrder->id, collect())->count() === ($orderLineCounts[$confirmedOrder->id] ?? 0);
            $isPostponed = $confirmedOrder->scheduled_for?->format('Y-m-d') > $today;
            $isGovernorateOrder = in_array($confirmedOrder->governorate, config('order_regions.governorates'), true);
            if (empty($neededQuantities) || !$hasEveryLineKnown || $isPostponed || $isGovernorateOrder) {
                continue;
            }
            $warehouseId = $getOrderWarehouseId($confirmedOrder);
            $isInStock = collect($neededQuantities)->every(
                fn (float $quantity, int $productId) => ($remainingQuantities[$warehouseId . '-' . $productId] ?? 0) >= $quantity,
            );
            if ($isInStock) {
                $takeOutOfRemaining($warehouseId, $neededQuantities);
                $orderIdsInStock[] = $confirmedOrder->id;
            }
        }

        return $orderIdsInStock;
    }

    /**
     * What each delivery man holds now: orders out for delivery, and canceled or returned orders whose goods he still has to bring back.
     *
     * @return Collection<int, array{delivery_man: ?DeliveryMan, warehouse: ?Warehouse, out_orders: Collection<int, int>, return_orders: Collection<int, int>, items: Collection<int, array{product_id: int, product: ?Product, out: float, to_return: float}>}>
     */
    public function getCourierCustody(): Collection
    {
        $dispatches = WarehouseOrderDispatch::with(['order:id,order_status,delivery_man_id', 'order.deliveryMan:id,f_name,l_name,warehouse_id', 'warehouse:id,name'])
            ->where(function ($query) {
                $query->where('status', WarehouseDispatchStatus::ReturnPending)
                    ->orWhere(fn ($query) => $query->where('status', WarehouseDispatchStatus::Dispatched)
                        ->whereHas('order', fn ($query) => $query->where('order_status', 'out_for_delivery')));
            })
            ->get();
        $quantitiesOut = WarehouseStockMovement::whereIn('order_id', $dispatches->pluck('order_id'))
            ->whereIn('type', [WarehouseMovementType::OrderOut, WarehouseMovementType::OrderReturn])
            ->get(['order_id', 'warehouse_id', 'product_id', 'quantity'])
            ->groupBy(fn (WarehouseStockMovement $movement) => $movement->order_id . '-' . $movement->warehouse_id);
        $products = $this->getProducts(productIds: $quantitiesOut->flatten(1)->pluck('product_id')->unique()->all());

        return $dispatches
            ->groupBy(fn (WarehouseOrderDispatch $dispatch) => (int)$dispatch->order?->delivery_man_id)
            ->map(function (Collection $courierDispatches) use ($quantitiesOut, $products) {
                $items = [];
                foreach ($courierDispatches as $dispatch) {
                    $column = $dispatch->status === WarehouseDispatchStatus::ReturnPending ? 'to_return' : 'out';
                    $orderMovements = $quantitiesOut->get($dispatch->order_id . '-' . $dispatch->warehouse_id, collect());
                    foreach ($orderMovements->groupBy('product_id') as $productId => $movements) {
                        $quantity = round(-$movements->sum('quantity'), 3);
                        if ($quantity <= 0) {
                            continue;
                        }
                        $items[$productId] ??= ['product_id' => (int)$productId, 'product' => $products->get($productId), 'out' => 0.0, 'to_return' => 0.0];
                        $items[$productId][$column] = round($items[$productId][$column] + $quantity, 3);
                    }
                }
                $firstDispatch = $courierDispatches->first();
                return [
                    'delivery_man' => $firstDispatch->order?->deliveryMan,
                    'warehouse' => $firstDispatch->warehouse,
                    'out_orders' => $courierDispatches->where('status', WarehouseDispatchStatus::Dispatched)->pluck('order_id')->sort()->values(),
                    'return_orders' => $courierDispatches->where('status', WarehouseDispatchStatus::ReturnPending)->pluck('order_id')->sort()->values(),
                    'items' => collect($items)->sortByDesc('to_return')->values(),
                ];
            })
            ->sortByDesc(fn (array $custody) => $custody['return_orders']->count() * 1000 + $custody['out_orders']->count())
            ->values();
    }

    /**
     * Confirmed orders not out yet that this warehouse prepares: those of its delivery men, and for the main warehouse also orders without a branch.
     *
     * @return Collection<int, int>
     */
    private function getAwaitingOrderIds(Warehouse $warehouse, array $statuses = self::AWAITING_DISPATCH_STATUSES): Collection
    {
        $isMainWarehouse = $warehouse->id === $this->warehouseStockService->getMainWarehouse()?->id;
        return Order::whereIn('order_status', $statuses)
            ->whereNotIn('id', WarehouseOrderDispatch::whereIn('status', [WarehouseDispatchStatus::Dispatched, WarehouseDispatchStatus::ReturnPending])->select('order_id'))
            ->where(function ($query) use ($warehouse, $isMainWarehouse) {
                $query->whereIn('delivery_man_id', DeliveryMan::where('warehouse_id', $warehouse->id)->select('id'));
                if ($isMainWarehouse) {
                    $query->orWhereNull('delivery_man_id')
                        ->orWhereIn('delivery_man_id', DeliveryMan::whereNull('warehouse_id')->select('id'));
                }
            })
            ->pluck('id');
    }

    /**
     * @return array<int, float> Product id => kilograms out of the warehouse; offers count as their components.
     */
    private function getOrderedQuantities(int $orderId): array
    {
        return $this->getWarehouseQuantities(productLines: $this->getProductLines(orderIds: [$orderId]));
    }

    /**
     * What the given order lines take out of the warehouse.
     *
     * @param Collection<int, OrderDetail> $orderLines Loaded with order_id, product_id, qty, product_details and variant.
     * @return array<int, float>
     */
    public function getLineQuantities(Collection $orderLines): array
    {
        return $this->getWarehouseQuantities(productLines: $this->warehouseEasyOrdersLinkService->toProductLines(orderLines: $orderLines));
    }

    /**
     * @param Collection<int, array{order_id: int, product_id: int, qty: float}> $productLines
     * @return array<int, float>
     */
    private function getWarehouseQuantities(Collection $productLines): array
    {
        $orderedQuantities = $productLines
            ->groupBy('product_id')
            ->map(fn (Collection $lines) => round((float)$lines->sum('qty'), 3))
            ->filter(fn (float $quantity) => $quantity > 0)
            ->all();

        return array_filter(
            $this->warehouseProductComponentService->expandToWarehouseQuantities(orderedQuantities: $orderedQuantities),
            fn (float $quantity) => $quantity > 0,
        );
    }

    /**
     * Ordered lines as store products, EasyOrders lines included through their links.
     *
     * @param iterable<int> $orderIds
     * @return Collection<int, array{order_id: int, product_id: int, qty: float}>
     */
    private function getProductLines(iterable $orderIds): Collection
    {
        return $this->warehouseEasyOrdersLinkService->toProductLines(
            orderLines: OrderDetail::without('storage')->whereIn('order_id', $orderIds)->get(['order_id', 'product_id', 'qty', 'product_details', 'variant']),
        );
    }

    /**
     * @return array<int, float> Product id => quantity taken out for the order and not put back yet.
     */
    private function getQuantitiesStillOut(WarehouseOrderDispatch $dispatch): array
    {
        return WarehouseStockMovement::where(['order_id' => $dispatch->order_id, 'warehouse_id' => $dispatch->warehouse_id])
            ->whereIn('type', [WarehouseMovementType::OrderOut, WarehouseMovementType::OrderReturn])
            ->get(['product_id', 'quantity'])
            ->groupBy('product_id')
            ->map(fn (Collection $movements) => round(-$movements->sum('quantity'), 3))
            ->filter(fn (float $quantity) => $quantity > 0)
            ->all();
    }

    /**
     * @return array<int, float> Every product the order ever took out => quantity not put back yet, zero included.
     */
    public function getQuantitiesOutByProduct(int $orderId): array
    {
        return WarehouseStockMovement::where('order_id', $orderId)
            ->whereIn('type', [WarehouseMovementType::OrderOut, WarehouseMovementType::OrderReturn])
            ->get(['product_id', 'type', 'quantity'])
            ->groupBy('product_id')
            ->filter(fn (Collection $movements) => $movements->contains('type', WarehouseMovementType::OrderOut))
            ->map(fn (Collection $movements) => max(round(-$movements->sum('quantity'), 3), 0.0))
            ->all();
    }

    /**
     * Orders already on their way before the first warehouse existed took nothing out of it.
     */
    private function isPlacedBeforeWarehouseTracking(int $orderId): bool
    {
        $trackingStartedAt = Warehouse::min('created_at');
        return !$trackingStartedAt || Order::where('id', $orderId)->where('created_at', '<', $trackingStartedAt)->exists();
    }

    public function getProducts(array $productIds): Collection
    {
        return Product::withoutGlobalScopes()
            ->whereIn('id', $productIds)
            ->with('warehouseUnit')
            ->select(['products.id', 'products.name', 'products.thumbnail', 'products.thumbnail_storage_type'])
            ->withLocalizedName()
            ->get()
            ->keyBy('id');
    }
}
