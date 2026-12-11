<?php

namespace App\Services;

use App\Enums\Warehouse\WarehouseDispatchStatus;
use App\Enums\Warehouse\WarehouseMovementType;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseOrderDispatch;
use App\Models\WarehouseStockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Links orders to the main warehouse: goods leave it when an order goes out for delivery
 * (or is delivered straight away), and come back only when staff confirm the return
 * of a canceled, returned or failed order.
 */
class WarehouseOrderService
{
    public const DISPATCH_STATUSES = ['out_for_delivery', 'delivered'];
    public const RETURN_STATUSES = ['canceled', 'returned', 'failed'];
    public const AWAITING_DISPATCH_STATUSES = ['confirmed', 'processing'];

    public function __construct(
        private readonly WarehouseStockService $warehouseStockService,
    )
    {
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
        if (empty($changedOrderIds) || !in_array($newStatus, [...self::DISPATCH_STATUSES, ...self::RETURN_STATUSES], true)) {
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
        } elseif (in_array($status, self::RETURN_STATUSES, true)) {
            $this->markReturnPending(orderId: $orderId);
        }
    }

    public function dispatchOrder(int $orderId, string $status): void
    {
        $warehouse = $this->warehouseStockService->getMainWarehouse();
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
        });
    }

    public function markReturnPending(int $orderId): void
    {
        WarehouseOrderDispatch::where(['order_id' => $orderId, 'status' => WarehouseDispatchStatus::Dispatched])
            ->update(['status' => WarehouseDispatchStatus::ReturnPending]);
    }

    /**
     * Puts back into the warehouse what this order still has out of it.
     */
    public function confirmReturn(WarehouseOrderDispatch $dispatch, ?int $adminId): bool
    {
        return DB::transaction(function () use ($dispatch, $adminId) {
            $dispatch = WarehouseOrderDispatch::lockForUpdate()->find($dispatch->id);
            if ($dispatch?->status !== WarehouseDispatchStatus::ReturnPending) {
                return false;
            }

            foreach ($this->getQuantitiesStillOut(dispatch: $dispatch) as $productId => $quantity) {
                $this->warehouseStockService->applyMovement(
                    warehouseId: $dispatch->warehouse_id,
                    productId: $productId,
                    type: WarehouseMovementType::OrderReturn,
                    quantityChange: $quantity,
                    orderId: $dispatch->order_id,
                    adminId: $adminId,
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
        return WarehouseOrderDispatch::where('status', WarehouseDispatchStatus::ReturnPending)->count();
    }

    /**
     * @return Collection<int, array{dispatch: WarehouseOrderDispatch, items: Collection<int, array{product: ?Product, quantity: float}>}>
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
                ->map(fn (float $quantity, int $productId) => ['product' => $products->get($productId), 'quantity' => $quantity])
                ->values(),
        ]);
    }

    /**
     * What the confirmed orders need, compared with the main warehouse: the shortage is bought from the market.
     *
     * @return Collection<int, array{product: ?Product, product_id: int, needed: float, in_stock: float, shortage: float, order_ids: array<int>}>
     */
    public function getShortages(Warehouse $warehouse): Collection
    {
        $orderIds = Order::whereIn('order_status', self::AWAITING_DISPATCH_STATUSES)
            ->whereNotIn('id', WarehouseOrderDispatch::whereIn('status', [WarehouseDispatchStatus::Dispatched, WarehouseDispatchStatus::ReturnPending])->select('order_id'))
            ->pluck('id');

        $orderedLines = OrderDetail::without('storage')->whereIn('order_id', $orderIds)
            ->whereNotNull('product_id')
            ->get(['order_id', 'product_id', 'qty'])
            ->groupBy('product_id');

        $products = $this->getProducts(productIds: $orderedLines->keys()->all());
        $stockQuantities = $warehouse->stocks()->whereIn('product_id', $orderedLines->keys())->pluck('quantity', 'product_id');

        return $orderedLines
            ->map(function (Collection $lines, int $productId) use ($products, $stockQuantities) {
                $needed = (float)$lines->sum('qty');
                $inStock = (float)($stockQuantities[$productId] ?? 0);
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
     * @return array<int, float> Product id => quantity in kilograms.
     */
    private function getOrderedQuantities(int $orderId): array
    {
        return OrderDetail::without('storage')->where('order_id', $orderId)
            ->whereNotNull('product_id')
            ->get(['product_id', 'qty'])
            ->groupBy('product_id')
            ->map(fn (Collection $lines) => (float)$lines->sum('qty'))
            ->filter(fn (float $quantity) => $quantity > 0)
            ->all();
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
     * Orders already on their way before the first warehouse existed took nothing out of it.
     */
    private function isPlacedBeforeWarehouseTracking(int $orderId): bool
    {
        $trackingStartedAt = Warehouse::min('created_at');
        return !$trackingStartedAt || Order::where('id', $orderId)->where('created_at', '<', $trackingStartedAt)->exists();
    }

    private function getProducts(array $productIds): Collection
    {
        return Product::withoutGlobalScopes()
            ->whereIn('id', $productIds)
            ->get(['id', 'name', 'thumbnail', 'thumbnail_storage_type'])
            ->keyBy('id');
    }
}
